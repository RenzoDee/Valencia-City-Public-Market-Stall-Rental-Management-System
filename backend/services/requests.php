<?php
declare(strict_types=1);

/*
 * Rental applications (a renter asks for a vacant stall) and maintenance requests
 * (a renter reports a problem at their stall): shared queries and rules.
 */

/* ---------- applications ---------- */

/* 'Verified' is shown to people as "Under Review". */
const APPLICATION_STATUSES = ['Pending', 'Verified', 'Incomplete Requirements', 'Approved', 'Rejected', 'Cancelled'];
const APPLICATION_OPEN = ['Pending', 'Verified', 'Incomplete Requirements'];
/** The same list as an SQL fragment, for queries that look for unfinished applications. */
const APPLICATION_OPEN_SQL = "('Pending','Verified','Incomplete Requirements')";

/* Required documents: key => [label, required]. "As applicable / when required" ones are optional. */
const APPLICATION_DOCUMENTS = [
    'application_form'  => ['Application Form', true],
    'government_id'     => ['Valid Government ID', true],
    'barangay_clearance' => ['Barangay Clearance', true],
    'cedula'            => ['Cedula', true],
    'dti_sec_cda'       => ['DTI / SEC / CDA Registration (as applicable)', false],
    'bir_registration'  => ['BIR Certificate of Registration (as applicable)', false],
    'health_certificate' => ['Health Certificate (when applicable)', false],
    'sanitary_permit'   => ['Sanitary Permit (as applicable)', false],
    'fire_safety'       => ['Fire Safety Inspection Certificate (when required)', false],
    'other'             => ['Other Supporting Documents', false],
];
const APPLICATION_DOC_MAX_BYTES = 5 * 1024 * 1024;
const APPLICATION_DOC_OTHER_LIMIT = 5;
const APPLICATION_DOC_MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

function application_upload_dir(int $applicationId): string
{
    return VALCITY_ROOT . '/uploads/applications/' . $applicationId;
}

function application_document_json(array $row): array
{
    return [
        'id'           => (int) $row['id'],
        'type'         => $row['doc_type'],
        'label'        => APPLICATION_DOCUMENTS[$row['doc_type']][0] ?? $row['doc_type'],
        'fileName'     => $row['original_name'],
        'mimeType'     => $row['mime_type'],
        'size'         => (int) $row['size_bytes'],
        'verified'     => (bool) $row['verified'],
        'verifiedBy'   => $row['verified_by_name'] ?? null,
        'verifiedAt'   => $row['verified_at'],
        'uploadedAt'   => $row['uploaded_at'],
    ];
}

