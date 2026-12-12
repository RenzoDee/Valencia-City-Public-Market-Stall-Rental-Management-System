<?php
declare(strict_types=1);

/* Staff and renter accounts. Admin rows are never listed, created, edited or deleted here. */

const USER_STATUSES = ['Pending', 'Active', 'Inactive'];

/**
 * Validates the fields and inserts a user (plus a tenant record for a renter).
 * Used by self-registration (status Pending) and by the admin's Add User form.
 */
function create_account(array $in, string $status, array $allowedRoles): array
{
    $fullName = input_string($in, 'fullName', 2, 120, 'Full name');
    $username = input_username($in);
    $email    = input_email($in);
    $mobile   = input_mobile($in);
    $password = input_new_password($in);
    $role     = $in['role'] ?? 'renter';

    if (!is_string($role) || !in_array($role, $allowedRoles, true)) {
        json_error('role', 'Choose Admin, Staff or Renter.', 422);
    }

    assert_unique_login($username, $email, null);

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO users (full_name, username, email, mobile, password_hash, role, status)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$fullName, $username, $email, $mobile, password_hash($password, PASSWORD_DEFAULT), $role, $status]);
        $userId = (int) $pdo->lastInsertId();

        $tenantId = $role === 'renter' ? insert_tenant_for($userId, $fullName, $mobile, $email, $status) : null;
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        rethrow_duplicate($error);
    }

    return ['id' => $userId, 'role' => $role, 'status' => $status, 'tenantId' => $tenantId];
}

function insert_tenant_for(int $userId, string $fullName, ?string $mobile, ?string $email, string $userStatus): int
{
    $stmt = db()->prepare('INSERT INTO tenants (user_id, full_name, mobile, email, status) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$userId, $fullName, $mobile, $email, $userStatus === 'Active' ? 'Active' : 'Inactive']);
    return (int) db()->lastInsertId();
}

/** Stops a duplicate username or email with a message naming the field. $exceptId skips the user being edited. */
function assert_unique_login(string $username, ?string $email, ?int $exceptId): void
{
    $stmt = db()->prepare('SELECT 1 FROM users WHERE username = ? AND id <> ?');
    $stmt->execute([$username, $exceptId ?? 0]);
    if ($stmt->fetchColumn()) {
        json_error('username', 'That username is already taken.', 409);
    }
    if ($email !== null) {
        $stmt = db()->prepare('SELECT 1 FROM users WHERE email = ? AND id <> ?');
        $stmt->execute([$email, $exceptId ?? 0]);
        if ($stmt->fetchColumn()) {
            json_error('email', 'That email is already registered.', 409);
        }
    }
}

/** A duplicate that slipped past the check (two requests at once) becomes the same 409. */
function rethrow_duplicate(PDOException $error): never
{
    if ($error->getCode() === '23000') {
        $isEmail = str_contains($error->getMessage(), 'uq_users_email');
        json_error($isEmail ? 'email' : 'username',
            $isEmail ? 'That email is already registered.' : 'That username is already taken.', 409);
    }
    throw $error;
}

/** One account as the admin page sees it, with the tenant id and stall numbers for renters. */
function managed_user_json(array $row): array
{
    return [
        'id'          => (int) $row['id'],
        'fullName'    => $row['full_name'],
        'username'    => $row['username'],
        'email'       => $row['email'],
        'mobile'      => $row['mobile'],
        'role'        => $row['role'],
        'status'      => $row['status'],
        'tenantId'    => $row['tenant_id'] === null ? null : (int) $row['tenant_id'],
        'stall'       => $row['stall'] ?? null,
        'createdAt'   => str_replace(' ', 'T', (string) $row['created_at']),
        'lastLoginAt' => $row['last_login_at'] === null ? null : str_replace(' ', 'T', (string) $row['last_login_at']),
    ];
}

const MANAGED_USER_SQL =
    "SELECT u.*, t.id AS tenant_id,
            (SELECT GROUP_CONCAT(s.stall_no ORDER BY s.stall_no SEPARATOR ', ') FROM stalls s WHERE s.tenant_id = t.id) AS stall
     FROM users u LEFT JOIN tenants t ON t.user_id = u.id
     WHERE u.role IN ('admin', 'staff', 'renter')";

function find_managed_user(int $id): array
{
    $stmt = db()->prepare(MANAGED_USER_SQL . ' AND u.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('not_found', 'That user no longer exists.', 404);
    }
    return $row;
}

/** What stops a tenant (or the staff who handled money) from being deleted. */
/**
 * What a renter still holds that needs them to be an Active tenant: a stall, or a contract that
 * is not terminated and has not ended. Call inside a transaction (it locks the tenant row so a
 * stall cannot be assigned while this is checked). Monthly billing skips Inactive tenants, so
 * deactivating someone who still holds a stall would silently stop billing them.
 *
 * @return string[] e.g. ['stall A-01', 'contract C-0003']
 */
function tenant_lease_reasons(int $tenantId): array
{
    $pdo = db();
    $pdo->prepare('SELECT id FROM tenants WHERE id = ? FOR UPDATE')->execute([$tenantId]);

    $reasons = [];
    $stmt = $pdo->prepare('SELECT stall_no FROM stalls WHERE tenant_id = ?');
    $stmt->execute([$tenantId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $stallNo) {
        $reasons[] = 'stall ' . $stallNo;
    }
    $stmt = $pdo->prepare("SELECT code FROM contracts WHERE tenant_id = ? AND status <> 'Terminated' AND end_date >= CURDATE()");
    $stmt->execute([$tenantId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
        $reasons[] = 'contract ' . $code;
    }
    return $reasons;
}

function history_reasons(array $row): array
{
    $pdo = db();
    $count = function (string $sql, int $id) use ($pdo): int {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn();
    };

    $reasons = [];
    if ($row['tenant_id'] !== null) {
        $tenant = (int) $row['tenant_id'];
        if ($count('SELECT COUNT(*) FROM billing WHERE tenant_id = ?', $tenant) > 0)   { $reasons[] = 'billing records'; }
        if ($count('SELECT COUNT(*) FROM contracts WHERE tenant_id = ?', $tenant) > 0) { $reasons[] = 'contracts'; }
        if ($count('SELECT COUNT(*) FROM stalls WHERE tenant_id = ?', $tenant) > 0)    { $reasons[] = 'an assigned stall'; }
    }
    $uid = (int) $row['id'];
    if ($count('SELECT COUNT(*) FROM billing WHERE recorded_by = ?', $uid) > 0)   { $reasons[] = 'recorded payments'; }
    if ($count('SELECT COUNT(*) FROM contracts WHERE created_by = ?', $uid) > 0) { $reasons[] = 'created contracts'; }
    return $reasons;
}
