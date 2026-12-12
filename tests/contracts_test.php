<?php
declare(strict_types=1);

/*
 * B4 contract tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\contracts_test.php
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
    $pdo->exec("DELETE FROM contracts WHERE tenant_id IN $tenants OR created_by IN $ids OR stall_id IN (SELECT id FROM stalls WHERE notes LIKE 'zz\\_test%')");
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
$tid = fn(int $uid): int => (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $uid")->fetchColumn();
$t1 = $tid($u1);
$t2 = $tid($u2);
$contractsBefore = (int) $pdo->query('SELECT COUNT(*) FROM contracts')->fetchColumn();

try {
    $admin = new Client();
    $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client();
    $staff->login('zz_test_staff', $pw, 'staff');
    $renter = new Client();
    $renter->login('zz_test_renter', $pw, 'renter');
    $out = new Client();

    $s1 = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 1500, 'notes' => 'zz_test 1'])['data'];
    $s2 = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 2500, 'notes' => 'zz_test 2'])['data'];
    $s3 = $admin->call('POST', '/stalls', ['section' => 'Fish', 'monthlyRate' => 800, 'notes' => 'zz_test 3'])['data'];
    $admin->call('POST', "/stalls/{$s1['id']}/assign", ['tenantId' => $t1]);
    $admin->call('POST', "/stalls/{$s2['id']}/assign", ['tenantId' => $t2]);

    echo "Who may call what\n";
    foreach ([['GET', '/contracts'], ['GET', '/contracts/1']] as [$m, $p]) {
        check("signed-out $m $p is 401", $out->call($m, $p)['_status'] === 401);
        check("renter $m $p is 403", $renter->call($m, $p)['_status'] === 403);
    }
    check('staff can list contracts', $staff->call('GET', '/contracts')['_status'] === 200);
    foreach ([['POST', '/contracts'], ['PATCH', '/contracts/1'], ['POST', '/contracts/1/terminate'], ['DELETE', '/contracts/1']] as [$m, $p]) {
        check("staff $m $p is 403", $staff->call($m, $p, [])['_status'] === 403);
        check("renter $m $p is 403", $renter->call($m, $p, [])['_status'] === 403);
    }

    echo "Creating
";
    $cbody = ['stallId' => $s1['id'], 'monthlyRent' => 1500, 'startDate' => '2025-01-01', 'endDate' => '2025-12-31'];
    $r = $admin->call('POST', '/contracts', $cbody);
    check('contract is created (201)', $r['_status'] === 201 && $r['data']['tenantId'] === $t1 && $r['data']['stallNo'] === $s1['stallNo']);
    $c1 = $r['data'] ?? [];
    check('code looks like LC-00001', (bool) preg_match('/^LC-\d{5,}$/', $c1['code']));
    check('a contract that ended shows Expired', $c1['status'] === 'Expired');

    $r = $admin->call('POST', '/contracts', ['stallId' => $s3['id']] + $cbody);
    check('a stall without a tenant is refused', $r['_status'] === 422 && $r['code'] === 'stallId');
    $r = $admin->call('POST', '/contracts', ['stallId' => 99999999] + $cbody);
    check('an unknown stall is 404', $r['_status'] === 404);
    $r = $admin->call('POST', '/contracts', ['monthlyRent' => -1] + $cbody);
    check('negative rent is refused on monthlyRent', $r['_status'] === 422 && $r['code'] === 'monthlyRent');
    $r = $admin->call('POST', '/contracts', ['monthlyRent' => 0] + $cbody);
    check('zero rent is refused on monthlyRent', $r['_status'] === 422 && ($r['code'] ?? '') === 'monthlyRent', json_encode($r));
    $r = $admin->call('POST', '/contracts', ['monthlyRent' => 'abc'] + $cbody);
    check('text rent is refused', $r['_status'] === 422 && $r['code'] === 'monthlyRent');
    $r = $admin->call('POST', '/contracts', ['startDate' => '2026-02-30'] + $cbody);
    check('an impossible date is refused', $r['_status'] === 422 && $r['code'] === 'startDate');
    $r = $admin->call('POST', '/contracts', ['startDate' => '2026-12-31', 'endDate' => '2026-12-31'] + $cbody);
    check('end must be after start', $r['_status'] === 422 && $r['code'] === 'endDate');
    $r = $admin->call('POST', '/contracts', ['stallId' => 'x'] + $cbody);
    check('missing stall is refused', $r['_status'] === 422 && $r['code'] === 'stallId');

    echo "Overlap rule\n";
    $r = $admin->call('POST', '/contracts', ['startDate' => '2025-06-01', 'endDate' => '2026-06-01'] + $cbody);
    check('overlapping dates on the same stall are refused', $r['_status'] === 409 && $r['code'] === 'overlap');
    $r = $admin->call('POST', '/contracts', ['startDate' => '2024-01-01', 'endDate' => '2025-01-01'] + $cbody);
    check('touching the first day is an overlap', $r['_status'] === 409 && $r['code'] === 'overlap');
    $r = $admin->call('POST', '/contracts', ['startDate' => '2026-01-01', 'endDate' => '2026-12-31'] + $cbody);
    check('the next period right after is allowed', $r['_status'] === 201);
    $c2 = $r['data'];
    $r = $admin->call('POST', '/contracts', ['stallId' => $s2['id']] + $cbody);
    check('the same dates on another stall are allowed', $r['_status'] === 201 && $r['data']['tenantId'] === $t2);
    $c3 = $r['data'];

    echo "Statuses\n";
    $future = $admin->call('POST', '/contracts', ['stallId' => $s2['id'], 'startDate' => '2099-01-01', 'endDate' => '2099-12-31', 'monthlyRent' => 1])['data'];
    check('a contract that has not started shows Pending', $future['status'] === 'Pending');
    $y = (int) date('Y');
    $now = $admin->call('POST', '/contracts', ['stallId' => $s2['id'], 'startDate' => ($y + 1) . '-02-01', 'endDate' => ($y + 2) . '-02-01', 'monthlyRent' => 1]);
    check('a contract starting next year is created and shows Pending', $now['_status'] === 201 && $now['data']['status'] === 'Pending', json_encode($now));
    $cur = $admin->call('PATCH', "/contracts/{$c3['id']}", ['startDate' => ($y - 1) . '-01-01', 'endDate' => ($y + 1) . '-01-01']);
    check('a running contract shows Active', $cur['_status'] === 200 && $cur['data']['status'] === 'Active');
    $list = fn(string $q) => $admin->call('GET', '/contracts' . $q)['data'];
    $pendingList = $list('?status=Pending&q=zz');
    check('the Pending filter returns only Pending contracts, including the future ones',
        count($pendingList) >= 2
        && count(array_filter($pendingList, fn($c) => $c['status'] !== 'Pending')) === 0
        && in_array($future['id'], array_column($pendingList, 'id'), true)
        && in_array($now['data']['id'], array_column($pendingList, 'id'), true));
    $actives = array_filter($list('?status=Active'), fn($c) => $c['id'] === $c3['id']);
    check('Active filter finds the running one', count($actives) === 1);
    $expired = array_filter($list('?status=Expired'), fn($c) => $c['id'] === $c1['id']);
    check('Expired filter finds the old one', count($expired) === 1);
    check('search by stall number', count(array_filter($list('?q=' . urlencode($s1['stallNo'])), fn($c) => $c['id'] === $c1['id'])) === 1);
    check('GET one contract', $admin->call('GET', "/contracts/{$c1['id']}")['data']['code'] === $c1['code']);
    check('GET a missing contract is 404', $admin->call('GET', '/contracts/99999999')['_status'] === 404);

    echo "Editing\n";
    $r = $admin->call('PATCH', "/contracts/{$c2['id']}", ['monthlyRent' => 1600]);
    check('rent can change on its own', $r['_status'] === 200 && $r['data']['monthlyRent'] === 1600.0 && $r['data']['startDate'] === '2026-01-01');
    $r = $admin->call('PATCH', "/contracts/{$c2['id']}", ['monthlyRent' => 0]);
    check('zero rent on edit is refused on monthlyRent', $r['_status'] === 422 && ($r['code'] ?? '') === 'monthlyRent', json_encode($r));
    $r = $admin->call('PATCH', "/contracts/{$c2['id']}", ['startDate' => '2025-06-01']);
    check('editing into another contract is refused', $r['_status'] === 409 && $r['code'] === 'overlap');
    $r = $admin->call('PATCH', "/contracts/{$c2['id']}", ['stallId' => $s3['id']]);
    check('moving to a stall without a tenant is refused', $r['_status'] === 422);
    $before = $pdo->query("SELECT tenant_id, stall_id FROM contracts WHERE id = {$c2['id']}")->fetch();
    $r = $admin->call('PATCH', "/contracts/{$c2['id']}", ['stallId' => $s2['id'], 'startDate' => '2030-01-01', 'endDate' => '2030-12-31']);
    check('moving to a different tenant stall is refused (409)', $r['_status'] === 409 && ($r['code'] ?? '') === 'stallId' && str_contains($r['message'] ?? '', 'new contract'), json_encode($r));
    $after = $pdo->query("SELECT tenant_id, stall_id, start_date FROM contracts WHERE id = {$c2['id']}")->fetch();
    check('the refused edit changed nothing', $after['tenant_id'] === $before['tenant_id'] && $after['stall_id'] === $before['stall_id'] && $after['start_date'] !== '2030-01-01');
    // A tenant holds one stall, so the contract's own stall is the only one an edit may name.
    $r = $admin->call('PATCH', "/contracts/{$c2['id']}", ['stallId' => $c2['stallId'], 'monthlyRent' => 1650]);
    check('naming its own stall again is fine', $r['_status'] === 200 && $r['data']['monthlyRent'] === 1650.0, json_encode($r));
    $log = $pdo->query("SELECT details FROM audit_log WHERE action = 'contract.update' AND entity_id = {$c2['id']} ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('the audit entry records before and after', $log !== false && str_contains($log, 'before') && str_contains($log, 'after'));
    check('PATCH a missing contract is 404', $admin->call('PATCH', '/contracts/99999999', ['monthlyRent' => 1])['_status'] === 404);

    echo "Terminate and release\n";
    $r = $admin->call('POST', "/stalls/{$s2['id']}/release");
    check('a stall with a live contract cannot be released', $r['_status'] === 409 && $r['code'] === 'active_contract');
    foreach ($admin->call('GET', '/contracts?q=' . urlencode($s2['stallNo']))['data'] as $c) {
        $admin->call('POST', "/contracts/{$c['id']}/terminate");
    }
    $r = $admin->call('POST', "/contracts/{$c3['id']}/terminate");
    check('terminating twice is refused', $r['_status'] === 409 && $r['code'] === 'terminated');
    $r = $admin->call('GET', "/contracts/{$c3['id']}");
    check('a terminated contract shows Terminated', $r['data']['status'] === 'Terminated');
    $r = $admin->call('PATCH', "/contracts/{$c3['id']}", ['monthlyRent' => 5]);
    check('a terminated contract cannot be edited', $r['_status'] === 409 && $r['code'] === 'terminated');
    $r = $admin->call('POST', '/contracts', ['stallId' => $s2['id'], 'startDate' => ($y - 1) . '-01-01', 'endDate' => ($y + 1) . '-01-01', 'monthlyRent' => 900]);
    check('a terminated contract frees its dates', $r['_status'] === 201);
    $admin->call('POST', "/contracts/{$r['data']['id']}/terminate");
    check('release works once nothing is live', $admin->call('POST', "/stalls/{$s2['id']}/release")['_status'] === 200);

    echo "Delete\n";
    $pdo->prepare("INSERT INTO billing (tenant_id, contract_id, stall_no, period, due_date, amount) VALUES (?, ?, 'X', '2026-05', '2026-05-01', 1500)")->execute([$t1, $c1['id']]);
    $live = $admin->call('GET', "/contracts/{$c2['id']}")['data'];
    check('(setup) the contract used for the active-delete check is Active', $live['status'] === 'Active', json_encode($live));
    $r = $admin->call('DELETE', "/contracts/{$c2['id']}");
    check('an Active contract cannot be deleted (409 active_contract)', $r['_status'] === 409 && ($r['code'] ?? '') === 'active_contract', json_encode($r));
    check('the Active contract is still there and nothing was logged',
        (int) $pdo->query("SELECT COUNT(*) FROM contracts WHERE id = {$c2['id']}")->fetchColumn() === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'contract.delete' AND entity_id = {$c2['id']}")->fetchColumn() === 0);
    $r = $admin->call('DELETE', "/contracts/{$c1['id']}");
    check('a contract that bills were made from cannot be deleted (409 has_history)', $r['_status'] === 409 && ($r['code'] ?? '') === 'has_history', json_encode($r));
    check('the contract and its bill link are untouched',
        (int) $pdo->query("SELECT COUNT(*) FROM contracts WHERE id = {$c1['id']}")->fetchColumn() === 1
        && (int) $pdo->query("SELECT contract_id FROM billing WHERE tenant_id = $t1 AND period = '2026-05'")->fetchColumn() === (int) $c1['id']);
    check('a refused delete is not logged', (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'contract.delete' AND entity_id = {$c1['id']}")->fetchColumn() === 0);
    $pdo->prepare('DELETE FROM billing WHERE tenant_id = ? AND period = ?')->execute([$t1, '2026-05']);
    $r = $admin->call('DELETE', "/contracts/{$c1['id']}");
    check('a contract with no bills can be deleted', $r['_status'] === 200, json_encode($r));
    check('deleting again is 404', $admin->call('DELETE', "/contracts/{$c1['id']}")['_status'] === 404);

    echo "Inactive tenants and live leases\n";
    $u3 = make_user($pdo, 'zz_test_renter3', 'renter', 'Active', $pw, true);
    $t3 = $tid($u3);
    $admin->call('POST', "/stalls/{$s3['id']}/assign", ['tenantId' => $t3]);
    $pdo->exec("UPDATE tenants SET status = 'Inactive' WHERE id = $t3"); // an old record left Inactive while holding a stall
    $r = $admin->call('POST', '/contracts', ['stallId' => $s3['id'], 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'monthlyRent' => 800]);
    check('a contract for an inactive tenant is refused (422)', $r['_status'] === 422 && ($r['code'] ?? '') === 'stallId' && str_contains($r['message'] ?? '', 'not an active tenant'), json_encode($r));
    $pdo->exec("UPDATE tenants SET status = 'Active' WHERE id = $t3");
    $r = $admin->call('POST', '/contracts', ['stallId' => $s3['id'], 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'monthlyRent' => 800]);
    check('the same contract is accepted once the tenant is active', $r['_status'] === 201, json_encode($r));
    $live = $r['data'] ?? [];
    $r = $admin->call('PATCH', "/users/$u3", ['status' => 'Inactive']);
    check('a renter with a stall and a live contract cannot be deactivated', $r['_status'] === 409 && ($r['code'] ?? '') === 'active_lease' && str_contains($r['message'] ?? '', $s3['stallNo']) && str_contains($r['message'] ?? '', (string) ($live['code'] ?? 'no-code')), json_encode($r));
    check('the tenant is still billed: still Active', $pdo->query("SELECT status FROM tenants WHERE id = $t3")->fetchColumn() === 'Active');
    $admin->call('POST', "/contracts/{$live['id']}/terminate");
    $r = $admin->call('PATCH', "/users/$u3", ['status' => 'Inactive']);
    check('with the stall still held, a terminated contract does not free them', $r['_status'] === 409 && ($r['code'] ?? '') === 'active_lease');
    $admin->call('POST', "/stalls/{$s3['id']}/release");
    $r = $admin->call('PATCH', "/users/$u3", ['status' => 'Inactive']);
    check('after the contract ends and the stall is released they can be deactivated', $r['_status'] === 200, json_encode($r));

    echo "Audit log\n";
    $rows = fn(string $x) => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $pdo->quote($x) . " AND created_at >= " . $pdo->quote($started))->fetchColumn();
    foreach (['contract.create', 'contract.update', 'contract.terminate', 'contract.delete'] as $action) {
        check("$action is logged", $rows($action) >= 1);
    }
} finally {
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity IN ('stall', 'user', 'contract') AND created_at >= " . $pdo->quote($started));
}
check('no test contracts are left behind', (int) $pdo->query('SELECT COUNT(*) FROM contracts')->fetchColumn() === $contractsBefore);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
