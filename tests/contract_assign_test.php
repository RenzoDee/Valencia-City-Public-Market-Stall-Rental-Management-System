<?php
declare(strict_types=1);
/* Contract tenant assignment and per-stall maintenance history. Run: C:\xampp\php\php.exe tests\contract_assign_test.php */
$base = getenv('VALCITY_URL') ?: 'http://localhost/valcity/api';
$cfg  = require __DIR__ . '/../backend/config/config.example.php';
$local = __DIR__ . '/../backend/config/config.local.php';
if (is_file($local)) {
    $cfg['db'] = array_replace($cfg['db'], (require $local)['db'] ?? []);
}
// "Today" must match the API's market timezone, not this PC's PHP default.
date_default_timezone_set($cfg['timezone'] ?? 'Asia/Manila');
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
$u1 = make_user($pdo, 'zz_test_renter1', 'renter', 'Active', $pw, true);
$u2 = make_user($pdo, 'zz_test_renter2', 'renter', 'Active', $pw, true);
$u3 = make_user($pdo, 'zz_test_renter3', 'renter', 'Active', $pw, true);
$tid = fn(int $u): int => (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $u")->fetchColumn();
[$t1, $t2, $t3] = [$tid($u1), $tid($u2), $tid($u3)];
$pdo->exec("UPDATE tenants SET status = 'Inactive' WHERE id = $t3");
try {
    $admin = new Client(); $admin->login('zz_test_admin', $pw, 'admin');
    $mk = fn(string $n) => $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 500, 'notes' => "zz_test $n"])['data'];
    [$s1, $s2, $s3, $s4] = [$mk('a'), $mk('b'), $mk('c'), $mk('d')];
    $c = fn(int $stall, ?int $tenant) => $admin->call('POST', '/contracts', ['stallId' => $stall, 'monthlyRent' => 500, 'startDate' => '2031-01-01', 'endDate' => '2031-12-31'] + ($tenant ? ['tenantId' => $tenant] : []));

    echo "Assign tenant when creating a contract\n";
    check('without a tenant a vacant stall is still refused', $c($s1['id'], null)['_status'] === 422);
    $r = $c($s1['id'], $t1);
    check('a vacant stall is given to the chosen tenant and the contract is made', $r['_status'] === 201 && $r['data']['tenantName'] === 'Zz zz_test_renter1' && $r['data']['stallNo'] === $s1['stallNo'], json_encode($r));
    $st = $admin->call('GET', "/stalls?q=" . urlencode($s1['stallNo']))['data'][0] ?? [];
    check('the stall is now Occupied by that tenant', ($st['status'] ?? '') === 'Occupied' && ($st['tenantId'] ?? 0) === $t1);
    check('the assignment is in the audit log', (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'stall.assign' AND entity_id = {$s1['id']}")->fetchColumn() === 1);
    check('the same tenant cannot take a second stall', $c($s2['id'], $t1)['_status'] === 409);
    check('a stall held by another tenant is refused', $c($s1['id'], $t2)['_status'] === 409);
    check('an inactive tenant is refused', $c($s2['id'], $t3)['_status'] === 422);
    check('a missing tenant is 404', $c($s2['id'], 99999999)['_status'] === 404);
    check('a bad tenant id is 422', $admin->call('POST', '/contracts', ['stallId' => $s2['id'], 'tenantId' => 'abc', 'monthlyRent' => 500, 'startDate' => '2032-01-01', 'endDate' => '2032-12-31'])['_status'] === 422);
    check('a refused attempt leaves the stall vacant', ($admin->call('GET', '/stalls?q=' . urlencode($s2['stallNo']))['data'][0]['status'] ?? '') === 'Vacant');
    $admin->call('POST', "/stalls/{$s3['id']}/assign", ['tenantId' => $t2]);
    $r = $admin->call('POST', '/contracts', ['stallId' => $s3['id'], 'tenantId' => $t2, 'monthlyRent' => 500, 'startDate' => '2031-01-01', 'endDate' => '2031-12-31']);
    check('naming the tenant who already holds the stall works', $r['_status'] === 201);
    $r = $admin->call('POST', '/contracts', ['stallId' => $s3['id'], 'monthlyRent' => 500, 'startDate' => '2032-01-01', 'endDate' => '2032-12-31']);
    check('the old way (stall only) still works for an occupied stall', $r['_status'] === 201);

    echo "Maintenance history for one stall\n";
    $m1 = $admin->call('POST', '/maintenance', ['stallId' => $s1['id'], 'description' => 'zz_test leak one', 'category' => 'Plumbing', 'cost' => 100]);
    $m2 = $admin->call('POST', '/maintenance', ['stallId' => $s1['id'], 'description' => 'zz_test wiring two', 'category' => 'Electrical']);
    $m3 = $admin->call('POST', '/maintenance', ['stallId' => $s4['id'], 'description' => 'zz_test other stall', 'category' => 'Other']);
    check('records created', $m1['_status'] === 201 && $m2['_status'] === 201 && $m3['_status'] === 201);
    $r = $admin->call('GET', "/maintenance?stallId={$s1['id']}");
    check('only that stall is listed, all of its records', $r['_status'] === 200 && count($r['data']) === 2 && count(array_filter($r['data'], fn($x) => $x['stallId'] === $s1['id'])) === 2);
    $r = $admin->call('GET', "/maintenance?stallId={$s4['id']}");
    check('another stall shows only its own', count($r['data']) === 1);
} finally {
    $pdo->exec("DELETE FROM maintenance_requests WHERE description LIKE 'zz\\_test%'");
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity IN ('stall','contract') AND created_at >= " . $pdo->quote($started));
}
echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
