<?php
declare(strict_types=1);

/*
 * Payment history and receipt data. Run: C:\xampp\php\php.exe tests\billing_receipt_test.php
 */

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
make_user($pdo, 'zz_test_staff', 'staff', 'Active', $pw);
$u1 = make_user($pdo, 'zz_test_renter', 'renter', 'Active', $pw, true);
$u2 = make_user($pdo, 'zz_test_renter2', 'renter', 'Active', $pw, true);
$t1 = (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $u1")->fetchColumn();
$t2 = (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $u2")->fetchColumn();

try {
    $admin = new Client(); $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client(); $staff->login('zz_test_staff', $pw, 'staff');
    $renter = new Client(); $renter->login('zz_test_renter', $pw, 'renter');
    $out = new Client();

    echo "Access\n";
    check('signed-out is 401', $out->call('GET', '/billing/payments')['_status'] === 401);
    check('renter is 403', $renter->call('GET', '/billing/payments')['_status'] === 403);
    check('staff may read it', $staff->call('GET', '/billing/payments')['_status'] === 200);
    check('bad year is 422', $admin->call('GET', '/billing/payments?year=20x')['_status'] === 422);
    check('bad month is 422', $admin->call('GET', '/billing/payments?month=13')['_status'] === 422);

    echo "Payments\n";
    $b1 = $admin->call('POST', '/billing', ['tenantId' => $t1, 'period' => '2031-03', 'amount' => 1200, 'status' => 'Paid', 'paidDate' => date('Y-m-d'), 'orNumber' => 'ZZ-R-1'])['data'] ?? [];
    $b2 = $admin->call('POST', '/billing', ['tenantId' => $t1, 'period' => '2031-04', 'amount' => 800])['data'] ?? [];
    $b3 = $admin->call('POST', '/billing', ['tenantId' => $t2, 'period' => '2031-03', 'amount' => 500])['data'] ?? [];
    check('test bills created', isset($b1['id'], $b2['id'], $b3['id']));
    $pay = $staff->call('POST', "/billing/{$b3['id']}/pay", ['paidDate' => date('Y-m-d'), 'orNumber' => 'ZZ-R-2']);
    check('staff records a payment', $pay['_status'] === 200 && $pay['data']['orNumber'] === 'ZZ-R-2');
    check('receipt data is on the bill', ($pay['data']['tenantName'] ?? '') !== '' && $pay['data']['paidDate'] === date('Y-m-d') && $pay['data']['period'] === '2031-03' && $pay['data']['amount'] === 500.0);

    $r = $admin->call('GET', '/billing/payments?tenantId=' . $t1);
    check('only paid bills are listed', $r['_status'] === 200 && count($r['data']) === 1 && $r['data'][0]['id'] === $b1['id']);
    $r = $admin->call('GET', '/billing/payments?q=ZZ-R-');
    check('search by OR number finds both', count($r['data']) === 2 && $r['meta']['total'] === 2 && abs($r['meta']['amount'] - 1700) < 0.01);
    $y = date('Y'); $m = (string) (int) date('n');
    $r = $admin->call('GET', "/billing/payments?q=ZZ-R-&year=$y&month=$m");
    check('year and month filter match the payment date', count($r['data']) === 2);
    $r = $admin->call('GET', '/billing/payments?q=ZZ-R-&year=' . ($y - 1));
    check('another year is empty', count($r['data']) === 0);
    $other = (string) ((int) date('n') % 12 + 1);
    $r = $admin->call('GET', "/billing/payments?q=ZZ-R-&year=$y&month=$other");
    check('another month is empty', count($r['data']) === 0);
    $r = $admin->call('GET', '/billing/payments?q=ZZ-R-');
    check('newest first', $r['data'][0]['paidDate'] >= $r['data'][1]['paidDate']);
} finally {
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity = 'billing' AND created_at >= " . $pdo->quote($started));
}
echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
