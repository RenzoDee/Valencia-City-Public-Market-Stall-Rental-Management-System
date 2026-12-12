<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';
require_once VALCITY_BACKEND . '/services/requests.php';

/*
 * Rental applications.
 *   Renter: sees vacant stalls, applies for one, cancels their own open application.
 *   Staff:  verifies an application (checks the renter) or rejects it.
 *   Admin:  approves (which assigns the stall) or rejects. The contract is made afterwards on the Lease page.
 * Statuses: Pending -> Verified -> Approved, or Rejected / Cancelled from any open state.
 */

/* GET /api/stalls/available?section=: vacant stalls a renter may apply for. */
route('GET', '/stalls/available', function (): void {
    $sql = "SELECT s.* , NULL AS tenant_name FROM stalls s WHERE s.status = 'Vacant'";
    $args = [];
    $section = $_GET['section'] ?? '';
    if (isset(STALL_SECTIONS[$section])) {
        $sql .= ' AND s.section = ?';
        $args[] = $section;
    }
    $sql .= ' ORDER BY s.section, s.stall_no';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $stalls = array_map('stall_json', $stmt->fetchAll());
    json_ok($stalls, ['meta' => ['total' => count($stalls)]]);
}, ['roles' => ['renter']]);

/* GET /api/applications/mine: the signed-in renter's own applications. */
route('GET', '/applications/mine', function (array $params, array $user): void {
    $stmt = db()->prepare(APPLICATION_SQL . ' WHERE a.tenant_id = ? ORDER BY a.id DESC');
    $stmt->execute([renter_tenant_id($user)]);
    json_ok(array_map('application_json', $stmt->fetchAll()));
}, ['roles' => ['renter']]);

/* POST /api/applications { stallId, message? }: a renter applies for a vacant stall. */
route('POST', '/applications', function (array $params, array $user): void {
    $tenantId = renter_tenant_id($user);
    $in = json_body();
    $stallId = $in['stallId'] ?? null;
    if (!is_int($stallId) && !(is_string($stallId) && ctype_digit($stallId))) {
        json_error('stallId', 'Choose a stall to apply for.', 422);
    }
    $stallId = (int) $stallId;
    $message = input_string($in, 'message', 0, 500, 'Message', false);
    $message = $message === '' ? null : $message;
    $details = application_details_input($in);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, status FROM tenants WHERE id = ? FOR UPDATE');
        $stmt->execute([$tenantId]);
        $tenant = $stmt->fetch();
        if (!$tenant || $tenant['status'] !== 'Active') {
            $pdo->rollBack();
            json_error('inactive', 'Your tenant record is not active, so you cannot apply right now. Contact the market office.', 403);
        }

        $stmt = $pdo->prepare('SELECT stall_no FROM stalls WHERE tenant_id = ? LIMIT 1');
        $stmt->execute([$tenantId]);
        $current = $stmt->fetchColumn();
        if ($current !== false) {
            $pdo->rollBack();
            json_error('already_assigned', 'You already have stall ' . $current . '. Ask the market office if you need another.', 409);
        }

        $stmt = $pdo->prepare('SELECT code FROM applications WHERE tenant_id = ? AND status IN ' . APPLICATION_OPEN_SQL . ' LIMIT 1');
        $stmt->execute([$tenantId]);
        $open = $stmt->fetchColumn();
        if ($open !== false) {
            $pdo->rollBack();
            json_error('open_application', 'You already have an open application (' . $open . '). Cancel it first to apply for a different stall.', 409);
        }

        $stall = find_stall($stallId, true);
        if ($stall['status'] !== 'Vacant') {
            $pdo->rollBack();
            json_error('unavailable', 'Stall ' . $stall['stall_no'] . ' is no longer available.', 409);
        }

        $pdo->prepare('INSERT INTO applications (code, tenant_id, stall_id, message, birthdate, address, business_name,
                                                 business_type, preferred_section, products_to_sell)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([temp_request_code(), $tenantId, $stallId, $message, $details['birthdate'], $details['address'],
                       $details['businessName'], $details['businessType'], $details['preferredSection'], $details['productsToSell']]);
        $id = (int) $pdo->lastInsertId();
        set_request_code('applications', 'APP', $id);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('application.create', (int) $user['id'], 'application', $id, ['stallNo' => $stall['stall_no']]);
    json_ok(application_json(find_application($id)), [], 201);
}, ['roles' => ['renter']]);