/** Documents of one application plus the checklist: which required types are still missing. */
function application_documents(int $applicationId): array
{
    $stmt = db()->prepare('SELECT d.*, u.full_name AS verified_by_name FROM application_documents d
                           LEFT JOIN users u ON u.id = d.verified_by
                           WHERE d.application_id = ? ORDER BY d.id');
    $stmt->execute([$applicationId]);
    $docs = array_map('application_document_json', $stmt->fetchAll());
    $have = array_column($docs, 'type');
    $missing = [];
    foreach (APPLICATION_DOCUMENTS as $key => [$label, $required]) {
        if ($required && !in_array($key, $have, true)) {
            $missing[] = ['type' => $key, 'label' => $label];
        }
    }
    return ['documents' => $docs, 'missingRequired' => $missing];
}

function application_remarks(int $applicationId): array
{
    $stmt = db()->prepare('SELECT r.*, u.full_name FROM application_remarks r
                           LEFT JOIN users u ON u.id = r.user_id
                           WHERE r.application_id = ? ORDER BY r.id DESC');
    $stmt->execute([$applicationId]);
    return array_map(static fn (array $r): array => [
        'id' => (int) $r['id'], 'kind' => $r['kind'], 'text' => $r['body'],
        'by' => $r['full_name'], 'at' => $r['created_at'],
    ], $stmt->fetchAll());
}

function add_application_remark(int $applicationId, ?int $userId, string $kind, string $text): void
{
    db()->prepare('INSERT INTO application_remarks (application_id, user_id, kind, body) VALUES (?, ?, ?, ?)')
        ->execute([$applicationId, $userId, $kind, mb_substr($text, 0, 500)]);
}

const APPLICATION_SQL =
    'SELECT a.*, t.full_name AS tenant_name, t.mobile AS tenant_mobile, t.email AS tenant_email,
            t.address AS tenant_address,
            (SELECT COUNT(*) FROM application_documents d WHERE d.application_id = a.id) AS document_count,
            s.stall_no, s.section, s.monthly_rate, s.status AS stall_status,
            vu.full_name AS verified_by_name, ru.full_name AS reviewed_by_name
     FROM applications a
     JOIN tenants t ON t.id = a.tenant_id
     JOIN stalls s ON s.id = a.stall_id
     LEFT JOIN users vu ON vu.id = a.verified_by
     LEFT JOIN users ru ON ru.id = a.reviewed_by';

function application_json(array $row): array
{
    return [
        'id'             => (int) $row['id'],
        'code'           => $row['code'],
        'tenantId'       => (int) $row['tenant_id'],
        'tenantName'     => $row['tenant_name'],
        'tenantMobile'   => $row['tenant_mobile'],
        'tenantEmail'    => $row['tenant_email'],
        'address'        => $row['address'] ?? $row['tenant_address'],
        'birthdate'      => $row['birthdate'],
        'businessName'   => $row['business_name'],
        'businessType'   => $row['business_type'],
        'preferredSection' => $row['preferred_section'],
        'productsToSell' => $row['products_to_sell'],
        'documentCount'  => (int) $row['document_count'],
        'stallId'        => (int) $row['stall_id'],
        'stallNo'        => $row['stall_no'],
        'section'        => $row['section'],
        'monthlyRate'    => (float) $row['monthly_rate'],
        'stallStatus'    => $row['stall_status'],
        'message'        => $row['message'],
        'status'         => $row['status'],
        'verifiedBy'     => $row['verified_by_name'],
        'verifiedAt'     => $row['verified_at'],
        'reviewedBy'     => $row['reviewed_by_name'],
        'reviewedAt'     => $row['reviewed_at'],
        'reviewNote'     => $row['review_note'],
        'createdAt'      => $row['created_at'],
    ];
}

function find_application(int $id, bool $lock = false): array
{
    $stmt = db()->prepare(APPLICATION_SQL . ' WHERE a.id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('not_found', 'That application no longer exists.', 404);
    }
    return $row;
}

/** Gives a freshly inserted row its readable code, such as APP-00012. */
function set_request_code(string $table, string $prefix, int $id): void
{
    if (!in_array($table, ['applications', 'maintenance_requests'], true)) {
        throw new InvalidArgumentException('Unknown table.');
    }
    db()->prepare("UPDATE $table SET code = ? WHERE id = ?")
        ->execute([$prefix . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
}

/** A throwaway unique code used until the real one (made from the id) is known. */
function temp_request_code(): string
{
    return 'TMP-' . bin2hex(random_bytes(6));
}

/** The signed-in renter's tenant id, or a 403 when the account is not linked to a tenant. */
function renter_tenant_id(array $user): int
{
    if ($user['tenantId'] === null) {
        json_error('no_tenant', 'Your account is not linked to a tenant record. Contact the market office.', 403);
    }
    return (int) $user['tenantId'];
}

function input_note(array $in, string $key, string $label, bool $required): ?string
{
    $value = input_string($in, $key, $required ? 3 : 0, 255, $label, $required);
    return $value === '' ? null : $value;
}

/* ---------- maintenance ---------- */

const MAINTENANCE_CATEGORIES = ['Plumbing', 'Electrical', 'Structural', 'Cleaning', 'Other'];
const MAINTENANCE_PRIORITIES = ['Low', 'Normal', 'High'];
const MAINTENANCE_STATUSES   = ['Open', 'In Progress', 'Resolved', 'Cancelled'];
/** A renter can have this many unfinished requests at once. */
const MAINTENANCE_OPEN_LIMIT = 10;

const MAINTENANCE_SQL =
    'SELECT m.*, t.full_name AS tenant_name, t.mobile AS tenant_mobile, s.stall_no, s.section,
            hu.full_name AS handled_by_name, au.full_name AS assigned_to_name
     FROM maintenance_requests m
     LEFT JOIN tenants t ON t.id = m.tenant_id
     JOIN stalls s ON s.id = m.stall_id
     LEFT JOIN users hu ON hu.id = m.handled_by
     LEFT JOIN users au ON au.id = m.assigned_to';

function maintenance_json(array $row): array
{
    return [
        'id'           => (int) $row['id'],
        'code'         => $row['code'],
        'tenantId'     => $row['tenant_id'] === null ? null : (int) $row['tenant_id'],
        'tenantName'   => $row['tenant_name'],
        'tenantMobile' => $row['tenant_mobile'],
        'stallId'      => (int) $row['stall_id'],
        'stallNo'      => $row['stall_no'],
        'section'      => $row['section'],
        'assignedToId' => $row['assigned_to'] === null ? null : (int) $row['assigned_to'],
        'assignedTo'   => $row['assigned_to_name'],
        'cost'         => $row['cost'] === null ? null : (float) $row['cost'],
        'reportedOn'   => $row['reported_on'] ?? substr((string) $row['created_at'], 0, 10),
        'category'     => $row['category'],
        'priority'     => $row['priority'],
        'description'  => $row['description'],
        'status'       => $row['status'],
        'staffNote'    => $row['staff_note'],
        'handledBy'    => $row['handled_by_name'],
        'resolvedAt'   => $row['resolved_at'],
        'createdAt'    => $row['created_at'],
    ];
}

function find_maintenance(int $id, bool $lock = false): array
{
    $stmt = db()->prepare(MAINTENANCE_SQL . ' WHERE m.id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('not_found', 'That request no longer exists.', 404);
    }
    return $row;
}

/** A search box value made safe for LIKE. */
function like_term(string $q): string
{
    return '%' . addcslashes(mb_substr(trim($q), 0, 60), '%_\\') . '%';
}

/* ---------- application details (applicant + business) ---------- */

/** Reads and checks the applicant / business fields sent with a new application. */
function application_details_input(array $in): array
{
    $birthdate = input_string($in, 'birthdate', 10, 10, 'Birthdate');
    $date = DateTime::createFromFormat('!Y-m-d', $birthdate);
    if (!$date || $date->format('Y-m-d') !== $birthdate) {
        json_error('birthdate', 'Enter the birthdate as a valid date.', 422);
    }
    $age = $date->diff(new DateTime('today'));
    if ($date > new DateTime('today') || $age->y < 18 || $age->y > 110) {
        json_error('birthdate', 'The applicant must be at least 18 years old.', 422);
    }

    $address = input_string($in, 'address', 0, 255, 'Address', false);
    $section = input_string($in, 'preferredSection', 0, 20, 'Preferred section', false);
    if ($section !== '' && !isset(STALL_SECTIONS[$section])) {
        json_error('preferredSection', 'Choose Meat, Fish, Vegetables, Rice or Wholesale.', 422);
    }

    return [
        'birthdate'        => $birthdate,
        'address'          => $address === '' ? null : $address,
        'businessName'     => input_string($in, 'businessName', 2, 120, 'Business name'),
        'businessType'     => input_string($in, 'businessType', 2, 80, 'Business type'),
        'preferredSection' => $section === '' ? null : $section,
        'productsToSell'   => input_string($in, 'productsToSell', 3, 255, 'Products to sell'),
    ];
}

/** An application the signed-in user may see: admin and staff any, a renter only their own (else 404). */
function visible_application(int $id, array $user): array
{
    $row = find_application($id);
    if ($user['role'] === 'renter' && (int) $row['tenant_id'] !== renter_tenant_id($user)) {
        json_error('not_found', 'That application no longer exists.', 404);
    }
    return $row;
}
