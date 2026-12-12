<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';
require_once VALCITY_BACKEND . '/services/users.php';

/*
 * Tenants. A renter's tenant record is created with their account (Users Management); the admin can also
 * add a walk-in tenant here (no portal login) and edit any tenant's profile.
 * GET /api/tenants?q=&section=&unassigned=1   (admin and staff)
 */

/** Profile fields shared by add and edit. $partial: only the keys present are returned. */
function tenant_profile_input(array $in, bool $partial): array
{
    $out = [];
    $has = static fn (string $k): bool => !$partial || array_key_exists($k, $in);

    if ($has('fullName')) {
        $out['full_name'] = input_string($in, 'fullName', 2, 120, 'Full name');
    }
    if ($has('mobile')) {
        $out['mobile'] = input_mobile($in, 'mobile', false);
    }
    if ($has('email')) {
        $out['email'] = input_email($in, 'email', false);
    }
    if ($has('address')) {
        $v = input_string($in, 'address', 0, 255, 'Address', false);
        $out['address'] = $v === '' ? null : $v;
    }
    if ($has('birthdate')) {
        $v = input_string($in, 'birthdate', 0, 10, 'Birthdate', false);
        if ($v !== '') {
            $d = DateTime::createFromFormat('!Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v || $d > new DateTime('today')) {
                json_error('birthdate', 'Enter a valid birthdate that is not in the future.', 422);
            }
        }
        $out['birthdate'] = $v === '' ? null : $v;
    }
    foreach (['businessName' => ['business_name', 'Business name', 120], 'businessType' => ['business_type', 'Business type', 80]] as $key => [$col, $label, $max]) {
        if ($has($key)) {
            $v = input_string($in, $key, 0, $max, $label, false);
            $out[$col] = $v === '' ? null : $v;
        }
    }
    if (array_key_exists('status', $in)) {
        if (!in_array($in['status'], ['Active', 'Inactive'], true)) {
            json_error('status', 'Choose Active or Inactive.', 422);
        }
        $out['status'] = $in['status'];
    }
    return $out;
}

/** Another tenant already uses this mobile number (a likely duplicate person). */
function assert_mobile_free(?string $mobile, int $exceptId): void
{
    if ($mobile === null) {
        return;
    }
    $stmt = db()->prepare('SELECT full_name FROM tenants WHERE mobile = ? AND id <> ? LIMIT 1');
    $stmt->execute([$mobile, $exceptId]);
    $other = $stmt->fetchColumn();
    if ($other !== false) {
        json_error('mobile', 'That mobile number already belongs to ' . $other . '.', 409);
    }
}
route('GET', '/tenants', function (): void {
    // Unapproved self-registrations are not tenants yet: they appear under Users Management.
    $sql = tenant_sql() . ' WHERE ' . approved_tenant_condition();
    $args = [];

    $section = $_GET['section'] ?? '';
    if (isset(STALL_SECTIONS[$section])) {
        $sql .= ' AND s.section = ?';
        $args[] = $section;
    }
    if (($_GET['unassigned'] ?? '') === '1') {
        $sql .= " AND s.id IS NULL AND t.status = 'Active'";
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $sql .= ' AND (t.full_name LIKE ? OR t.mobile LIKE ? OR t.email LIKE ? OR s.stall_no LIKE ?)';
        array_push($args, $like, $like, $like, $like);
    }
    $sql .= ' ORDER BY t.full_name, t.id';

    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $tenants = array_map('tenant_json', $stmt->fetchAll());
    json_ok($tenants, ['meta' => ['total' => count($tenants)]]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/tenants/{id} */
route('GET', '/tenants/{id}', function (array $params): void {
    json_ok(tenant_json(find_tenant((int) $params['id'])));
}, ['roles' => ['admin', 'staff']]);

/* POST /api/tenants { fullName, mobile?, email?, address?, birthdate?, businessName?, businessType?, status? }  (admin) */
route('POST', '/tenants', function (array $params, array $admin): void {
    $data = tenant_profile_input(json_body(), false) + ['status' => 'Active'];
    assert_mobile_free($data['mobile'], 0);

    $cols = array_keys($data);
    $stmt = db()->prepare('INSERT INTO tenants (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
    $stmt->execute(array_values($data));
    $id = (int) db()->lastInsertId();

    audit('tenant.create', (int) $admin['id'], 'tenant', $id, ['name' => $data['full_name']]);
    json_ok(tenant_json(find_tenant($id)), [], 201);
}, ['roles' => ['admin']]);

/* PATCH /api/tenants/{id}: edit any profile field. A tenant who still holds a stall or live contract cannot be made Inactive. */
route('PATCH', '/tenants/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    find_tenant($id);
    $data = tenant_profile_input(json_body(), true);
    if (!$data) {
        json_error('body', 'Nothing to change.', 422);
    }
    if (array_key_exists('mobile', $data)) {
        assert_mobile_free($data['mobile'], $id);
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (($data['status'] ?? null) === 'Inactive') {
            $reasons = tenant_lease_reasons($id);
            if ($reasons) {
                $pdo->rollBack();
                json_error('status', 'This tenant still holds ' . implode(' and ', $reasons) . '. Release the stall and end the contract before making them Inactive.', 409);
            }
        }
        $sets = implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($data)));
        $pdo->prepare("UPDATE tenants SET $sets WHERE id = ?")->execute([...array_values($data), $id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('tenant.update', (int) $admin['id'], 'tenant', $id, ['fields' => array_keys($data)]);
    json_ok(tenant_json(find_tenant($id)));
}, ['roles' => ['admin']]);
