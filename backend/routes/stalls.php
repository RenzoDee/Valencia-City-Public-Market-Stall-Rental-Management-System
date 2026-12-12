<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';

/* GET /api/stalls?section=&status=&q=   (admin and staff) */
route('GET', '/stalls', function (): void {
    $sql = STALL_SQL . ' WHERE 1=1';
    $args = [];

    $section = $_GET['section'] ?? '';
    if (isset(STALL_SECTIONS[$section])) {
        $sql .= ' AND s.section = ?';
        $args[] = $section;
    }
    $status = $_GET['status'] ?? '';
    if (in_array($status, STALL_STATUSES, true)) {
        $sql .= ' AND s.status = ?';
        $args[] = $status;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $sql .= ' AND (s.stall_no LIKE ? OR s.section LIKE ? OR s.location LIKE ? OR t.full_name LIKE ?)';
        array_push($args, $like, $like, $like, $like);
    }
    $sql .= ' ORDER BY s.section, s.stall_no';

    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $stalls = array_map('stall_json', $stmt->fetchAll());
    json_ok($stalls, ['meta' => ['total' => count($stalls)]]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/stalls/next-number?section=Meat: the number a new stall in that section would get. */
route('GET', '/stalls/next-number', function (): void {
    json_ok(['stallNo' => next_stall_no(input_section(['section' => $_GET['section'] ?? '']))]);
}, ['roles' => ['admin']]);

/* POST /api/stalls: add a vacant stall. The number is made by the server. */
route('POST', '/stalls', function (array $params, array $admin): void {
    $in = json_body();
    $section = input_section($in);
    $rate = input_rate($in);
    $notes = input_notes($in);
    $location = input_location($in);

    $pdo = db();
    for ($attempt = 0; $attempt < 3; $attempt++) {
        try {
            $stallNo = next_stall_no($section);
            $pdo->prepare('INSERT INTO stalls (stall_no, section, location, monthly_rate, notes) VALUES (?, ?, ?, ?, ?)')
                ->execute([$stallNo, $section, $location, $rate, $notes]);
            $id = (int) $pdo->lastInsertId();
            audit('stall.create', $admin['id'], 'stall', $id, ['stallNo' => $stallNo, 'rate' => $rate]);
            json_ok(stall_json(find_stall($id)), [], 201);
        } catch (PDOException $error) {
            if ($error->getCode() !== '23000') {
                throw $error;
            }
            // Someone took that number a moment ago: pick the next free one.
        }
    }
    json_error('stallNo', 'Could not make a stall number. Please try again.', 409);
}, ['roles' => ['admin']]);

/* PATCH /api/stalls/{id}: change section, rate, notes, or set Vacant/Maintenance. Assigning goes through /assign. */
route('PATCH', '/stalls/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $in = json_body();
    $has = fn(string $key): bool => array_key_exists($key, $in);

    $inSection = $has('section') ? input_section($in) : null;
    $inRate    = $has('monthlyRate') ? input_rate($in) : null;
    $inNotes   = $has('notes') ? input_notes($in) : null;
    $inLocation = $has('location') ? input_location($in) : null;
    $inStatus  = null;
    if ($has('status')) {
        $inStatus = $in['status'];
        if (!is_string($inStatus) || !in_array($inStatus, ['Vacant', 'Occupied', 'Maintenance'], true)) {
            json_error('status', 'Status must be Vacant or Maintenance.', 422);
        }
    }

    $pdo = db();
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $sectionChanged = false;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(STALL_SQL . ' WHERE s.id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if (!$row) {
                $pdo->rollBack();
                json_error('not_found', 'That stall no longer exists.', 404);
            }

            $section = $inSection ?? $row['section'];
            $rate    = $inRate ?? (float) $row['monthly_rate'];
            $notes   = $has('notes') ? $inNotes : $row['notes'];
            $location = $has('location') ? $inLocation : $row['location'];
            $status  = $inStatus ?? $row['status'];

            if ($inStatus !== null) {
                if ($status === 'Occupied' && $row['status'] !== 'Occupied') {
                    $pdo->rollBack();
                    json_error('status', 'To occupy a stall, assign a tenant to it from Tenant Management.', 422);
                }
                if ($row['tenant_id'] !== null && $status !== 'Occupied') {
                    $pdo->rollBack();
                    json_error('status', 'This stall has a tenant. Remove the tenant first.', 409);
                }
            }

            $stallNo = $row['stall_no'];
            $sectionChanged = $section !== $row['section'];
            if ($sectionChanged) {
                if ($row['tenant_id'] !== null) {
                    $pdo->rollBack();
                    json_error('section', 'Remove the tenant before moving this stall to another section.', 409);
                }
                $stallNo = next_stall_no($section);
            }

            $pdo->prepare('UPDATE stalls SET stall_no = ?, section = ?, location = ?, monthly_rate = ?, status = ?, notes = ? WHERE id = ?')
                ->execute([$stallNo, $section, $location, $rate, $status, $notes, $id]);
            $pdo->commit();

            audit('stall.update', $admin['id'], 'stall', $id, ['stallNo' => $stallNo]);
            json_ok(stall_json(find_stall($id)));
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($error->getCode() === '23000' && $sectionChanged) {
                // Someone took that stall number a moment ago: retry with a fresh snapshot.
                continue;
            }
            if ($error->getCode() === '23000') {
                json_error('stallNo', 'That stall number is already in use.', 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
    json_error('stallNo', 'Could not make a stall number. Please try again.', 409);
}, ['roles' => ['admin']]);

/* DELETE /api/stalls/{id}: only a stall nobody has used. */
route('DELETE', '/stalls/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(STALL_SQL . ' WHERE s.id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->rollBack();
            json_error('not_found', 'That stall no longer exists.', 404);
        }

        if ($row['tenant_id'] !== null) {
            $pdo->rollBack();
            json_error('has_history', 'This stall has a tenant. Remove the tenant before deleting the stall.', 409);
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM contracts WHERE stall_id = ?');
        $stmt->execute([$id]);
        if ((int) $stmt->fetchColumn() > 0) {
            $pdo->rollBack();
            json_error('has_history', 'This stall has contract records, so it cannot be deleted. Set it to Maintenance instead.', 409);
        }

        $pdo->prepare('DELETE FROM stalls WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($error->getCode() === '23000') {
            json_error('has_history', 'This stall has linked records, so it cannot be deleted. Set it to Maintenance instead.', 409);
        }
        throw $error;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('stall.delete', $admin['id'], 'stall', $id, ['stallNo' => $row['stall_no']]);
    json_ok(['id' => $id]);
}, ['roles' => ['admin']]);

/* POST /api/stalls/{id}/assign  { tenantId }: put an active tenant in a vacant stall. */
route('POST', '/stalls/{id}/assign', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $in = json_body();
    $tenantId = $in['tenantId'] ?? null;
    if (!is_int($tenantId) && !(is_string($tenantId) && ctype_digit($tenantId))) {
        json_error('tenantId', 'Choose a tenant.', 422);
    }
    $tenantId = (int) $tenantId;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stall = find_stall($id, true);
        $stmt = $pdo->prepare('SELECT id, full_name, status FROM tenants WHERE id = ? FOR UPDATE');
        $stmt->execute([$tenantId]);
        $tenant = $stmt->fetch();

        if (!$tenant) {
            $pdo->rollBack();
            json_error('tenantId', 'That tenant no longer exists.', 404);
        }
        if ($tenant['status'] !== 'Active') {
            $pdo->rollBack();
            json_error('tenantId', $tenant['full_name'] . ' is inactive and cannot be assigned a stall.', 422);
        }
        if ($stall['status'] !== 'Vacant') {
            $pdo->rollBack();
            json_error('unavailable', 'Stall ' . $stall['stall_no'] . ' is not vacant.', 409);
        }
        $stmt = $pdo->prepare('SELECT stall_no FROM stalls WHERE tenant_id = ? LIMIT 1');
        $stmt->execute([$tenantId]);
        $current = $stmt->fetchColumn();
        if ($current !== false) {
            $pdo->rollBack();
            json_error('already_assigned', $tenant['full_name'] . ' already has stall ' . $current . '.', 409);
        }

        $pdo->prepare("UPDATE stalls SET tenant_id = ?, status = 'Occupied' WHERE id = ?")->execute([$tenantId, $id]);
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('stall.assign', $admin['id'], 'stall', $id, ['tenantId' => $tenantId, 'stallNo' => $stall['stall_no']]);
    json_ok(stall_json(find_stall($id)));
}, ['roles' => ['admin']]);

/* POST /api/stalls/{id}/release: take the tenant out of the stall. */
route('POST', '/stalls/{id}/release', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $row = find_stall($id, true);

        if ($row['tenant_id'] === null) {
            $pdo->rollBack();
            json_error('unavailable', 'Stall ' . $row['stall_no'] . ' has no tenant.', 409);
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM contracts WHERE stall_id = ? AND tenant_id = ? AND status <> 'Terminated' AND end_date >= CURDATE()");
        $stmt->execute([$id, $row['tenant_id']]);
        if ((int) $stmt->fetchColumn() > 0) {
            $pdo->rollBack();
            json_error('active_contract', 'This tenant has an active contract on the stall. End the contract first.', 409);
        }

        $pdo->prepare("UPDATE stalls SET tenant_id = NULL, status = 'Vacant' WHERE id = ?")->execute([$id]);
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    audit('stall.release', $admin['id'], 'stall', $id, ['tenantId' => (int) $row['tenant_id'], 'stallNo' => $row['stall_no']]);
    json_ok(stall_json(find_stall($id)));
}, ['roles' => ['admin']]);
