<?php
declare(strict_types=1);
/* Phase 6: the owner's reports. Run: C:\xampp\php\php.exe tests\reports_phase6_test.php */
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
cleanup($pdo);
$started = (string) $pdo->query('SELECT NOW()')->fetchColumn();
$pw = 'Test-pass-123';
make_user($pdo, 'zz_test_admin', 'admin', 'Active', $pw);
cleanup($pdo);
$started = (string) $pdo->query('SELECT NOW()')->fetchColumn();
$pw = 'Test-pass-123';
make_user($pdo, 'zz_test_admin', 'admin', 'Active', $pw);
make_user($pdo, 'zz_test_staff', 'staff', 'Active', $pw);
$u1 = make_user($pdo, 'zz_test_renter', 'renter', 'Active', $pw, true);
$renterId = $u1;
$t1 = (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $u1")->fetchColumn();
try {
    $admin = new Client(); $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client(); $staff->login('zz_test_staff', $pw, 'staff');
    $renter = new Client(); $renter->login('zz_test_renter', $pw, 'renter');
    $out = new Client();
    $keys = ['monthly', 'annual', 'tenants', 'applications', 'unpaid', 'maintenance', 'overdue', 'occupancy', 'collections', 'requests'];

    echo "Access and shape\n";
    foreach ($keys as $k) {
        check("$k: signed out is 401", $out->call('GET', "/reports/$k")['_status'] === 401);
        check("$k: renter is 403", $renter->call('GET', "/reports/$k")['_status'] === 403);
        $r = $staff->call('GET', "/reports/$k");
        check("$k: staff gets the standard shape", $r['_status'] === 200 && isset($r['data']['title'], $r['data']['subtitle'], $r['data']['columns'], $r['data']['rows'], $r['data']['summary']) && $r['data']['columns'] !== [], json_encode($r['data']['title'] ?? $r));
    }
    check('bad month is 422', $admin->call('GET', '/reports/monthly?month=2026-13')['_status'] === 422);
    check('bad year is 422', $admin->call('GET', '/reports/annual?year=26')['_status'] === 422);

    echo "Collections\n";
    $a = $admin->call('POST', '/billing', ['tenantId' => $t1, 'period' => '2031-05', 'amount' => 900])['data'];
    $b = $admin->call('POST', '/billing', ['tenantId' => $t1, 'period' => '2031-06', 'amount' => 400])['data'];
    $month = date('Y-m');
    $m0 = $admin->call('GET', "/reports/monthly?month=$month")['data'];
    $y0 = $admin->call('GET', '/reports/annual?year=' . date('Y'))['data'];
    $u0 = $admin->call('GET', '/reports/unpaid')['data'];
    $admin->call('POST', "/billing/{$a['id']}/pay", ['paidDate' => date('Y-m-d'), 'orNumber' => 'ZZ-REP-1']);
    $m1 = $admin->call('GET', "/reports/monthly?month=$month")['data'];
    $y1 = $admin->call('GET', '/reports/annual?year=' . date('Y'))['data'];
    $u1r = $admin->call('GET', '/reports/unpaid')['data'];
    $tot = fn(array $r) => $r['summary'][1]['value'];
    check('monthly total rises by 900', abs($tot($m1) - $tot($m0) - 900) < 0.01);
    check('annual total rises by 900', abs($tot($y1) - $tot($y0) - 900) < 0.01);
    check('annual has 12 rows', count($y1['rows']) === 12);
    check('unpaid report loses the paid bill', $u1r['summary'][0]['value'] === $u0['summary'][0]['value'] - 1 || $u0['summary'][0]['value'] === 0);
    check('unpaid report lists the unpaid bill', count(array_filter($u1r['rows'], fn($x) => $x['period'] === '2031-06' && $x['status'] === 'Unpaid')) === 1);

    echo "Tenants, applications, maintenance\n";
    $t = $admin->call('GET', '/reports/tenants')['data'];
    $mine = array_values(array_filter($t['rows'], fn($x) => $x['name'] === 'Zz zz_test_renter'));
    check('tenant report lists the tenant with balance 400', count($mine) === 1 && abs($mine[0]['owed'] - 400) < 0.01);
    $today = date('Y-m-d');
    $s = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 100, 'notes' => 'zz_test rep'])['data'];
    $mr = $admin->call('POST', '/maintenance', ['stallId' => $s['id'], 'description' => 'zz_test leak', 'category' => 'Plumbing', 'cost' => 250]);
    check('maintenance record created', $mr['_status'] === 201, json_encode($mr));
    $m = $admin->call('GET', "/reports/maintenance?from=$today&to=$today")['data'];
    $row = array_values(array_filter($m['rows'], fn($x) => $x['description'] === 'zz_test leak'));
    check('maintenance report lists it as Pending with cost', count($row) === 1 && $row[0]['status'] === 'Pending' && abs($row[0]['cost'] - 250) < 0.01);
    check('maintenance cost is in the summary', $m['summary'][2]['value'] >= 250);
    $ap = $admin->call('GET', "/reports/applications?from=$today&to=$today")['data'];
    check('application report responds with a count', $ap['summary'][0]['label'] === 'Applications');
    check('bad range is 422', $admin->call('GET', '/reports/maintenance?from=2026-12-31&to=2026-01-01')['_status'] === 422);
} finally {
    $pdo->exec("DELETE FROM maintenance_requests WHERE description LIKE 'zz\\_test%'");
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity IN ('stall','billing','maintenance') AND created_at >= " . $pdo->quote($started));
}
echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
