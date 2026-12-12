<?php
declare(strict_types=1);

/*
 * B3 stall and tenant tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\stalls_test.php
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
    $pdo->exec("DELETE FROM contracts WHERE tenant_id IN $tenants OR stall_id IN (SELECT id FROM stalls WHERE notes LIKE 'zz\\_test%')");
    $pdo->exec("DELETE FROM stalls WHERE notes LIKE 'zz\\_test%'");
    $pdo->exec("UPDATE stalls SET tenant_id = NULL WHERE tenant_id IN $tenants");
    $pdo->exec("DELETE FROM tenants WHERE full_name LIKE 'Zz %' OR user_id IN $ids");
    $pdo->exec("DELETE FROM audit_log WHERE user_id IN $ids");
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
$u1 = make_user($pdo, 'zz_test_renter', 'renter', 'Active', $pw, true);
$u2 = make_user($pdo, 'zz_test_renter2', 'renter', 'Active', $pw, true);
$u3 = make_user($pdo, 'zz_test_renter3', 'renter', 'Inactive', $pw, true);
$tid = fn(int $uid): int => (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $uid")->fetchColumn();
$t1 = $tid($u1);
$t2 = $tid($u2);
$t3 = $tid($u3);
$pdo->exec("UPDATE tenants SET status = 'Inactive' WHERE id = $t3");
$stallCountBefore = (int) $pdo->query('SELECT COUNT(*) FROM stalls')->fetchColumn();

try {
    $admin = new Client();
    $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client();
    $staff->login('zz_test_staff', $pw, 'staff');
    $renter = new Client();
    $renter->login('zz_test_renter', $pw, 'renter');
    $out = new Client();

    echo "Who may call what\n";
    foreach ([['GET', '/stalls'], ['GET', '/tenants']] as [$m, $p]) {
        check("signed-out $m $p is 401", $out->call($m, $p)['_status'] === 401);
        check("renter $m $p is 403", $renter->call($m, $p)['_status'] === 403);
        check("staff $m $p is 200", $staff->call($m, $p)['_status'] === 200);
        check("admin $m $p is 200", $admin->call($m, $p)['_status'] === 200);
    }
    foreach ([['POST', '/stalls'], ['PATCH', '/stalls/1'], ['DELETE', '/stalls/1'], ['POST', '/stalls/1/assign'], ['POST', '/stalls/1/release']] as [$m, $p]) {
        check("staff $m $p is 403", $staff->call($m, $p, [])['_status'] === 403);
        check("renter $m $p is 403", $renter->call($m, $p, [])['_status'] === 403);
    }
    check('admin write without CSRF token is refused', $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 1], false)['_status'] === 403);

    echo "Adding stalls\n";
    $r = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 1500, 'notes' => 'zz_test a']);
    check('stall is created (201)', $r['_status'] === 201 && $r['data']['status'] === 'Vacant');
    $a = $r['data'];
    check('number looks like MEA-001', (bool) preg_match('/^MEA-\d{3}$/', $a['stallNo']));
    $r = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => '2000.50', 'notes' => 'zz_test b']);
    $b = $r['data'];
    check('second stall gets the next number', $b['stallNo'] !== $a['stallNo'] && $b['monthlyRate'] === 2000.5);
    check('next-number shows the following free one', $admin->call('GET', '/stalls/next-number?section=Meat')['data']['stallNo'] !== $a['stallNo']);
    $r = $admin->call('POST', '/stalls', ['section' => 'Fish', 'monthlyRate' => 900, 'notes' => 'zz_test c']);
    $c = $r['data'];
    check('Fish stall uses FIS code', str_starts_with($c['stallNo'], 'FIS-'));

    $r = $admin->call('POST', '/stalls', ['section' => 'Candy', 'monthlyRate' => 1]);
    check('unknown section is refused on "section"', $r['_status'] === 422 && $r['code'] === 'section');
    $r = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => -5]);
    check('negative rate is refused on "monthlyRate"', $r['_status'] === 422 && $r['code'] === 'monthlyRate');
    $r = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 0]);
    check('zero rate is refused on "monthlyRate"', $r['_status'] === 422 && ($r['code'] ?? '') === 'monthlyRate', json_encode($r));
    $r = $admin->call('POST', '/stalls', ['section' => 'Meat']);
    check('missing rate is refused', $r['_status'] === 422 && $r['code'] === 'monthlyRate');
    $r = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 'abc']);
    check('text rate is refused', $r['_status'] === 422 && $r['code'] === 'monthlyRate');

    echo "Listing and filtering\n";
    $r = $admin->call('GET', '/stalls?section=Fish&q=' . $c['stallNo']);
    check('filter by section and search', $r['_status'] === 200 && count($r['data']) === 1 && $r['data'][0]['id'] === $c['id']);
    $r = $admin->call('GET', '/stalls?status=Maintenance');
    check('status filter returns only that status', array_reduce($r['data'], fn($ok, $s) => $ok && $s['status'] === 'Maintenance', true));

    echo "Editing\n";
    $r = $admin->call('PATCH', "/stalls/{$a['id']}", ['monthlyRate' => 1750, 'notes' => 'zz_test a2']);
    check('rate changes and the number stays', $r['_status'] === 200 && $r['data']['monthlyRate'] === 1750.0 && $r['data']['stallNo'] === $a['stallNo']);
    $r = $admin->call('PATCH', "/stalls/{$a['id']}", ['monthlyRate' => 0]);
    check('zero rate on edit is refused on "monthlyRate"', $r['_status'] === 422 && ($r['code'] ?? '') === 'monthlyRate', json_encode($r));
    $r = $admin->call('PATCH', "/stalls/{$b['id']}", ['section' => 'Rice']);
    check('changing section gives a number in the new section', $r['_status'] === 200 && str_starts_with($r['data']['stallNo'], 'RIC-'));
    $b['stallNo'] = $r['data']['stallNo'];
    $r = $admin->call('PATCH', "/stalls/{$b['id']}", ['status' => 'Maintenance']);
    check('vacant stall can go to Maintenance', $r['data']['status'] === 'Maintenance');
    $r = $admin->call('PATCH', "/stalls/{$b['id']}", ['status' => 'Occupied']);
    check('cannot be set Occupied by hand', $r['_status'] === 422 && $r['code'] === 'status');
    $admin->call('PATCH', "/stalls/{$b['id']}", ['status' => 'Vacant']);
    check('PATCH a missing stall is 404', $admin->call('PATCH', '/stalls/99999999', ['notes' => 'x'])['_status'] === 404);

    echo "Assigning a tenant\n";
    $r = $admin->call('POST', "/stalls/{$a['id']}/assign", ['tenantId' => $t1]);
    check('assign works', $r['_status'] === 200 && $r['data']['status'] === 'Occupied' && $r['data']['tenantId'] === $t1);
    check('the stall shows the tenant name', $r['data']['tenantName'] === 'Zz zz_test_renter');
    $r = $admin->call('POST', "/stalls/{$a['id']}/assign", ['tenantId' => $t2]);
    check('an occupied stall cannot be assigned again', $r['_status'] === 409 && $r['code'] === 'unavailable');
    $r = $admin->call('POST', "/stalls/{$c['id']}/assign", ['tenantId' => $t1]);
    check('a tenant cannot take a second stall', $r['_status'] === 409 && $r['code'] === 'already_assigned');
    $r = $admin->call('POST', "/stalls/{$c['id']}/assign", ['tenantId' => $t3]);
    check('an inactive tenant cannot be assigned', $r['_status'] === 422 && $r['code'] === 'tenantId');
    $r = $admin->call('POST', "/stalls/{$c['id']}/assign", ['tenantId' => 99999999]);
    check('an unknown tenant is 404', $r['_status'] === 404);
    $r = $admin->call('POST', "/stalls/{$c['id']}/assign", []);
    check('missing tenant is refused', $r['_status'] === 422 && $r['code'] === 'tenantId');
    check('assign on a missing stall is 404', $admin->call('POST', '/stalls/99999999/assign', ['tenantId' => $t2])['_status'] === 404);
    $admin->call('PATCH', "/stalls/{$c['id']}", ['status' => 'Maintenance']);
    $r = $admin->call('POST', "/stalls/{$c['id']}/assign", ['tenantId' => $t2]);
    check('a stall under Maintenance cannot be assigned', $r['_status'] === 409 && $r['code'] === 'unavailable');
    $admin->call('PATCH', "/stalls/{$c['id']}", ['status' => 'Vacant']);

    $r = $admin->call('PATCH', "/stalls/{$a['id']}", ['status' => 'Vacant']);
    check('an occupied stall cannot be set Vacant by hand', $r['_status'] === 409);
    $r = $admin->call('PATCH', "/stalls/{$a['id']}", ['monthlyRate' => 1800]);
    check('an occupied stall can still change its rate', $r['_status'] === 200 && $r['data']['status'] === 'Occupied');
    $r = $admin->call('PATCH', "/stalls/{$a['id']}", ['section' => 'Fish']);
    check('an occupied stall cannot change section (409 section)', $r['_status'] === 409 && ($r['code'] ?? '') === 'section', json_encode($r));
    $stillA = $pdo->query("SELECT section, stall_no FROM stalls WHERE id = {$a['id']}")->fetch();
    check('refused section change leaves section and stallNo unchanged', $stillA && $stillA['section'] === 'Meat' && $stillA['stall_no'] === $a['stallNo'], json_encode($stillA));
    $r = $admin->call('PATCH', "/stalls/{$a['id']}", ['section' => 'Meat', 'monthlyRate' => 1850, 'notes' => 'zz_test a3']);
    check('an occupied stall can still edit rate and notes without changing section', $r['_status'] === 200 && $r['data']['monthlyRate'] === 1850.0 && $r['data']['notes'] === 'zz_test a3' && $r['data']['stallNo'] === $a['stallNo'], json_encode($r));

    echo "Tenants\n";
    $r = $admin->call('GET', '/tenants?q=zz_test_renter');
    check('search finds the test tenants', $r['_status'] === 200 && count($r['data']) >= 3);
    $found = array_values(array_filter($r['data'], fn($t) => $t['id'] === $t1));
    $row = $found[0] ?? null;
    check('tenant shows its stall and section', $row && $row['stallNo'] === $a['stallNo'] && $row['section'] === 'Meat');
    $r = $admin->call('GET', '/tenants?unassigned=1&q=zz_test_renter');
    $ids = array_column($r['data'], 'id');
    check('unassigned list holds active tenants without a stall only', in_array($t2, $ids, true) && !in_array($t1, $ids, true) && !in_array($t3, $ids, true));
    $r = $admin->call('GET', '/tenants?section=Meat&q=zz_test_renter');
    check('section filter works', count($r['data']) === 1 && $r['data'][0]['id'] === $t1);
    check('GET one tenant', ($admin->call('GET', "/tenants/$t1")['data']['id'] ?? 0) === $t1);
    check('GET missing tenant is 404', $admin->call('GET', '/tenants/99999999')['_status'] === 404);

    echo "Balance figures\n";
    $ins = $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount, status, paid_date) VALUES (?, 'X', ?, ?, ?, ?, ?)");
    $ins->execute([$t1, '2026-10', '2026-10-01', 1500, 'Unpaid', null]);
    $ins->execute([$t1, '2026-11', '2026-11-01', 1500, 'Paid', '2026-11-02']);
    $ins->execute([$t1, '2099-01', '2099-01-01', 700, 'Unpaid', null]);
    $row = $admin->call('GET', "/tenants/$t1")['data'];
    check('bill count counts every month', $row['billCount'] === 3);
    check('owed adds the unpaid months', $row['owed'] === 2200.0);
    check('only the late month counts as overdue', $row['overdueCount'] === 1);

    echo "Release and delete\n";
    $pdo->prepare("INSERT INTO contracts (code, tenant_id, stall_id, monthly_rent, start_date, end_date, status) VALUES ('ZZ-T-1', ?, ?, 1500, '2026-01-01', '2027-01-01', 'Active')")->execute([$t1, $a['id']]);
    $r = $admin->call('POST', "/stalls/{$a['id']}/release");
    check('release is blocked by an active contract', $r['_status'] === 409 && $r['code'] === 'active_contract');
    $r = $admin->call('DELETE', "/stalls/{$a['id']}");
    check('delete is blocked while occupied', $r['_status'] === 409 && $r['code'] === 'has_history');
    $pdo->exec("UPDATE contracts SET status = 'Terminated' WHERE code = 'ZZ-T-1'");
    $r = $admin->call('POST', "/stalls/{$a['id']}/release");
    check('release works once the contract has ended', $r['_status'] === 200 && $r['data']['status'] === 'Vacant' && $r['data']['tenantId'] === null);
    check('release on an empty stall is refused', $admin->call('POST', "/stalls/{$a['id']}/release")['_status'] === 409);
    $r = $admin->call('DELETE', "/stalls/{$a['id']}");
    check('delete is blocked by contract history', $r['_status'] === 409 && $r['code'] === 'has_history');
    $r = $admin->call('DELETE', "/stalls/{$c['id']}");
    check('an unused stall deletes', $r['_status'] === 200);
    check('deleting again is 404', $admin->call('DELETE', "/stalls/{$c['id']}")['_status'] === 404);

    echo "Users page and stalls agree\n";
    $admin->call('POST', "/stalls/{$b['id']}/assign", ['tenantId' => $t2]);
    $users = $admin->call('GET', '/users?q=zz_test_renter2')['data'];
    check('Users list shows the stall number', ($users[0]['stall'] ?? null) === $b['stallNo']);
    $r = $admin->call('PATCH', "/users/$u2", ['status' => 'Inactive']);
    check('a renter who still holds a stall cannot be deactivated (409 active_lease)', $r['_status'] === 409 && ($r['code'] ?? '') === 'active_lease' && str_contains($r['message'] ?? '', $b['stallNo']), json_encode($r));
    check('the account and tenant stay Active', $pdo->query("SELECT u.status FROM users u WHERE u.id = $u2")->fetchColumn() === 'Active' && $pdo->query("SELECT status FROM tenants WHERE id = $t2")->fetchColumn() === 'Active');
    $r = $admin->call('PATCH', "/users/$u2", ['status' => 'Pending']);
    check('nor can they be put back to Pending while holding a stall', $r['_status'] === 409 && ($r['code'] ?? '') === 'active_lease');
    $r = $admin->call('PATCH', "/users/$u2", ['fullName' => 'Zz Renamed Renter']);
    check('other edits to that renter still work', $r['_status'] === 200);
    $r = $admin->call('DELETE', "/users/$u2");
    check('a renter with a stall cannot be deleted', $r['_status'] === 409);
    // Free the stall: any live contract on it has to end first.
    foreach ($admin->call('GET', '/contracts?q=' . urlencode($b['stallNo']))['data'] ?? [] as $contract) {
        $admin->call('POST', "/contracts/{$contract['id']}/terminate");
    }
    $admin->call('POST', "/stalls/{$b['id']}/release");
    $r = $admin->call('PATCH', "/users/$u2", ['status' => 'Inactive']);
    check('once the stall is released the renter can be deactivated', $r['_status'] === 200, json_encode($r));
    check('the tenant record goes Inactive with the account', $pdo->query("SELECT status FROM tenants WHERE id = $t2")->fetchColumn() === 'Inactive');

    echo "Audit log\n";
    $rows = fn(string $x) => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $pdo->quote($x) . " AND created_at >= " . $pdo->quote($started))->fetchColumn();
    foreach (['stall.create', 'stall.update', 'stall.assign', 'stall.release', 'stall.delete'] as $action) {
        check("$action is logged", $rows($action) >= 1);
    }
} finally {
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity IN ('stall', 'user') AND created_at >= " . $pdo->quote($started));
}
$left = (int) $pdo->query('SELECT COUNT(*) FROM stalls')->fetchColumn();
check('no test stalls are left behind', $left === $stallCountBefore);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
