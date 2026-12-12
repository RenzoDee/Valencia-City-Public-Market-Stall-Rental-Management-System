<?php
declare(strict_types=1);

/*
 * B1 sign-in tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\auth_test.php
 * It creates a few throwaway users (usernames start with zz_test_), calls the
 * live API on localhost, and removes everything it made when it finishes.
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

/** One browser: its own cookie jar and CSRF token. */
class Client
{
    public string $jar;
    public ?string $csrf = null;
    public array $lastHeaders = [];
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
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 20,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $this->lastHeaders = explode("\r\n", substr((string) $raw, 0, $headSize));
        $json = json_decode(substr((string) $raw, $headSize), true) ?? [];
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
        ->execute(["Test $username", $username, "$username@example.test", password_hash($password, PASSWORD_DEFAULT), $role, $status]);
    $id = (int) $pdo->lastInsertId();
    if ($tenant) {
        $pdo->prepare("INSERT INTO tenants (user_id, full_name, status) VALUES (?, ?, 'Active')")->execute([$id, "Test $username"]);
    }
    return $id;
}

function cleanup(PDO $pdo, ?string $since = null): void
{
    $pdo->exec("DELETE FROM tenants WHERE full_name LIKE 'Test zz\\_test\\_%' OR full_name LIKE 'Reg Test%'");
    $pdo->exec("DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\\_test\\_%')");
    $pdo->exec("DELETE FROM users WHERE username LIKE 'zz\\_test\\_%'");
    $pdo->exec("DELETE FROM login_attempts WHERE username LIKE 'zz\\_test\\_%' OR username IN ('nosuchuser','zz_nobody')");
    if ($since !== null) {
        $pdo->prepare("DELETE FROM login_attempts WHERE (username = 'admin' OR ip_address IN ('127.0.0.1', '::1')) AND attempted_at >= ?")->execute([$since]);
        $pdo->prepare("DELETE FROM audit_log WHERE action IN ('login.failed','login.locked') AND user_id IS NULL AND created_at >= ?")->execute([$since]);
    }
}

cleanup($pdo);
$started = (string) $pdo->query('SELECT NOW()')->fetchColumn();
$adminLastLogin = $pdo->query("SELECT last_login_at FROM users WHERE username='admin'")->fetchColumn();
$pw = 'Test-pass-123';
$staffId  = make_user($pdo, 'zz_test_staff',   'staff',  'Active',   $pw);
$renterId = make_user($pdo, 'zz_test_renter',  'renter', 'Active',   $pw, true);
make_user($pdo, 'zz_test_pending',  'renter', 'Pending',  $pw, true);
make_user($pdo, 'zz_test_inactive', 'staff',  'Inactive', $pw);
make_user($pdo, 'zz_test_lock',       'staff',  'Active',   $pw);
make_user($pdo, 'zz_test_lock_alias', 'staff',  'Active',   $pw);
make_user($pdo, 'zz_test_lock_clear', 'staff',  'Active',   $pw);
make_user($pdo, 'zz_test_kick',       'staff',  'Active',   $pw);

