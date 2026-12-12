<?php
declare(strict_types=1);

/* Stalls and tenants: shared queries and rules. */

const STALL_SECTIONS = [
    'Meat'       => 'MEA',
    'Fish'       => 'FIS',
    'Vegetables' => 'VEG',
    'Rice'       => 'RIC',
    'Wholesale'  => 'WHO',
];
const STALL_STATUSES = ['Vacant', 'Occupied', 'Maintenance'];

const STALL_SQL =
    'SELECT s.*, t.full_name AS tenant_name
     FROM stalls s LEFT JOIN tenants t ON t.id = s.tenant_id';

function stall_json(array $row): array
{
    return [
        'id'          => (int) $row['id'],
        'stallNo'     => $row['stall_no'],
        'section'     => $row['section'],
        'location'    => $row['location'] ?? null,
        'monthlyRate' => (float) $row['monthly_rate'],
        'status'      => $row['status'],
        'tenantId'    => $row['tenant_id'] === null ? null : (int) $row['tenant_id'],
        'tenantName'  => $row['tenant_name'],
        'notes'       => $row['notes'],
    ];
}

function find_stall(int $id, bool $lock = false): array
{
    $stmt = db()->prepare(STALL_SQL . ' WHERE s.id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('not_found', 'That stall no longer exists.', 404);
    }
    return $row;
}

/** The lowest unused number for the section, such as MEA-001. */
function next_stall_no(string $section): string
{
    $code = STALL_SECTIONS[$section];
    $stmt = db()->prepare('SELECT stall_no FROM stalls WHERE section = ?');
    $stmt->execute([$section]);
    $used = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $no) {
        if (preg_match('/^' . $code . '-(\d+)$/', (string) $no, $m)) {
            $used[(int) $m[1]] = true;
        }
    }
    $n = 1;
    while (isset($used[$n])) {
        $n++;
    }
    return $code . '-' . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
}

function input_section(array $in): string
{
    $section = $in['section'] ?? '';
    if (!is_string($section) || !isset(STALL_SECTIONS[$section])) {
        json_error('section', 'Choose a section: ' . implode(', ', array_keys(STALL_SECTIONS)) . '.', 422);
    }
    return $section;
}

function input_rate(array $in): float
{
    $rate = $in['monthlyRate'] ?? null;
    if (is_string($rate) && is_numeric($rate)) {
        $rate = (float) $rate;
    }
    if (!is_int($rate) && !is_float($rate)) {
        json_error('monthlyRate', 'Enter the monthly rental rate.', 422);
    }
    if (!is_finite((float) $rate) || $rate <= 0 || $rate > 9999999.99) {
        json_error('monthlyRate', 'The monthly rate must be between 0.01 and 9,999,999.99.', 422);
    }
    $rounded = round((float) $rate, 2);
    if ($rounded <= 0) {
        json_error('monthlyRate', 'The monthly rate must be between 0.01 and 9,999,999.99.', 422);
    }
    return $rounded;
}

function input_location(array $in): ?string
{
    $location = input_string($in, 'location', 0, 120, 'Location', false);
    return $location === '' ? null : $location;
}

function input_notes(array $in): ?string
{
    $notes = input_string($in, 'notes', 0, 255, 'Notes', false);
    return $notes === '' ? null : $notes;
}

/* ---------- tenants ---------- */

/**
 * SQL that is true for an unpaid bill past its grace period: later than the due
 * date and later than the "overdue after day" of the billing month.
 */
function overdue_condition(string $alias = 'b'): string
{
    return "($alias.status = 'Unpaid' AND CURDATE() > GREATEST($alias.due_date,
            DATE_ADD(STR_TO_DATE(CONCAT($alias.period, '-01'), '%Y-%m-%d'),
                     INTERVAL GREATEST(1, LEAST(
                         COALESCE((SELECT CAST(value AS UNSIGNED) FROM settings WHERE name = 'overdue_after_day'), 5),
                         DAY(LAST_DAY(STR_TO_DATE(CONCAT($alias.period, '-01'), '%Y-%m-%d'))))) - 1 DAY)))";
}

function tenant_sql(): string
{
    return "SELECT t.*, s.id AS stall_id, s.stall_no, s.section,
                   (SELECT COUNT(*) FROM billing b WHERE b.tenant_id = t.id) AS bill_count,
                   (SELECT COALESCE(SUM(b.amount), 0) FROM billing b WHERE b.tenant_id = t.id AND b.status = 'Unpaid') AS owed,
                   (SELECT COUNT(*) FROM billing b WHERE b.tenant_id = t.id AND " . overdue_condition('b') . ") AS overdue_count
            FROM tenants t LEFT JOIN stalls s ON s.tenant_id = t.id";
}

/**
 * SQL condition: the tenant is not an unapproved self-registration. A stranger who signs up
 * gets a tenant row right away (so approval is one click), but until an admin approves the
 * account they are not a tenant of the market and must not be listed, counted or billed.
 */
function approved_tenant_condition(string $alias = 't'): string
{
    return "($alias.user_id IS NULL OR NOT EXISTS (SELECT 1 FROM users pu WHERE pu.id = $alias.user_id AND pu.status = 'Pending'))";
}

function tenant_json(array $row): array
{
    return [
        'id'           => (int) $row['id'],
        'userId'       => $row['user_id'] === null ? null : (int) $row['user_id'],
        'fullName'     => $row['full_name'],
        'mobile'       => $row['mobile'],
        'email'        => $row['email'],
        'address'      => $row['address'],
        'birthdate'    => $row['birthdate'],
        'businessName' => $row['business_name'],
        'businessType' => $row['business_type'],
        'status'       => $row['status'],
        'stallId'      => $row['stall_id'] === null ? null : (int) $row['stall_id'],
        'stallNo'      => $row['stall_no'],
        'section'      => $row['section'],
        'billCount'    => (int) $row['bill_count'],
        'owed'         => (float) $row['owed'],
        'overdueCount' => (int) $row['overdue_count'],
    ];
}

function find_tenant(int $id): array
{
    $stmt = db()->prepare(tenant_sql() . ' WHERE t.id = ? AND ' . approved_tenant_condition());
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('not_found', 'That tenant no longer exists.', 404);
    }
    return $row;
}
