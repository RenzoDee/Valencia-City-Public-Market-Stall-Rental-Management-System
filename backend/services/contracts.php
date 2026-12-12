<?php
declare(strict_types=1);

/* Contracts: one tenant, one stall, one agreed rent for a period of dates. */

const CONTRACT_SQL =
    'SELECT c.*, t.full_name AS tenant_name, t.mobile AS tenant_mobile, t.address AS tenant_address,
            t.business_name AS tenant_business, s.stall_no, s.section,
            (SELECT r.code FROM contracts r WHERE r.id = c.renewed_from) AS renewed_from_code
     FROM contracts c
     JOIN tenants t ON t.id = c.tenant_id
     JOIN stalls s ON s.id = c.stall_id';

/** What the page shows: Terminated, Pending (not started), Expired (ended) or Active. */
function contract_display_status(array $row): string
{
    if ($row['status'] === 'Terminated') {
        return 'Terminated';
    }
    $today = date('Y-m-d');
    if ($row['status'] === 'Pending' || $today < $row['start_date']) {
        return 'Pending';
    }
    return $today > $row['end_date'] ? 'Expired' : 'Active';
}

function contract_json(array $row): array
{
    return [
        'id'          => (int) $row['id'],
        'code'        => $row['code'],
        'tenantId'    => (int) $row['tenant_id'],
        'tenantName'  => $row['tenant_name'],
        'stallId'     => (int) $row['stall_id'],
        'stallNo'     => $row['stall_no'],
        'section'     => $row['section'],
        'tenantMobile'   => $row['tenant_mobile'],
        'tenantAddress'  => $row['tenant_address'],
        'businessName'   => $row['tenant_business'],
        'renewedFrom'    => $row['renewed_from_code'],
        'monthlyRent' => (float) $row['monthly_rent'],
        'startDate'   => $row['start_date'],
        'endDate'     => $row['end_date'],
        'status'      => contract_display_status($row),
    ];
}

function find_contract(int $id): array
{
    $stmt = db()->prepare(CONTRACT_SQL . ' WHERE c.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('not_found', 'That contract no longer exists.', 404);
    }
    return $row;
}

function input_date(array $in, string $key, string $label): string
{
    $value = $in[$key] ?? '';
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        json_error($key, "$label must be a valid date (YYYY-MM-DD).", 422);
    }
    return $value;
}

/** Stops a contract whose dates overlap another live contract on the same stall. */
function assert_no_overlap(int $stallId, string $start, string $end, ?int $exceptId): void
{
    $stmt = db()->prepare(
        "SELECT code, start_date, end_date FROM contracts
         WHERE stall_id = ? AND id <> ? AND status <> 'Terminated'
           AND start_date <= ? AND end_date >= ? LIMIT 1"
    );
    $stmt->execute([$stallId, $exceptId ?? 0, $end, $start]);
    $other = $stmt->fetch();
    if ($other) {
        json_error('overlap',
            'This stall already has contract ' . $other['code'] . ' from ' . $other['start_date'] . ' to ' . $other['end_date'] . '.', 409);
    }
}

/** The stall must be occupied, because the contract belongs to that stall's tenant. */
function stall_tenant_or_fail(int $stallId): array
{
    $stmt = db()->prepare(
        'SELECT s.id, s.stall_no, s.tenant_id, t.full_name AS tenant_name, t.status AS tenant_status
         FROM stalls s LEFT JOIN tenants t ON t.id = s.tenant_id WHERE s.id = ?'
    );
    $stmt->execute([$stallId]);
    $stall = $stmt->fetch();
    if (!$stall) {
        json_error('stallId', 'That stall no longer exists.', 404);
    }
    if ($stall['tenant_id'] === null) {
        json_error('stallId', 'Stall ' . $stall['stall_no'] . ' has no tenant. Assign a tenant first.', 422);
    }
    // A contract is billed every month, and billing skips Inactive tenants.
    if ($stall['tenant_status'] !== 'Active') {
        json_error('stallId', $stall['tenant_name'] . ' is not an active tenant, so a contract cannot be made for stall ' . $stall['stall_no'] . '. Activate the account or release the stall first.', 422);
    }
    return $stall;
}

function input_contract_fields(array $in): array
{
    $stallId = $in['stallId'] ?? null;
    if (!is_int($stallId) && !(is_string($stallId) && ctype_digit($stallId))) {
        json_error('stallId', 'Choose a stall.', 422);
    }
    $rent = $in['monthlyRent'] ?? null;
    if (is_string($rent) && is_numeric($rent)) {
        $rent = (float) $rent;
    }
    if ((!is_int($rent) && !is_float($rent)) || !is_finite((float) $rent) || $rent <= 0 || $rent > 9999999.99) {
        json_error('monthlyRent', 'Enter a monthly rent between 0.01 and 9,999,999.99.', 422);
    }
    $rent = round((float) $rent, 2);
    if ($rent <= 0) {
        json_error('monthlyRent', 'Enter a monthly rent between 0.01 and 9,999,999.99.', 422);
    }
    $start = input_date($in, 'startDate', 'Start date');
    $end = input_date($in, 'endDate', 'End date');
    if ($end <= $start) {
        json_error('endDate', 'End date must be after the start date.', 422);
    }
    return [(int) $stallId, $rent, $start, $end];
}
