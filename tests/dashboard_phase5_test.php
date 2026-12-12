<?php
declare(strict_types=1);
/* Phase 5: dashboard figures and stall location. Run: C:\xampp\php\php.exe tests\dashboard_phase5_test.php */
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
make_user($pdo, 'zz_test_staff', 'staff', 'Active', $pw);
$u1 = make_user($pdo, 'zz_test_renter', 'renter', 'Active', $pw, true);
$t1 = (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $u1")->fetchColumn();
try {
    $admin = new Client(); $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client(); $staff->login('zz_test_staff', $pw, 'staff');

    echo "Stall location\n";
    $s = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 1000, 'notes' => 'zz_test loc', 'location' => 'Ground floor, north row']);
        check('create stores location', $s['_status'] === 201 && $s['data']['location'] === 'Ground floor, north row');
    $id = $s['data']['id'];
    $r = $admin->call('PATCH', "/stalls/$id", ['location' => 'Second floor']);
    check('edit changes location', $r['data']['location'] === 'Second floor');
    $r = $admin->call('PATCH', "/stalls/$id", ['monthlyRate' => 1100]);
    check('other edits keep location', $r['data']['location'] === 'Second floor');
    $r = $admin->call('GET', '/stalls?q=Second+floor');
    check('search finds by location', count(array_filter($r['data'], fn($x) => $x['id'] === $id)) === 1);
    $r = $admin->call('PATCH', "/stalls/$id", ['location' => '']);
    check('empty location clears it', $r['data']['location'] === null);
    $r = $admin->call('POST', '/stalls', ['section' => 'Fish', 'monthlyRate' => 10, 'notes' => 'zz_test loc2', 'location' => str_repeat('x', 121)]);
    check('too-long location is 422', $r['_status'] === 422);

    echo "Dashboard\n";
    $before = $admin->call('GET', '/dashboard/admin')['data'];
    foreach (['availableStalls', 'pendingApplications', 'unpaidBills', 'unpaidAmount', 'overdueAmount', 'monthCollected', 'revenueByMonth', 'recentActivities'] as $k) {
        check("has $k", array_key_exists($k, $before));
    }
    check('chart has 12 months ending this month', count($before['revenueByMonth']) === 12 && $before['revenueByMonth'][11]['period'] === date('Y-m'));
    check('available equals vacant', $before['availableStalls'] === $before['vacantStalls']);

    $nb = $admin->call('POST', '/billing', ['tenantId' => $t1, 'period' => '2031-01', 'amount' => 700])['data'];
    $admin->call('POST', "/billing/{$nb['id']}/pay", ['paidDate' => date('Y-m-d'), 'orNumber' => 'ZZ-D-1']);
    $admin->call('POST', '/billing', ['tenantId' => $t1, 'period' => '2031-02', 'amount' => 300]);
    $after = $admin->call('GET', '/dashboard/admin')['data'];
    check('month collected rises by the payment', abs($after['monthCollected'] - $before['monthCollected'] - 700) < 0.01);
    check('this month in chart rises too', abs($after['revenueByMonth'][11]['amount'] - $before['revenueByMonth'][11]['amount'] - 700) < 0.01);
    check('unpaid bills +1', $after['unpaidBills'] === $before['unpaidBills'] + 1);
    check('unpaid amount +300', abs($after['unpaidAmount'] - $before['unpaidAmount'] - 300) < 0.01);
    check('activity feed names the payment', count(array_filter($after['recentActivities'], fn($a) => str_contains($a['text'], 'recorded a payment') && str_contains($a['text'], 'Zz zz_test_renter'))) >= 1);
    check('feed never lists logins', count(array_filter($after['recentActivities'], fn($a) => str_starts_with($a['action'], 'login'))) === 0);

    $pdo->prepare("INSERT INTO applications (tenant_id, stall_id, status) SELECT ?, id, 'Pending' FROM stalls LIMIT 1")->execute([$t1]);
    $appId = (int) $pdo->lastInsertId();
    $w = $admin->call('GET', '/dashboard/admin')['data'];
    check('pending applications +1', $w['pendingApplications'] === $after['pendingApplications'] + 1);
    $pdo->prepare('DELETE FROM applications WHERE id = ?')->execute([$appId]);

    check('staff cannot read admin dashboard', $staff->call('GET', '/dashboard/admin')['_status'] === 403);
} finally {
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity IN ('stall','billing') AND created_at >= " . $pdo->quote($started));
}
echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
