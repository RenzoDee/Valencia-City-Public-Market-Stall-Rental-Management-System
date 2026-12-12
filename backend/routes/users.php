<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/users.php';

/* GET /api/users?role=&status=&q=  (admin only; admin, staff and renter accounts) */
route('GET', '/users', function (): void {
    $sql = MANAGED_USER_SQL;
    $args = [];

    $role = $_GET['role'] ?? '';
    if (in_array($role, ['admin', 'staff', 'renter'], true)) {
        $sql .= ' AND u.role = ?';
        $args[] = $role;
    }
    $status = $_GET['status'] ?? '';
    if (in_array($status, USER_STATUSES, true)) {
        $sql .= ' AND u.status = ?';
        $args[] = $status;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $sql .= ' AND (u.full_name LIKE ? OR u.username LIKE ? OR u.email LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    $sql .= ' ORDER BY u.created_at DESC, u.id DESC';

    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $users = array_map('managed_user_json', $stmt->fetchAll());
    json_ok($users, ['meta' => ['total' => count($users)]]);
}, ['roles' => ['admin']]);

/* POST /api/users: add an admin, staff or renter account. Status defaults to Active. */
route('POST', '/users', function (array $params, array $admin): void {
    $in = json_body();
    $status = $in['status'] ?? 'Active';
    if (!is_string($status) || !in_array($status, USER_STATUSES, true)) {
        json_error('status', 'Status must be Pending, Active or Inactive.', 422);
    }

    $created = create_account($in, $status, ['admin', 'staff', 'renter']);
    audit('user.create', $admin['id'], 'user', $created['id'], ['role' => $created['role'], 'status' => $status]);

    json_ok(managed_user_json(find_managed_user($created['id'])), [], 201);
}, ['roles' => ['admin']]);

/* PATCH /api/users/{id}: edit, approve (status Active), deactivate, reset password, change role. */
route('PATCH', '/users/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $row = find_managed_user($id);
    $in = json_body();
    $has = fn(string $key): bool => array_key_exists($key, $in);

    $sets = [];
    $args = [];
    $changed = [];

    $fullName = $has('fullName') ? input_string($in, 'fullName', 2, 120, 'Full name') : $row['full_name'];
    $username = $has('username') ? input_username($in) : $row['username'];
    $email    = $has('email')    ? input_email($in)    : $row['email'];
    $mobile   = $has('mobile')   ? input_mobile($in)   : $row['mobile'];
    $status   = $row['status'];
    $role     = $row['role'];

    if ($has('status')) {
        $status = $in['status'];
        if (!is_string($status) || !in_array($status, USER_STATUSES, true)) {
            json_error('status', 'Status must be Pending, Active or Inactive.', 422);
        }
    }
    if ($has('role')) {
        $role = $in['role'];
        if (!is_string($role) || !in_array($role, ['admin', 'staff', 'renter'], true)) {
            json_error('role', 'Choose Admin, Staff or Renter.', 422);
        }
        // Renters have a tenant record; an admin account never does, so those two cannot be swapped.
        if ($role !== $row['role'] && ($role === 'admin' || $row['role'] === 'admin') && ($role === 'renter' || $row['role'] === 'renter')) {
            json_error('role', 'A renter cannot be made an Admin, or an Admin a renter. Create a new account instead.', 409);
        }
    }
    // An admin cannot lock themselves out by changing their own role or status.
    if ($id === (int) $admin['id'] && (($has('role') && $role !== $row['role']) || ($has('status') && $status !== $row['status']))) {
        json_error('self', 'You cannot change your own role or status. Ask another admin.', 409);
    }
    $newHash = null;
    if ($has('password') && $in['password'] !== '' && $in['password'] !== null) {
        $newHash = password_hash(input_new_password($in), PASSWORD_DEFAULT);
    }

    assert_unique_login($username, $email, $id);

    $fields = ['full_name' => $fullName, 'username' => $username, 'email' => $email,
               'mobile' => $mobile, 'status' => $status, 'role' => $role];
    foreach ($fields as $column => $value) {
        if ($value !== $row[$column]) {
            $sets[] = "$column = ?";
            $args[] = $value;
            $changed[] = $column;
        }
    }
    if ($newHash !== null) {
        $sets[] = 'password_hash = ?';
        $args[] = $newHash;
        $sets[] = 'must_change_password = 1';
        $changed[] = 'password';
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();

        // An Active renter who still holds a stall or a live contract cannot be taken out of
        // Active: monthly billing skips Inactive tenants, so they would stop being billed.
        if ($role === 'renter' && $status !== 'Active' && $row['status'] === 'Active' && $row['tenant_id'] !== null) {
            $holding = tenant_lease_reasons((int) $row['tenant_id']);
            if ($holding) {
                $pdo->rollBack();
                json_error('active_lease',
                    $row['full_name'] . ' still has ' . implode(' and ', $holding) . ', so the account cannot be set to ' . $status . '. Release the stall and end the contract first.', 409);
            }
        }

        if ($role !== $row['role']) {
            if (in_array($role, ['admin', 'staff'], true) && in_array($row['role'], ['admin', 'staff'], true)) {
                // Admin <-> Staff: neither has a tenant record, nothing else to move.
            } elseif ($role === 'staff') {
                // Renter becomes staff: only when the tenant record has no history to lose.
                $reasons = history_reasons($row);
                if ($reasons) {
                    $pdo->rollBack();
                    json_error('role', $row['full_name'] . ' has ' . implode(', ', $reasons) . ', so the role cannot change.', 409);
                }
                if ($row['tenant_id'] !== null) {
                    $pdo->prepare('DELETE FROM tenants WHERE id = ?')->execute([$row['tenant_id']]);
                }
            } else {
                insert_tenant_for($id, $fullName, $mobile, $email, $status);
            }
        }

        if ($sets) {
            $args[] = $id;
            $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);
        }

        // Keep the renter's tenant record in step with the account.
        if ($role === 'renter') {
            // Only an approved (Active) account gets an Active tenant; Pending stays Inactive until approved.
            $tenantStatus = $status === 'Active' ? 'Active' : 'Inactive';
            $pdo->prepare('UPDATE tenants SET full_name = ?, mobile = ?, email = ?, status = ? WHERE user_id = ?')
                ->execute([$fullName, $mobile, $email, $tenantStatus, $id]);
        }
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        rethrow_duplicate($error);
    }

    if ($changed) {
        if (in_array('status', $changed, true)) {
            $action = $status === 'Inactive' ? 'user.deactivate' : ($row['status'] === 'Pending' ? 'user.approve' : 'user.activate');
            audit($action, $admin['id'], 'user', $id, ['from' => $row['status'], 'to' => $status]);
        }
        if (in_array('password', $changed, true)) {
            audit('user.password_reset', $admin['id'], 'user', $id);
        }
        if (in_array('role', $changed, true)) {
            audit('user.role', $admin['id'], 'user', $id, ['from' => $row['role'], 'to' => $role]);
        }
        $rest = array_values(array_diff($changed, ['password', 'status', 'role']));
        if ($rest) {
            audit('user.update', $admin['id'], 'user', $id, ['fields' => $rest]);
        }
    }

    json_ok(managed_user_json(find_managed_user($id)));
}, ['roles' => ['admin']]);

