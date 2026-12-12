<?php
declare(strict_types=1);

/*
 * B2 user-management tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\users_test.php
 * Creates throwaway accounts (usernames start with zz_test_) and removes them at the end.
 */

$base = getenv('VALCITY_URL') ?: 'http://localhost/valcity/api';
$cfg  = require __DIR__ . '/../backend/config/config.example.php';
$local = __DIR__ . '/../backend/config/config.local.php';
if (is_file($local)) {
    $cfg['db'] = array_replace($cfg['db'], (require $local)['db'] ?? []);
}
$pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['db']['host'], $cfg['db']['port'], $cfg['db']['name']),
    $cfg['db']['user'], $cfg['db']['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$passed = 0;
$failed = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $name . ($ok ? '' : "   $extra") . "\n";
}

class Client
{
    public string $jar;
    public ?string $csrf = null;
    public function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'vc'); }
    public function __destruct() { @unlink($this->jar); }

    public function call(string $method, string $path, ?array $body = null, bool $sendCsrf = true): array
    {
        global $base;
        $ch = curl_init($base . $path);
        $headers = ['Content-Type: application/json'];
        if ($sendCsrf && $this->csrf) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $this->jar, CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = json_decode((string) $raw, true) ?? [];
        $json['_status'] = $status;
        return $json;
    }

    public function login(string $user, string $pass, string $portal): array
    {
        $r = $this->call('POST', '/auth/login', ['username' => $user, 'password' => $pass, 'portal' => $portal]);
        if (!empty($r['data']['csrfToken'])) {
            $this->csrf = $r['data']['csrfToken'];
        }
        return $r;
    }
}

function make_user(PDO $pdo, string $username, string $role, string $status, string $password, bool $tenant = false): int
{
    $pdo->prepare('INSERT INTO users (full_name, username, email, password_hash, role, status) VALUES (?,?,?,?,?,?)')
        ->execute(["Zz $username", $username, "$username@example.test", password_hash($password, PASSWORD_DEFAULT), $role, $status]);
    $id = (int) $pdo->lastInsertId();
    if ($tenant) {
        $pdo->prepare("INSERT INTO tenants (user_id, full_name, status) VALUES (?, ?, 'Active')")->execute([$id, "Zz $username"]);
    }
    return $id;
}

function cleanup(PDO $pdo, ?string $since = null): void
{
    $ids = "(SELECT id FROM users WHERE username LIKE 'zz\\_test\\_%')";
    $tenants = "(SELECT id FROM tenants WHERE full_name LIKE 'Zz %' OR user_id IN $ids)";
    $pdo->exec("DELETE FROM billing WHERE tenant_id IN $tenants OR recorded_by IN $ids");
    $pdo->exec("UPDATE stalls SET tenant_id = NULL WHERE tenant_id IN $tenants");
    $pdo->exec("DELETE FROM contracts WHERE tenant_id IN $tenants");
    $pdo->exec("DELETE FROM tenants WHERE full_name LIKE 'Zz %' OR user_id IN $ids");
    $pdo->exec("DELETE FROM audit_log WHERE user_id IN $ids");
    $pdo->exec("DELETE FROM audit_log WHERE entity = 'user' AND details LIKE '%zz\\_test\\_%'");
    $pdo->exec("DELETE FROM users WHERE username LIKE 'zz\\_test\\_%'");
    $pdo->exec("DELETE FROM login_attempts WHERE username LIKE 'zz\\_test\\_%'");
    if ($since !== null) {
        $pdo->prepare("DELETE FROM audit_log WHERE user_id IS NULL AND action LIKE 'login.%' AND created_at >= ?")->execute([$since]);
    }
}

cleanup($pdo);
$started = (string) $pdo->query('SELECT NOW()')->fetchColumn();
$pw = 'Test-pass-123';
make_user($pdo, 'zz_test_admin', 'admin', 'Active', $pw);
make_user($pdo, 'zz_test_staff', 'staff', 'Active', $pw);
make_user($pdo, 'zz_test_renter', 'renter', 'Active', $pw, true);