/* POST /api/applications/{id}/cancel: a renter withdraws their own open application. */
route('POST', '/applications/{id}/cancel', function (array $params, array $user): void {
    $id = (int) $params['id'];
    $tenantId = renter_tenant_id($user);

    $stmt = db()->prepare("UPDATE applications SET status = 'Cancelled' WHERE id = ? AND tenant_id = ? AND status IN " . APPLICATION_OPEN_SQL);
    $stmt->execute([$id, $tenantId]);
    if ($stmt->rowCount() === 0) {
        // Not theirs and not found look the same, so ids cannot be probed.
        $check = db()->prepare('SELECT status FROM applications WHERE id = ? AND tenant_id = ?');
        $check->execute([$id, $tenantId]);
        $status = $check->fetchColumn();
        if ($status === false) {
            json_error('not_found', 'That application no longer exists.', 404);
        }
        json_error('not_open', 'This application is already ' . strtolower((string) $status) . ' and cannot be cancelled.', 409);
    }
    audit('application.cancel', (int) $user['id'], 'application', $id);
    json_ok(application_json(find_application($id)));
}, ['roles' => ['renter']]);

/* GET /api/applications?status=&q=   (admin and staff) */
route('GET', '/applications', function (): void {
    $sql = APPLICATION_SQL . ' WHERE 1=1';
    $args = [];
    $status = $_GET['status'] ?? '';
    if (in_array($status, APPLICATION_STATUSES, true)) {
        $sql .= ' AND a.status = ?';
        $args[] = $status;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = like_term($q);
        $sql .= ' AND (a.code LIKE ? OR t.full_name LIKE ? OR s.stall_no LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    $sql .= ' ORDER BY a.id DESC';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $rows = array_map('application_json', $stmt->fetchAll());
    json_ok($rows, ['meta' => ['total' => count($rows)]]);
}, ['roles' => ['admin', 'staff']]);

/* POST /api/applications/{id}/verify { note? }: staff (or admin) confirms the renter's details were checked. */
route('POST', '/applications/{id}/verify', function (array $params, array $user): void {
    $id = (int) $params['id'];
    $note = input_note(json_body(), 'note', 'Note', false);

    $stmt = db()->prepare("UPDATE applications SET status = 'Verified', verified_by = ?, verified_at = NOW(), review_note = COALESCE(?, review_note)
                           WHERE id = ? AND status IN ('Pending','Incomplete Requirements')");
    $stmt->execute([$user['id'], $note, $id]);
    if ($stmt->rowCount() === 0) {
        $row = find_application($id);
        json_error('not_pending', 'This application is ' . strtolower($row['status']) . ', so it cannot be verified.', 409);
    }
    audit('application.verify', (int) $user['id'], 'application', $id);
    json_ok(application_json(find_application($id)));
}, ['roles' => ['admin', 'staff']]);

/* POST /api/applications/{id}/reject { note }: a reason is required. */
route('POST', '/applications/{id}/reject', function (array $params, array $user): void {
    $id = (int) $params['id'];
    $note = input_note(json_body(), 'note', 'Reason', true);

    $stmt = db()->prepare("UPDATE applications SET status = 'Rejected', reviewed_by = ?, reviewed_at = NOW(), review_note = ?
                           WHERE id = ? AND status IN " . APPLICATION_OPEN_SQL);
    $stmt->execute([$user['id'], $note, $id]);
    if ($stmt->rowCount() === 0) {
        $row = find_application($id);
        json_error('not_open', 'This application is already ' . strtolower($row['status']) . '.', 409);
    }
    audit('application.reject', (int) $user['id'], 'application', $id, ['note' => $note]);
    json_ok(application_json(find_application($id)));
}, ['roles' => ['admin', 'staff']]);

/* POST /api/applications/{id}/approve { note? }: admin only. Gives the stall to the applicant. */
route('POST', '/applications/{id}/approve', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $note = input_note(json_body(), 'note', 'Note', false);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $app = find_application($id, true);
        if (!in_array($app['status'], APPLICATION_OPEN, true)) {
            $pdo->rollBack();
            json_error('not_open', 'This application is already ' . strtolower($app['status']) . '.', 409);
        }

        $stall = find_stall((int) $app['stall_id'], true);
        $stmt = $pdo->prepare('SELECT id, full_name, status FROM tenants WHERE id = ? FOR UPDATE');
        $stmt->execute([$app['tenant_id']]);
        $tenant = $stmt->fetch();

        if (!$tenant || $tenant['status'] !== 'Active') {
            $pdo->rollBack();
            json_error('tenant', 'The applicant is not an active tenant, so a stall cannot be assigned. Activate the account first.', 422);
        }
        if ($stall['status'] !== 'Vacant') {
            $pdo->rollBack();
            json_error('unavailable', 'Stall ' . $stall['stall_no'] . ' is no longer vacant. Reject this application or ask the renter to choose another stall.', 409);
        }
        $stmt = $pdo->prepare('SELECT stall_no FROM stalls WHERE tenant_id = ? LIMIT 1');
        $stmt->execute([$app['tenant_id']]);
        $current = $stmt->fetchColumn();
        if ($current !== false) {
            $pdo->rollBack();
            json_error('already_assigned', $tenant['full_name'] . ' already has stall ' . $current . '.', 409);
        }

        $pdo->prepare("UPDATE stalls SET tenant_id = ?, status = 'Occupied' WHERE id = ?")->execute([$app['tenant_id'], $app['stall_id']]);
        // Approving also opens the lease: one year from today at the stall's monthly rate.
        // The admin can edit the dates or rent later in Lease & Contract.
        $pdo->prepare(
            "INSERT INTO contracts (code, tenant_id, stall_id, monthly_rent, start_date, end_date, status, created_by)
             VALUES (?, ?, ?, ?, CURDATE(), DATE_SUB(DATE_ADD(CURDATE(), INTERVAL 1 YEAR), INTERVAL 1 DAY), 'Active', ?)"
        )->execute(['TMP-' . bin2hex(random_bytes(6)), $app['tenant_id'], $app['stall_id'], $stall['monthly_rate'], $admin['id']]);
        $contractId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE contracts SET code = ? WHERE id = ?')->execute(['LC-' . str_pad((string) $contractId, 5, '0', STR_PAD_LEFT), $contractId]);
        // The applicant becomes a tenant: keep what they told us on their tenant profile (never overwrite what is there).
        $pdo->prepare('UPDATE tenants SET birthdate = COALESCE(birthdate, ?), address = COALESCE(address, ?),
                              business_name = COALESCE(business_name, ?), business_type = COALESCE(business_type, ?) WHERE id = ?')
            ->execute([$app['birthdate'], $app['address'], $app['business_name'], $app['business_type'], $app['tenant_id']]);
        $pdo->prepare("UPDATE applications SET status = 'Approved', reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?")
            ->execute([$admin['id'], $note, $id]);
        // Anyone else waiting for this stall is told it went to someone else.
        $pdo->prepare("UPDATE applications SET status = 'Rejected', reviewed_by = ?, reviewed_at = NOW(),
                              review_note = 'The stall was given to another applicant.'
                       WHERE stall_id = ? AND id <> ? AND status IN " . APPLICATION_OPEN_SQL)
            ->execute([$admin['id'], $app['stall_id'], $id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('application.approve', (int) $admin['id'], 'application', $id, ['stallNo' => $stall['stall_no'], 'tenantId' => (int) $app['tenant_id']]);
    audit('stall.assign', (int) $admin['id'], 'stall', (int) $app['stall_id'], ['tenantId' => (int) $app['tenant_id'], 'stallNo' => $stall['stall_no'], 'via' => $app['code']]);
    json_ok(application_json(find_application($id)));
}, ['roles' => ['admin']]);

/* ---------- details, documents, remarks, missing-document requests ---------- */

/* GET /api/applications/{id}: the full application with documents checklist and remarks. */
route('GET', '/applications/{id}', function (array $params, array $user): void {
    $app = visible_application((int) $params['id'], $user);
    $docs = application_documents((int) $app['id']);
    $types = [];
    foreach (APPLICATION_DOCUMENTS as $key => [$label, $required]) {
        $types[] = ['type' => $key, 'label' => $label, 'required' => $required];
    }
    json_ok(application_json($app) + $docs + [
        'remarks'       => application_remarks((int) $app['id']),
        'documentTypes' => $types,
    ]);
}, ['roles' => ['admin', 'staff', 'renter']]);

/* POST /api/applications/{id}/documents   multipart: type, file. Renter (own) or staff/admin. */
route('POST', '/applications/{id}/documents', function (array $params, array $user): void {
    $app = visible_application((int) $params['id'], $user);
    $id = (int) $app['id'];
    if (!in_array($app['status'], APPLICATION_OPEN, true)) {
        json_error('not_open', 'This application is already ' . strtolower($app['status']) . ', so documents can no longer be added.', 409);
    }

    $type = (string) ($_POST['type'] ?? '');
    if (!isset(APPLICATION_DOCUMENTS[$type])) {
        json_error('type', 'Choose which document you are uploading.', 422);
    }
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        json_error('file', 'Choose a file to upload.', 422);
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || (int) $file['size'] > APPLICATION_DOC_MAX_BYTES) {
        json_error('file', 'The file is too large. The limit is 5 MB.', 413);
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        json_error('file', 'The file could not be uploaded. Try again.', 422);
    }

    // Trust the file's content, not its name or the browser's claim.
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(APPLICATION_DOC_MIMES[$mime])) {
        json_error('file', 'Upload a PDF, JPG or PNG file.', 422);
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        find_application($id, true);
        $old = $pdo->prepare('SELECT id, stored_name FROM application_documents WHERE application_id = ? AND doc_type = ?');
        $old->execute([$id, $type]);
        $existing = $old->fetchAll();
        $remove = [];
        if ($type === 'other') {
            if (count($existing) >= APPLICATION_DOC_OTHER_LIMIT) {
                $pdo->rollBack();
                json_error('file', 'You can attach up to ' . APPLICATION_DOC_OTHER_LIMIT . ' other documents.', 409);
            }
        } else {
            $remove = $existing; // a new upload replaces the earlier one of the same type
        }

        $dir = application_upload_dir($id);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the uploads folder.');
        }
        $stored = bin2hex(random_bytes(16)) . '.' . APPLICATION_DOC_MIMES[$mime];
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
            throw new RuntimeException('Cannot save the uploaded file.');
        }
        $original = mb_substr(preg_replace('/[^\p{L}\p{N} ._()-]/u', '_', basename((string) $file['name'])) ?? 'document', 0, 150);

        foreach ($remove as $r) {
            $pdo->prepare('DELETE FROM application_documents WHERE id = ?')->execute([$r['id']]);
            @unlink($dir . '/' . $r['stored_name']);
        }
        $pdo->prepare('INSERT INTO application_documents (application_id, doc_type, stored_name, original_name, mime_type, size_bytes)
                       VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $type, $stored, $original, $mime, (int) $file['size']]);
        $docId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('application.document_upload', (int) $user['id'], 'application', $id, ['type' => $type, 'documentId' => $docId]);
    json_ok(application_documents($id), [], 201);
}, ['roles' => ['admin', 'staff', 'renter']]);

/** Loads one document of an application the user may see. */
function visible_document(array $params, array $user): array
{
    $app = visible_application((int) $params['id'], $user);
    $stmt = db()->prepare('SELECT * FROM application_documents WHERE id = ? AND application_id = ?');
    $stmt->execute([(int) $params['docId'], (int) $app['id']]);
    $doc = $stmt->fetch();
    if (!$doc) {
        json_error('not_found', 'That document no longer exists.', 404);
    }
    return [$app, $doc];
}

/* GET /api/applications/{id}/documents/{docId}[?download=1]: view or download the file (signed-in only). */
route('GET', '/applications/{id}/documents/{docId}', function (array $params, array $user): void {
    [$app, $doc] = visible_document($params, $user);
    $path = application_upload_dir((int) $app['id']) . '/' . basename($doc['stored_name']);
    if (!is_file($path)) {
        json_error('not_found', 'The file is missing from the server.', 404);
    }
    $disposition = isset($_GET['download']) ? 'attachment' : 'inline';
    $name = str_replace('"', '', $doc['original_name']);
    header('Content-Type: ' . $doc['mime_type']);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . $disposition . '; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}, ['roles' => ['admin', 'staff', 'renter']]);

/* DELETE /api/applications/{id}/documents/{docId}: the renter removes an unverified document while the application is open. */
route('DELETE', '/applications/{id}/documents/{docId}', function (array $params, array $user): void {
    [$app, $doc] = visible_document($params, $user);
    if (!in_array($app['status'], APPLICATION_OPEN, true)) {
        json_error('not_open', 'This application is already ' . strtolower($app['status']) . '.', 409);
    }
    if ($user['role'] === 'renter' && (int) $doc['verified'] === 1) {
        json_error('verified', 'This document was already verified by the market office and cannot be removed.', 409);
    }
    db()->prepare('DELETE FROM application_documents WHERE id = ?')->execute([$doc['id']]);
    @unlink(application_upload_dir((int) $app['id']) . '/' . basename($doc['stored_name']));
    audit('application.document_remove', (int) $user['id'], 'application', (int) $app['id'], ['type' => $doc['doc_type']]);
    json_ok(application_documents((int) $app['id']));
}, ['roles' => ['admin', 'staff', 'renter']]);

/* POST /api/applications/{id}/documents/{docId}/verify { verified: bool } */
route('POST', '/applications/{id}/documents/{docId}/verify', function (array $params, array $user): void {
    [$app, $doc] = visible_document($params, $user);
    $verified = (json_body()['verified'] ?? true) === false ? 0 : 1;
    db()->prepare('UPDATE application_documents SET verified = ?, verified_by = ?, verified_at = ' . ($verified ? 'NOW()' : 'NULL') . ' WHERE id = ?')
        ->execute([$verified, $verified ? $user['id'] : null, $doc['id']]);
    audit('application.document_verify', (int) $user['id'], 'application', (int) $app['id'], ['type' => $doc['doc_type'], 'verified' => (bool) $verified]);
    json_ok(application_documents((int) $app['id']));
}, ['roles' => ['admin', 'staff']]);

/* POST /api/applications/{id}/remarks { text }: adds a remark to the history. */
route('POST', '/applications/{id}/remarks', function (array $params, array $user): void {
    $app = find_application((int) $params['id']);
    $text = input_string(json_body(), 'text', 2, 500, 'Remark');
    add_application_remark((int) $app['id'], (int) $user['id'], 'Remark', $text);
    audit('application.remark', (int) $user['id'], 'application', (int) $app['id']);
    json_ok(application_remarks((int) $app['id']), [], 201);
}, ['roles' => ['admin', 'staff']]);

/* POST /api/applications/{id}/request-documents { documents: [type,...], note? }
 * Asks the renter for missing documents and sets the status to Incomplete Requirements. */
route('POST', '/applications/{id}/request-documents', function (array $params, array $user): void {
    $id = (int) $params['id'];
    $in = json_body();
    $list = $in['documents'] ?? null;
    if (!is_array($list) || count($list) === 0) {
        json_error('documents', 'Choose at least one missing document.', 422);
    }
    $labels = [];
    foreach (array_unique($list) as $type) {
        if (!is_string($type) || !isset(APPLICATION_DOCUMENTS[$type])) {
            json_error('documents', 'One of the chosen documents is not valid.', 422);
        }
        $labels[] = APPLICATION_DOCUMENTS[$type][0];
    }
    $note = input_note($in, 'note', 'Note', false);
    $text = 'Please submit: ' . implode('; ', $labels) . ($note !== null ? '. ' . $note : '.');

    $stmt = db()->prepare("UPDATE applications SET status = 'Incomplete Requirements', review_note = ?
                           WHERE id = ? AND status IN ('Pending','Verified','Incomplete Requirements')");
    $stmt->execute([mb_substr($text, 0, 255), $id]);
    if ($stmt->rowCount() === 0) {
        $row = find_application($id);
        if ($row['status'] !== 'Incomplete Requirements') {
            json_error('not_open', 'This application is already ' . strtolower($row['status']) . '.', 409);
        }
    }
    add_application_remark($id, (int) $user['id'], 'Request', $text);
    audit('application.request_documents', (int) $user['id'], 'application', $id, ['documents' => array_values($list)]);
    json_ok(application_json(find_application($id)));
}, ['roles' => ['admin', 'staff']]);

/* POST /api/applications/{id}/resubmit: the renter says the missing documents are now uploaded. */
route('POST', '/applications/{id}/resubmit', function (array $params, array $user): void {
    $id = (int) $params['id'];
    $stmt = db()->prepare("UPDATE applications SET status = 'Pending' WHERE id = ? AND tenant_id = ? AND status = 'Incomplete Requirements'");
    $stmt->execute([$id, renter_tenant_id($user)]);
    if ($stmt->rowCount() === 0) {
        json_error('not_incomplete', 'This application is not waiting for documents.', 409);
    }
    add_application_remark($id, (int) $user['id'], 'Remark', 'The applicant submitted the requested documents.');
    audit('application.resubmit', (int) $user['id'], 'application', $id);
    json_ok(application_json(find_application($id)));
}, ['roles' => ['renter']]);