/*
 * POST /api/users/{id}/reset-password { password? }: set a new password and force a change at the
 * next sign-in. With no password given the server makes a temporary one and returns it once.
 */
route('POST', '/users/{id}/reset-password', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $row = find_managed_user($id);
    if ($id === (int) $admin['id']) {
        json_error('self', 'Use Change Password for your own account.', 409);
    }
    $in = json_body();
    $given = isset($in['password']) && $in['password'] !== '';
    if ($given) {
        $password = input_new_password($in);
    } else {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $password = '';
        for ($i = 0; $i < 10; $i++) {
            $password .= $chars[random_int(0, strlen($chars) - 1)];
        }
    }
    db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
    audit('user.password_reset', $admin['id'], 'user', $id, ['generated' => !$given]);
    json_ok(['id' => $id, 'fullName' => $row['full_name'], 'temporaryPassword' => $given ? null : $password, 'mustChange' => true]);
}, ['roles' => ['admin']]);

/* DELETE /api/users/{id}: only when nothing depends on the account. */
route('DELETE', '/users/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    if ($id === (int) $admin['id']) {
        json_error('self', 'You cannot delete your own account.', 409);
    }
    $pdo = db();
    $row = null;
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([$id]);
        if ($lock->fetchColumn() === false) {
            $pdo->rollBack();
            json_error('not_found', 'That user no longer exists.', 404);
        }

        $stmt = $pdo->prepare(MANAGED_USER_SQL . ' AND u.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->rollBack();
            json_error('not_found', 'That user no longer exists.', 404);
        }

        if ($row['tenant_id'] !== null) {
            $pdo->prepare('SELECT id FROM tenants WHERE id = ? FOR UPDATE')->execute([$row['tenant_id']]);
        }

        $reasons = history_reasons($row);
        if ($reasons) {
            $pdo->rollBack();
            json_error('has_history',
                $row['full_name'] . ' has ' . implode(', ', $reasons) . ', so the account cannot be deleted. Set it to Inactive instead.', 409);
        }

        if ($row['tenant_id'] !== null) {
            $pdo->prepare('DELETE FROM tenants WHERE id = ?')->execute([$row['tenant_id']]);
        }
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($error->getCode() === '23000') {
            $name = is_array($row) ? $row['full_name'] : 'This account';
            json_error('has_history',
                $name . ' has linked records, so the account cannot be deleted. Set it to Inactive instead.', 409);
        }
        throw $error;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('user.delete', $admin['id'], 'user', $id, ['username' => $row['username'], 'fullName' => $row['full_name'], 'role' => $row['role']]);
    json_ok(['id' => $id]);
}, ['roles' => ['admin']]);