$adminId = (int) $pdo->query("SELECT id FROM users WHERE username='zz_test_admin'")->fetchColumn();

try {
    $admin = new Client();
    check('test admin signs in', $admin->login('zz_test_admin', $pw, 'admin')['_status'] === 200);

    echo "Who may call /users\n";
    $out = new Client();
    foreach ([['GET', '/users'], ['POST', '/users'], ['PATCH', '/users/1'], ['DELETE', '/users/1']] as [$m, $p]) {
        check("signed out: $m $p is 401", $out->call($m, $p, $m === 'GET' ? null : [])['_status'] === 401);
    }
    foreach (['zz_test_staff' => 'staff', 'zz_test_renter' => 'renter'] as $u => $portal) {
        $c = new Client();
        $c->login($u, $pw, $portal);
        foreach ([['GET', '/users'], ['POST', '/users'], ['PATCH', '/users/1'], ['DELETE', '/users/1']] as [$m, $p]) {
            check("$portal: $m $p is 403", $c->call($m, $p, $m === 'GET' ? null : [])['_status'] === 403);
        }
    }
    check('admin POST without a CSRF token is refused', $admin->call('POST', '/users', ['fullName' => 'x'], false)['_status'] === 403);
    check('admin DELETE without a CSRF token is refused', $admin->call('DELETE', '/users/999999', null, false)['_status'] === 403);

    echo "Listing\n";
    $r = $admin->call('GET', '/users');
    $usernames = array_column($r['data'] ?? [], 'username');
    check('list works and counts rows', $r['_status'] === 200 && ($r['meta']['total'] ?? -1) === count($usernames));
    check('list includes admin accounts, with their role', in_array('zz_test_admin', $usernames, true) && count(array_filter($r['data'], fn($u) => $u['username'] === 'zz_test_admin' && $u['role'] === 'admin')) === 1);
    check('list includes staff and renters', in_array('zz_test_staff', $usernames, true) && in_array('zz_test_renter', $usernames, true));
    check('list never exposes password fields', !str_contains(json_encode($r), 'password'));
    $r = $admin->call('GET', '/users?role=renter&q=zz_test_ren');
    check('role + search filters work', array_column($r['data'], 'username') === ['zz_test_renter']);
    check('renter in the list carries a tenant id', !empty($r['data'][0]['tenantId']));
    $r = $admin->call('GET', '/users?status=Pending');
    check('status filter works', !in_array('zz_test_staff', array_column($r['data'], 'username'), true));
    $r = $admin->call('GET', '/users?q=' . rawurlencode('%'));
    check('a % in search is searched literally', count($r['data']) === 0);

    echo "Create\n";
    $new = ['fullName' => 'Zz Created Staff', 'username' => 'zz_test_cstaff', 'email' => 'zz_test_cstaff@example.test',
            'mobile' => '09171112222', 'password' => 'Created-pass-1', 'role' => 'staff'];
    $r = $admin->call('POST', '/users', $new);
    $cstaff = $r['data']['id'] ?? 0;
    check('create staff is 201, Active by default', $r['_status'] === 201 && $r['data']['status'] === 'Active' && $r['data']['tenantId'] === null);
    $s = new Client();
    check('the new staff can sign in at once', $s->login('zz_test_cstaff', 'Created-pass-1', 'staff')['_status'] === 200);
    check('admin-set password does not force a change', ($s->call('GET', '/auth/me')['data']['user']['mustChangePassword'] ?? true) === false);

    $r = $admin->call('POST', '/users', ['fullName' => 'Zz Created Renter', 'username' => 'zz_test_crenter', 'email' => 'zz_test_crenter@example.test',
        'mobile' => '09173334444', 'password' => 'Created-pass-2', 'role' => 'renter', 'status' => 'Pending']);
    $crenter = $r['data']['id'] ?? 0;
    check('create renter as Pending works and links a tenant', $r['_status'] === 201 && $r['data']['status'] === 'Pending' && !empty($r['data']['tenantId']));
    $tenantId = (int) ($r['data']['tenantId'] ?? 0);
    check('tenant record holds the renter\'s name', $pdo->query("SELECT full_name FROM tenants WHERE id = $tenantId")->fetchColumn() === 'Zz Created Renter');
    check('a Pending renter cannot sign in', (new Client())->login('zz_test_crenter', 'Created-pass-2', 'renter')['code'] === 'pending');

    $dup = $admin->call('POST', '/users', $new);
    check('duplicate username is 409', $dup['_status'] === 409 && $dup['code'] === 'username');
    $dup = $admin->call('POST', '/users', ['username' => 'zz_test_other', 'email' => 'ZZ_TEST_CSTAFF@example.test'] + $new);
    check('duplicate email is 409', $dup['_status'] === 409 && $dup['code'] === 'email');
    check('an unknown role is refused', $admin->call('POST', '/users', ['username' => 'zz_test_x1', 'role' => 'superuser'] + $new)['_status'] === 422);
    $na = $admin->call('POST', '/users', ['username' => 'zz_test_admin2', 'email' => 'zz_test_admin2@example.test', 'role' => 'admin'] + $new);
    check('an admin can create another admin (no tenant record)', $na['_status'] === 201 && $na['data']['role'] === 'admin' && $na['data']['tenantId'] === null, json_encode($na));
    $na2 = $na['data']['id'] ?? 0;
    $r = $admin->call('PATCH', "/users/$na2", ['role' => 'staff']);
    check('admin can be changed to staff', $r['_status'] === 200 && $r['data']['role'] === 'staff');
    $r = $admin->call('PATCH', "/users/$na2", ['role' => 'admin']);
    check('and back to admin', $r['_status'] === 200 && $r['data']['role'] === 'admin');
    check('admin cannot become a renter', $admin->call('PATCH', "/users/$na2", ['role' => 'renter'])['_status'] === 409);
    $rr = $admin->call('GET', '/users?role=renter')['data'][0]['id'] ?? 0;
    check('a renter cannot become an admin', $rr > 0 && $admin->call('PATCH', "/users/$rr", ['role' => 'admin'])['_status'] === 409);
    $r = $admin->call('POST', "/users/$na2/reset-password", []);
    check('reset password returns a temporary password once', $r['_status'] === 200 && strlen((string) $r['data']['temporaryPassword']) >= 8 && $r['data']['mustChange'] === true, json_encode($r));
    $tmp = $r['data']['temporaryPassword'] ?? '';
    $lg = (new Client())->login('zz_test_admin2', $tmp, 'admin');
    check('the temporary password works and forces a change', ($lg['data']['user']['mustChangePassword'] ?? false) === true, json_encode($lg));
    $r = $admin->call('POST', "/users/$na2/reset-password", ['password' => 'Chosen-pass-9']);
    check('an admin can choose the new password instead', $r['_status'] === 200 && $r['data']['temporaryPassword'] === null);
    check('a too-short chosen password is 422', $admin->call('POST', "/users/$na2/reset-password", ['password' => 'abc'])['_status'] === 422);
    check('reset on yourself is refused', $admin->call('POST', "/users/$adminId/reset-password", [])['_status'] === 409);
    check('reset for a missing user is 404', $admin->call('POST', '/users/99999999/reset-password', [])['_status'] === 404);
    $stf = new Client(); $stf->login('zz_test_staff', $pw, 'staff');
    check('staff cannot reset passwords', $stf->call('POST', "/users/$na2/reset-password", [])['_status'] === 403);
    check('the reset is in the audit log', (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'user.password_reset' AND entity_id = $na2")->fetchColumn() >= 2);
    check('the temporary password is not in the audit log', (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE entity_id = $na2 AND details LIKE " . $pdo->quote('%' . $tmp . '%'))->fetchColumn() === 0);
    check('short password is refused', $admin->call('POST', '/users', ['username' => 'zz_test_x2', 'password' => 'short'] + $new)['code'] === 'password');
    check('bad status is refused', $admin->call('POST', '/users', ['username' => 'zz_test_x3', 'status' => 'Banned'] + $new)['code'] === 'status');
    check('bad mobile is refused', $admin->call('POST', '/users', ['username' => 'zz_test_x4', 'mobile' => '123'] + $new)['code'] === 'mobile');

    echo "Edit, approve, deactivate\n";
    $r = $admin->call('PATCH', "/users/$crenter", ['status' => 'Active']);
    check('approve (Pending to Active)', $r['_status'] === 200 && $r['data']['status'] === 'Active');
    $rc = new Client();
    check('the approved renter can sign in', $rc->login('zz_test_crenter', 'Created-pass-2', 'renter')['_status'] === 200);

    $r = $admin->call('PATCH', "/users/$crenter", ['fullName' => 'Zz Renamed Renter', 'mobile' => '09175556666']);
    check('edit name and mobile', $r['_status'] === 200 && $r['data']['fullName'] === 'Zz Renamed Renter');
    $t = $pdo->query("SELECT full_name, mobile FROM tenants WHERE id = $tenantId")->fetch();
    check('the tenant record follows the account', $t['full_name'] === 'Zz Renamed Renter' && $t['mobile'] === '09175556666');
    check('a partial edit leaves other fields alone', $r['data']['username'] === 'zz_test_crenter' && $r['data']['email'] === 'zz_test_crenter@example.test');

    $r = $admin->call('PATCH', "/users/$crenter", ['username' => 'zz_test_cstaff']);
    check('renaming to a taken username is 409', $r['_status'] === 409 && $r['code'] === 'username');
    $r = $admin->call('PATCH', "/users/$crenter", ['email' => '']);
    check('email can be cleared', $r['_status'] === 200 && $r['data']['email'] === null);

    $r = $admin->call('PATCH', "/users/$crenter", ['status' => 'Inactive']);
    check('deactivate works', $r['data']['status'] === 'Inactive');
    check('an open session is cut off at once', $rc->call('GET', '/auth/me')['_status'] === 401);
    check('the tenant record becomes Inactive too', $pdo->query("SELECT status FROM tenants WHERE id = $tenantId")->fetchColumn() === 'Inactive');
    check('an inactive account cannot sign in', (new Client())->login('zz_test_crenter', 'Created-pass-2', 'renter')['code'] === 'inactive');
    $admin->call('PATCH', "/users/$crenter", ['status' => 'Active']);
    check('reactivating restores the tenant', $pdo->query("SELECT status FROM tenants WHERE id = $tenantId")->fetchColumn() === 'Active');

    $r = $admin->call('PATCH', "/users/$cstaff", ['password' => 'Reset-pass-9']);
    check('password reset works', $r['_status'] === 200);
    check('old password stops working', (new Client())->login('zz_test_cstaff', 'Created-pass-1', 'staff')['_status'] === 401);
    $rst = new Client();
    $rLogin = $rst->login('zz_test_cstaff', 'Reset-pass-9', 'staff');
    check('reset password signs in', $rLogin['_status'] === 200);
    check('admin password reset forces mustChangePassword', ($rLogin['data']['user']['mustChangePassword'] ?? false) === true, json_encode($rLogin));
    $rBlocked = $rst->call('GET', '/stalls');
    check('protected API is blocked with 403 password_change until password is changed', $rBlocked['_status'] === 403 && ($rBlocked['code'] ?? '') === 'password_change', json_encode($rBlocked));
    check('a too-short reset is refused', $admin->call('PATCH', "/users/$cstaff", ['password' => 'abc'])['code'] === 'password');
    check('a blank password leaves it unchanged', $admin->call('PATCH', "/users/$cstaff", ['password' => '', 'fullName' => 'Zz Created Staff 2'])['_status'] === 200
        && (new Client())->login('zz_test_cstaff', 'Reset-pass-9', 'staff')['_status'] === 200);
    $rChanged = $rst->call('POST', '/auth/password', ['currentPassword' => 'Reset-pass-9', 'newPassword' => 'Final-pass-10']);
    check('reset user can change password via /auth/password', $rChanged['_status'] === 200, json_encode($rChanged));
    if (!empty($rChanged['data']['csrfToken'])) {
        $rst->csrf = $rChanged['data']['csrfToken'];
    }
    check('mustChangePassword clears after password change', ($rst->call('GET', '/auth/me')['data']['user']['mustChangePassword'] ?? true) === false);
    check('protected API works after changing password', $rst->call('GET', '/stalls')['_status'] === 200);

    check('an admin cannot deactivate themselves', $admin->call('PATCH', "/users/$adminId", ['status' => 'Inactive'])['_status'] === 409);
    check('an admin cannot demote themselves', $admin->call('PATCH', "/users/$adminId", ['role' => 'staff'])['_status'] === 409);
    check('an admin cannot delete themselves', $admin->call('DELETE', "/users/$adminId")['_status'] === 409);
    check('a missing user is 404', $admin->call('PATCH', '/users/99999999', ['status' => 'Active'])['_status'] === 404);
    check('admin is still Active after those attempts', $pdo->query("SELECT status FROM users WHERE id = $adminId")->fetchColumn() === 'Active');

    echo "Changing role\n";
    $r = $admin->call('PATCH', "/users/$cstaff", ['role' => 'renter']);
    check('staff to renter creates a tenant', $r['_status'] === 200 && !empty($r['data']['tenantId']));
    $r = $admin->call('PATCH', "/users/$cstaff", ['role' => 'staff']);
    check('renter to staff (no history) removes the tenant', $r['_status'] === 200 && $r['data']['tenantId'] === null);
    $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount) VALUES (?, 'T-1', '2026-11', '2026-11-01', 1500)")->execute([$tenantId]);
    $r = $admin->call('PATCH', "/users/$crenter", ['role' => 'staff']);
    check('renter with billing history cannot become staff', $r['_status'] === 409 && $r['code'] === 'role');
    check('and keeps the tenant record', (int) $pdo->query("SELECT COUNT(*) FROM tenants WHERE id = $tenantId")->fetchColumn() === 1);

    echo "Delete\n";
    $r = $admin->call('DELETE', "/users/$crenter");
    check('renter with billing history cannot be deleted', $r['_status'] === 409 && $r['code'] === 'has_history');
    check('the account is still there', (int) $pdo->query("SELECT COUNT(*) FROM users WHERE id = $crenter")->fetchColumn() === 1);

    $r = $admin->call('POST', '/users', ['fullName' => 'Zz Clean Renter', 'username' => 'zz_test_clean', 'email' => 'zz_test_clean@example.test',
        'password' => 'Clean-pass-1', 'role' => 'renter']);
    $cleanId = $r['data']['id'];
    $cleanTenant = $r['data']['tenantId'];
    $r = $admin->call('DELETE', "/users/$cleanId");
    check('renter with no history can be deleted', $r['_status'] === 200);
    check('the account and its tenant are gone', (int) $pdo->query("SELECT COUNT(*) FROM users WHERE id = $cleanId")->fetchColumn() === 0
        && (int) $pdo->query("SELECT COUNT(*) FROM tenants WHERE id = $cleanTenant")->fetchColumn() === 0);
    check('deleting again is 404', $admin->call('DELETE', "/users/$cleanId")['_status'] === 404);

    $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount, status, paid_date, recorded_by) VALUES (?, 'T-1', '2026-10', '2026-10-01', 1500, 'Paid', '2026-10-02', ?)")
        ->execute([$tenantId, $cstaff]);
    $r = $admin->call('DELETE', "/users/$cstaff");
    check('staff who recorded a payment cannot be deleted', $r['_status'] === 409 && $r['code'] === 'has_history');

    echo "Audit log\n";
    $rows = fn(string $a) => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $pdo->quote($a) . " AND created_at >= " . $pdo->quote($started))->fetchColumn();
    foreach (['user.create', 'user.approve', 'user.deactivate', 'user.activate', 'user.update', 'user.password_reset', 'user.role', 'user.delete'] as $action) {
        check("$action is logged", $rows($action) >= 1);
    }
} finally {
    cleanup($pdo, $started);
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