try {
    echo "Health and routing\n";
    $c = new Client();
    $r = $c->call('GET', '/health');
    check('health answers ok', ($r['ok'] ?? false) === true && $r['db'] === 'connected');
    check('no cookie is set for anonymous health check', !preg_grep('/^Set-Cookie:/i', $c->lastHeaders));
    check('unknown path is 404 JSON', $c->call('GET', '/nope')['_status'] === 404);

    echo "Signed-out access\n";
    $r = $c->call('GET', '/auth/me');
    check('me without a session is 401', $r['_status'] === 401 && $r['code'] === 'auth');
    $r = $c->call('POST', '/auth/password', ['currentPassword' => 'x', 'newPassword' => 'yyyyyyyy']);
    check('password change without a session is 401', $r['_status'] === 401);

    echo "Sign-in rules\n";
    $r = $c->login('zz_test_staff', 'wrong-password', 'staff');
    $msgWrongPass = $r['message'] ?? '';
    check('wrong password is 401 credentials', $r['_status'] === 401 && $r['code'] === 'credentials');
    $r = $c->login('zz_nobody', 'whatever-pass', 'staff');
    check('unknown user gets the same message as a wrong password', $r['_status'] === 401 && ($r['message'] ?? '') === $msgWrongPass);
    $r = $c->login('', '', 'staff');
    check('empty fields are 400', $r['_status'] === 400);
    $r = $c->login('zz_test_staff', $pw, 'moon');
    check('unknown portal is 400', $r['_status'] === 400);

    $r = $c->login('zz_test_pending', $pw, 'renter');
    check('Pending renter is refused (pending)', $r['_status'] === 403 && $r['code'] === 'pending');
    $r = $c->login('zz_test_inactive', $pw, 'staff');
    check('Inactive staff is refused (inactive)', $r['_status'] === 403 && $r['code'] === 'inactive');
    $r = $c->login('zz_test_renter', $pw, 'admin');
    check('renter on the Admin portal is refused (role)', $r['_status'] === 403 && $r['code'] === 'role');
    $r = $c->login('zz_test_staff', $pw, 'renter');
    check('staff on the Renter portal is refused (role)', $r['_status'] === 403 && $r['code'] === 'role');
    check('refusals do not start a session', $c->call('GET', '/auth/me')['_status'] === 401);

    $r = $c->login('zz_test_renter', $pw, 'renter');
    check('active renter signs in on the Renter portal', $r['_status'] === 200 && ($r['data']['user']['role'] ?? '') === 'renter');
    check('renter response carries the tenant id', !empty($r['data']['user']['tenantId']));
    check('response never contains a password or hash', !str_contains(json_encode($r), 'password_hash') && !str_contains(json_encode($r), $pw));
    $cookie = implode("\n", preg_grep('/^Set-Cookie:/i', $c->lastHeaders));
    check('cookie is HttpOnly', stripos($cookie, 'HttpOnly') !== false, $cookie);
    check('cookie is SameSite=Lax', stripos($cookie, 'SameSite=Lax') !== false, $cookie);
    check('cookie path is the site folder', stripos($cookie, 'path=/valcity/') !== false, $cookie);
    $r = $c->call('GET', '/auth/me');
    check('me returns the signed-in renter and a CSRF token', $r['_status'] === 200 && $r['data']['user']['username'] === 'zz_test_renter' && strlen($r['data']['csrfToken'] ?? '') === 64);

    $r = $c->call('POST', '/auth/logout', [], false);
    check('logout without the CSRF token is refused', $r['_status'] === 403 && $r['code'] === 'csrf');
    check('still signed in after the refused logout', $c->call('GET', '/auth/me')['_status'] === 200);
    $bad = $c->csrf;
    $c->csrf = 'not-the-token';
    check('logout with a wrong CSRF token is refused', $c->call('POST', '/auth/logout', [])['_status'] === 403);
    $c->csrf = $bad;
    $r = $c->call('POST', '/auth/logout', []);
    check('logout with the token works', $r['_status'] === 200);
    check('me is 401 after logout', $c->call('GET', '/auth/me')['_status'] === 401);

    echo "Session fixation and renewal\n";
    $a = new Client();
    $a->call('GET', '/auth/me');
    $a->login('zz_test_staff', $pw, 'staff');
    $idAfter = implode('', preg_grep('/^Set-Cookie:/i', $a->lastHeaders));
    check('a new session id is issued at sign-in', $idAfter !== '');

    echo "Password change\n";
    $s = new Client();
    $s->login('zz_test_staff', $pw, 'staff');
    $s2 = new Client();
    $s2->login('zz_test_staff', $pw, 'staff');
    check('a second session can sign in alongside the first', $s2->call('GET', '/auth/me')['_status'] === 200);
    $r = $s->call('POST', '/auth/password', ['currentPassword' => $pw, 'newPassword' => 'New-pass-456'], false);
    check('password change without CSRF is refused', $r['_status'] === 403);
    $r = $s->call('POST', '/auth/password', ['currentPassword' => 'nope-nope', 'newPassword' => 'New-pass-456']);
    check('wrong current password is refused', $r['_status'] === 422 && $r['code'] === 'currentPassword');
    $r = $s->call('POST', '/auth/password', ['currentPassword' => $pw, 'newPassword' => 'short']);
    check('a password under 8 characters is refused', $r['_status'] === 422 && $r['code'] === 'newPassword');
    $r = $s->call('POST', '/auth/password', ['currentPassword' => $pw, 'newPassword' => str_repeat('a', 73)]);
    check('a password over 72 characters is refused', $r['_status'] === 422);
    $r = $s->call('POST', '/auth/password', ['currentPassword' => $pw, 'newPassword' => $pw]);
    check('reusing the same password is refused', $r['_status'] === 422);
    $oldCsrf = $s->csrf;
    $r = $s->call('POST', '/auth/password', ['currentPassword' => $pw, 'newPassword' => 'New-pass-456']);
    check('a valid change works', $r['_status'] === 200);
    check('the changing session stays signed in after password change', $s->call('GET', '/auth/me')['_status'] === 200);
    check('other active session is revoked after password change (401)', $s2->call('GET', '/auth/me')['_status'] === 401);
    $newCsrf = $r['data']['csrfToken'] ?? '';
    check('password change rotates the CSRF token', strlen($newCsrf) === 64 && $newCsrf !== $oldCsrf, "old=$oldCsrf new=$newCsrf");
    $s->csrf = $oldCsrf;
    $rOldCsrf = $s->call('POST', '/auth/logout', []);
    check('old CSRF token is refused after password change (403)', $rOldCsrf['_status'] === 403 && ($rOldCsrf['code'] ?? '') === 'csrf', json_encode($rOldCsrf));
    $s->csrf = $newCsrf;
    $rNewCsrf = $s->call('POST', '/auth/logout', []);
    check('new CSRF token is accepted after password change', $rNewCsrf['_status'] === 200, json_encode($rNewCsrf));
    check('old password no longer works', $s->login('zz_test_staff', $pw, 'staff')['_status'] === 401);
    check('new password works', $s->login('zz_test_staff', 'New-pass-456', 'staff')['_status'] === 200);
    $hash = $pdo->query("SELECT password_hash FROM users WHERE username='zz_test_staff'")->fetchColumn();
    check('password is stored as a bcrypt hash', str_starts_with((string) $hash, '$2y$') && $hash !== 'New-pass-456');

    echo "Seeded admin\n";
    $ad = new Client();
    $r = $ad->login('admin', 'ChangeMe123!', 'admin');
    $adminStillDefault = ($r['_status'] === 200);
    if ($adminStillDefault) {
        check('admin signs in on the Admin portal', true);
        check('admin must change the default password', ($r['data']['user']['mustChangePassword'] ?? false) === true);
        check('me still works while a change is pending', $ad->call('GET', '/auth/me')['_status'] === 200);
        $ad->call('POST', '/auth/logout', []);
    } else {
        echo "  skip  admin password was already changed from the default\n";
    }
    check('admin is refused on the Staff portal', in_array($ad->login('admin', 'ChangeMe123!', 'staff')['_status'], [403, 401], true));

    echo "Brute-force lock\n";
    $l = new Client();
    $codes = [];
    for ($i = 0; $i < 5; $i++) {
        $codes[] = $l->login('zz_test_lock', 'bad-guess-' . $i, 'staff')['_status'];
    }
    check('first 5 wrong tries are plain 401s', $codes === [401, 401, 401, 401, 401], implode(',', $codes));
    $r = $l->login('zz_test_lock', 'bad-guess-6', 'staff');
    check('the 6th try is locked out (429)', $r['_status'] === 429 && $r['code'] === 'locked');
    check('the lock reply says how long to wait', ($r['retryAfter'] ?? 0) > 0 && ($r['retryAfter'] ?? 0) <= 900);
    $r = $l->login('zz_test_lock', $pw, 'staff');
    check('the right password is also refused while locked', $r['_status'] === 429);
    $other = new Client();
    check('another account is not affected by the lock', $other->login('zz_test_kick', $pw, 'staff')['_status'] === 200);
    $pdo->exec("UPDATE login_attempts SET attempted_at = DATE_SUB(NOW(), INTERVAL 16 MINUTE) WHERE username = 'zz_test_lock'");
    $r = $l->login('zz_test_lock', $pw, 'staff');
    check('after 15 minutes the lock lifts', $r['_status'] === 200);
    $left = (int) $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE username='zz_test_lock'")->fetchColumn();
    check('a good sign-in clears the failed tries', $left === 0);

    echo "Shared username/email lockout (MED-01)\n";
    $la = new Client();
    $aliasCodes = [];
    for ($i = 0; $i < 3; $i++) {
        $aliasCodes[] = $la->login('zz_test_lock_alias', 'bad-user-' . $i, 'staff')['_status'];
    }
    for ($i = 0; $i < 2; $i++) {
        $aliasCodes[] = $la->login('zz_test_lock_alias@example.test', 'bad-email-' . $i, 'staff')['_status'];
    }
    check('3 username + 2 email wrong tries are plain 401s', $aliasCodes === [401, 401, 401, 401, 401], implode(',', $aliasCodes));
    $canonRows = (int) $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE username='zz_test_lock_alias'")->fetchColumn();
    $emailRows = (int) $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE username='zz_test_lock_alias@example.test'")->fetchColumn();
    check('all 5 failed tries are stored under canonical username', $canonRows === 5 && $emailRows === 0, "canon=$canonRows email=$emailRows");
    $r = $la->login('zz_test_lock_alias@example.test', $pw, 'staff');
    check('6th try via email is locked out (429 locked)', $r['_status'] === 429 && ($r['code'] ?? '') === 'locked', json_encode($r));
    $r = $la->login('zz_test_lock_alias', $pw, 'staff');
    check('6th try via username is also locked out (429 locked)', $r['_status'] === 429 && ($r['code'] ?? '') === 'locked', json_encode($r));

    $lc = new Client();
    $clearFails = [
        $lc->login('zz_test_lock_clear', 'bad-clear-0', 'staff')['_status'],
        $lc->login('zz_test_lock_clear', 'bad-clear-1', 'staff')['_status'],
    ];
    $beforeClear = (int) $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE username='zz_test_lock_clear'")->fetchColumn();
    check('2 username wrong tries are recorded before email sign-in', $clearFails === [401, 401] && $beforeClear === 2, implode(',', $clearFails) . " rows=$beforeClear");
    $r = $lc->login('zz_test_lock_clear@example.test', $pw, 'staff');
    check('valid email sign-in succeeds after 2 username failures', $r['_status'] === 200 && ($r['data']['user']['username'] ?? '') === 'zz_test_lock_clear', json_encode($r));
    $afterClear = (int) $pdo->query("SELECT COUNT(*) FROM login_attempts WHERE username='zz_test_lock_clear'")->fetchColumn();
    check('valid email sign-in clears canonical username failures', $afterClear === 0, "left=$afterClear");
    $lc->call('POST', '/auth/logout', []);

    echo "Deactivation takes effect at once\n";
    $k = new Client();
    $k->login('zz_test_kick', $pw, 'staff');
    check('signed in before deactivation', $k->call('GET', '/auth/me')['_status'] === 200);
    $pdo->exec("UPDATE users SET status='Inactive' WHERE username='zz_test_kick'");
    check('same session is refused after deactivation', $k->call('GET', '/auth/me')['_status'] === 401);

    echo "Registration\n";
    $g = new Client();
    $good = ['fullName' => 'Reg Test Person', 'username' => 'zz_test_reg', 'email' => 'zz_test_reg@example.test',
             'mobile' => '09171234567', 'password' => 'Reg-pass-789', 'role' => 'renter'];
    $r = $g->call('POST', '/auth/register', $good, false);
    check('registration works without a session (201)', $r['_status'] === 201 && $r['data']['status'] === 'Pending');
    check('a renter registration also creates a tenant', !empty($r['data']['tenantId']));
    $r = $g->login('zz_test_reg', 'Reg-pass-789', 'renter');
    check('the new account cannot sign in until approved', $r['_status'] === 403 && $r['code'] === 'pending');
    $r = $g->call('POST', '/auth/register', $good, false);
    check('duplicate username is 409', $r['_status'] === 409 && $r['code'] === 'username');
    $r = $g->call('POST', '/auth/register', ['username' => 'zz_test_reg2', 'email' => 'ZZ_TEST_REG@example.test'] + $good, false);
    check('duplicate email is 409 (case-insensitive)', $r['_status'] === 409 && $r['code'] === 'email');
    check('role admin cannot be self-registered', $g->call('POST', '/auth/register', ['username' => 'zz_test_adm', 'role' => 'admin'] + $good, false)['_status'] === 422);
    $r = $g->call('POST', '/auth/register', ['username' => 'zz_test_stf', 'email' => 'zz_test_stf@example.test', 'role' => 'staff'] + $good, false);
    check('role staff cannot be self-registered (422 role)', $r['_status'] === 422 && ($r['code'] ?? '') === 'role', json_encode($r));
    check('and no account was created for it', (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username = 'zz_test_stf'")->fetchColumn() === 0);
    $r = $g->call('POST', '/auth/register', ['username' => 'zz_test_arr', 'email' => 'zz_test_arr@example.test', 'role' => ['staff']] + $good, false);
    check('a non-text role is refused too', $r['_status'] === 422 && ($r['code'] ?? '') === 'role');
    $noRole = $good;
    unset($noRole['role']);
    $r = $g->call('POST', '/auth/register', ['username' => 'zz_test_nor', 'email' => 'zz_test_nor@example.test'] + $noRole, false);
    check('leaving the role out still makes a renter', $r['_status'] === 201 && $r['data']['role'] === 'renter');
    check('short password is refused', $g->call('POST', '/auth/register', ['username' => 'zz_test_sp', 'password' => '1234567'] + $good, false)['code'] === 'password');
    check('bad mobile is refused', $g->call('POST', '/auth/register', ['username' => 'zz_test_bm', 'mobile' => '12345'] + $good, false)['code'] === 'mobile');
    check('bad username is refused', $g->call('POST', '/auth/register', ['username' => 'a b!'] + $good, false)['code'] === 'username');
    $r = $g->call('POST', '/auth/register', ['username' => "zz_test_sql'; DROP TABLE users;--"] + $good, false);
    check('SQL in a field is just refused as an invalid username', $r['_status'] === 422);
    check('users table still exists', (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0);

    echo "Audit log\n";
    $rows = fn(string $a) => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $pdo->quote($a) . " AND created_at >= " . $pdo->quote($started))->fetchColumn();
    check('sign-ins are logged', $rows('login') >= 1);
    check('failed sign-ins are logged', $rows('login.failed') >= 1);
    check('lockouts are logged', $rows('login.locked') >= 1);
    check('sign-outs are logged', $rows('logout') >= 1);
    check('password changes are logged', $rows('password.change') >= 1);
    check('registrations are logged', $rows('register') >= 1);
} finally {
    cleanup($pdo, $started);
    $pdo->prepare("UPDATE users SET last_login_at = ? WHERE username = 'admin'")->execute([$adminLastLogin === false ? null : $adminLastLogin]);
    $pdo->prepare("DELETE FROM audit_log WHERE user_id = (SELECT id FROM users WHERE username='admin') AND created_at >= ?")->execute([$started]);
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
