<?php
declare(strict_types=1);

/*
 * B6 dashboard and import tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\dashboard_test.php
 * Creates throwaway accounts (usernames start with zz_test_) and removes them at the end.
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
        $tenantStatus = $status === 'Active' ? 'Active' : 'Inactive';
        $pdo->prepare('INSERT INTO tenants (user_id, full_name, status) VALUES (?, ?, ?)')->execute([$id, "Zz $username", $tenantStatus]);
    }
    return $id;
}

function cleanup(PDO $pdo, ?string $since = null): void
{
    $ids = "(SELECT id FROM users WHERE username LIKE 'zz\\_test\\_%')";
    $tenants = "(SELECT id FROM tenants WHERE full_name LIKE 'Zz %' OR user_id IN $ids)";
    $pdo->exec("DELETE FROM billing WHERE tenant_id IN $tenants OR recorded_by IN $ids");
    $pdo->exec("DELETE FROM contracts WHERE tenant_id IN $tenants OR created_by IN $ids OR stall_id IN (SELECT id FROM stalls WHERE notes LIKE 'zz\\_test%' OR stall_no LIKE 'ZZ-%')");
    $pdo->exec("DELETE FROM stalls WHERE notes LIKE 'zz\\_test%' OR stall_no LIKE 'ZZ-%'");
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
make_user($pdo, 'zz_test_pending', 'renter', 'Pending', $pw, true);
$tid = fn(int $uid): int => (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $uid")->fetchColumn();
$t1 = $tid($u1);
$t2 = $tid($u2);
$cnt = fn(string $t) => (int) $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
$before = [$cnt('stalls'), $cnt('contracts'), $cnt('billing')];

try {
    $admin = new Client();
    $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client();
    $staff->login('zz_test_staff', $pw, 'staff');
    $renter = new Client();
    $renter->login('zz_test_renter', $pw, 'renter');
    $out = new Client();

    echo "Who may call what\n";
    check('signed-out dashboard is 401', $out->call('GET', '/dashboard/admin')['_status'] === 401);
    check('renter admin dashboard is 403', $renter->call('GET', '/dashboard/admin')['_status'] === 403);
    check('staff admin dashboard is 403', $staff->call('GET', '/dashboard/admin')['_status'] === 403);
    check('renter staff dashboard is 403', $renter->call('GET', '/dashboard/staff')['_status'] === 403);
    check('staff staff dashboard is 200', $staff->call('GET', '/dashboard/staff')['_status'] === 200);
    check('admin admin dashboard is 200', $admin->call('GET', '/dashboard/admin')['_status'] === 200);
    foreach (['staff' => $staff, 'renter' => $renter, 'signed-out' => $out] as $who => $c) {
        check("$who cannot import", in_array($c->call('POST', '/import', [])['_status'], [401, 403], true));
    }

    echo "Dashboard numbers\n";
    $a0 = $admin->call('GET', '/dashboard/admin')['data'];
    $s0 = $staff->call('GET', '/dashboard/staff')['data'];
    $stalls = [];
    foreach ([['Meat', 'zz_test 1'], ['Fish', 'zz_test 2'], ['Rice', 'zz_test 3']] as [$sec, $n]) {
        $stalls[] = $admin->call('POST', '/stalls', ['section' => $sec, 'monthlyRate' => 1000, 'notes' => $n])['data'];
    }
    $admin->call('POST', "/stalls/{$stalls[0]['id']}/assign", ['tenantId' => $t1]);
    $admin->call('POST', "/stalls/{$stalls[1]['id']}/assign", ['tenantId' => $t2]);
    $admin->call('PATCH', "/stalls/{$stalls[2]['id']}", ['status' => 'Maintenance']);
    $ins = $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount, status, paid_date) VALUES (?, 'X', ?, ?, ?, ?, ?)");
    $today = date('Y-m-d');
    $ins->execute([$t1, '2026-10', '2026-10-01', 1500, 'Paid', $today]);     // paid today
    $ins->execute([$t1, '2026-11', '2026-11-01', 1500, 'Unpaid', null]);      // overdue
    $ins->execute([$t2, '2099-01', '2099-01-01', 400, 'Unpaid', null]);       // pending (future)
    $ins->execute([$t2, '2026-09', '2026-09-01', 300, 'Paid', '2026-09-03']); // an old payment
    $a = $admin->call('GET', '/dashboard/admin')['data'];
    $d = fn(string $k) => $a[$k] - $a0[$k];
    check('three stalls were added', $d('totalStalls') === 3);
    check('two are occupied', $d('occupiedStalls') === 2);
    check('vacant count ignores Maintenance and Occupied', $d('vacantStalls') === 0);
    $approvedTenants = (int) $pdo->query("SELECT COUNT(*) FROM tenants t JOIN users u ON u.id = t.user_id WHERE u.status <> 'Pending'")->fetchColumn()
        + (int) $pdo->query('SELECT COUNT(*) FROM tenants WHERE user_id IS NULL')->fetchColumn();
    check('the tenant total counts approved tenants only, not waiting sign-ups', $a['totalTenants'] === $approvedTenants && $a['totalTenants'] < $cnt('tenants'), "total={$a['totalTenants']} approved=$approvedTenants all={$cnt('tenants')}");
    $pendingUser = (int) $pdo->query("SELECT id FROM users WHERE username = 'zz_test_pending'")->fetchColumn();
    $pendingTenant = $tid($pendingUser);
    $names = fn(array $r) => array_column($r['data'] ?? [], 'fullName');
    check('a waiting sign-up is not in the tenant list (admin)', !in_array('Zz zz_test_pending', $names($admin->call('GET', '/tenants')), true));
    check('a waiting sign-up is not in the tenant list (staff)', !in_array('Zz zz_test_pending', $names($staff->call('GET', '/tenants')), true));
    check('a waiting sign-up is not found by id', $admin->call('GET', "/tenants/$pendingTenant")['_status'] === 404);
    check('a waiting sign-up cannot be billed', $admin->call('POST', '/billing', ['tenantId' => $pendingTenant, 'period' => '2026-01', 'amount' => 100])['_status'] === 404);
    check('approved tenants are still listed', in_array('Zz zz_test_renter', $names($admin->call('GET', '/tenants')), true));
    $admin->call('PATCH', "/users/$pendingUser", ['status' => 'Active']);
    check('once approved the renter appears as a tenant', in_array('Zz zz_test_pending', $names($admin->call('GET', '/tenants')), true));
    check('and the total goes up by one', $admin->call('GET', '/dashboard/admin')['data']['totalTenants'] === $approvedTenants + 1);
    $admin->call('PATCH', "/users/$pendingUser", ['status' => 'Pending']);
    check('system users count staff and renters, not admin', $a['systemUsers'] >= 4);
    check('pending approvals count waiting accounts', $a['pendingApprovals'] >= 1);
    check('outstanding adds the unpaid bills', abs($d('outstandingAmount') - 1900.0) < 0.001);
    check('one bill is overdue and one still on time', $d('overdueTenants') === 1 && $d('pendingPayments') === 1);
    check('payments today counts the one paid today', $d('paymentsToday') === 1 && abs($d('collectionsToday') - 1500.0) < 0.001);
    $thisMonthExtra = 1500.0;
    check('revenue this month includes today\'s payment', $d('revenueThisMonth') >= $thisMonthExtra - 0.001);
    check('recent payments are newest first, five at most', count($a['recentPayments']) <= 5 && ($a['recentPayments'][0]['paidDate'] ?? '') >= ($a['recentPayments'][1]['paidDate'] ?? ''));
    check('recent payments carry the tenant name and month', isset($a['recentPayments'][0]['tenantName'], $a['recentPayments'][0]['period']));
    $s = $staff->call('GET', '/dashboard/staff')['data'];
    check('staff sees today\'s payments and collection', $s['paymentsToday'] - $s0['paymentsToday'] === 1 && abs(($s['collectionsToday'] - $s0['collectionsToday']) - 1500.0) < 0.001);
    check('staff sees pending, overdue and outstanding', $s['pendingPayments'] - $s0['pendingPayments'] === 1 && $s['overdueBills'] - $s0['overdueBills'] === 1 && abs(($s['outstandingAmount'] - $s0['outstandingAmount']) - 1900.0) < 0.001);
    check('staff sees active tenants', $s['activeTenants'] >= 2);

    echo "Import\n";
    $u3 = make_user($pdo, 'zz_test_renter3', 'renter', 'Active', $pw, true);
    $t3 = $tid($u3);
    $payload = [
        'stalls' => [
            ['stallNo' => 'ZZ-001', 'section' => 'Meat', 'monthlyRate' => 1200, 'tenantName' => 'Zz zz_test_renter3'],
            ['stallNo' => 'ZZ-002', 'section' => 'Fish', 'monthlyRate' => 800, 'tenantName' => 'Nobody Here'],
            ['stallNo' => 'ZZ-003', 'section' => 'Candy', 'monthlyRate' => 800],
            ['stallNo' => 'ZZ-004', 'section' => 'Rice', 'monthlyRate' => 500],
            ['stallNo' => $stalls[0]['stallNo'], 'section' => 'Meat', 'monthlyRate' => 1],
        ],
        'contracts' => [
            ['stallNo' => 'ZZ-001', 'tenantName' => 'Zz zz_test_renter3', 'monthlyRent' => 1200, 'startDate' => '2025-01-01', 'endDate' => '2026-01-01'],
            ['stallNo' => 'ZZ-001', 'tenantName' => 'Zz zz_test_renter3', 'monthlyRent' => 1200, 'startDate' => '2025-06-01', 'endDate' => '2026-06-01'],
            ['stallNo' => 'ZZ-004', 'tenantName' => 'Zz x', 'monthlyRent' => 500, 'startDate' => '2025-01-01', 'endDate' => '2026-01-01'],
            ['stallNo' => 'ZZ-001', 'monthlyRent' => 5, 'startDate' => '2025-13-01', 'endDate' => '2026-01-01'],
        ],
        'billing' => [
            ['tenantName' => 'zz zz_test_renter3', 'stallNo' => 'ZZ-001', 'period' => '2025-03', 'amount' => 1200, 'status' => 'Paid', 'paidDate' => '2025-03-04'],
            ['tenantName' => 'Zz zz_test_renter3', 'period' => '2025-04', 'amount' => 1200, 'status' => 'Unpaid'],
            ['tenantName' => 'Zz zz_test_renter3', 'period' => '2025-03', 'amount' => 1200, 'status' => 'Paid'],
            ['tenantName' => 'Ghost', 'period' => '2025-03', 'amount' => 10],
            ['tenantName' => 'Zz zz_test_renter3', 'period' => 'nope', 'amount' => 10],
            ['tenantName' => 'Zz zz_test_renter3', 'period' => '2025-05', 'amount' => -4],
        ],
    ];
    $r = $admin->call('POST', '/import', ['dryRun' => true] + $payload);
    check('a dry run answers 200 and says dryRun', $r['_status'] === 200 && $r['data']['dryRun'] === true);
    check('the dry run counts what would be created', $r['data']['created'] === ['stalls' => 3, 'contracts' => 1, 'billing' => 2]);
    check('the dry run counts what would be skipped', $r['data']['skipped']['stalls'] === 1 && $r['data']['skipped']['billing'] === 1);
    check('problems are listed in words', count($r['data']['problems']) >= 5);
    check('a dry run changes nothing', [$cnt('stalls'), $cnt('contracts'), $cnt('billing')] === [$before[0] + 3, $before[1], $before[2] + 4]);
    $r = $admin->call('POST', '/import', $payload);
    check('the real run creates the same numbers', $r['data']['dryRun'] === false && $r['data']['created'] === ['stalls' => 3, 'contracts' => 1, 'billing' => 2]);
    check('the matched stall is occupied by its tenant', $pdo->query("SELECT status FROM stalls WHERE stall_no = 'ZZ-001'")->fetchColumn() === 'Occupied');
    check('an unmatched tenant leaves the stall vacant', $pdo->query("SELECT status FROM stalls WHERE stall_no = 'ZZ-002'")->fetchColumn() === 'Vacant');
    check('the imported contract is linked to the stall tenant', (int) $pdo->query("SELECT COUNT(*) FROM contracts c JOIN stalls s ON s.id = c.stall_id WHERE s.stall_no = 'ZZ-001' AND c.start_date = '2025-01-01'")->fetchColumn() === 1);
    check('imported bills link to that contract', (int) $pdo->query("SELECT COUNT(*) FROM billing WHERE period = '2025-03' AND contract_id IS NOT NULL AND stall_no = 'ZZ-001'")->fetchColumn() === 1);
    $r = $admin->call('POST', '/import', $payload);
    check('running it again creates nothing', $r['data']['created'] === ['stalls' => 0, 'contracts' => 0, 'billing' => 0]);
    check('a bad list is refused', $admin->call('POST', '/import', ['stalls' => 'x'])['_status'] === 422);
    check('an empty import is fine', $admin->call('POST', '/import', [])['_status'] === 200);

    echo "Import hardening (MED-06)\n";
    $r = $admin->call('POST', '/import', [
        'stalls' => [
            ['stallNo' => 'ZZ-005', 'section' => 'Fish', 'monthlyRate' => 700, 'tenantName' => 'Zz zz_test_pending'],
        ],
    ]);
    $zz5 = $pdo->query("SELECT status, tenant_id FROM stalls WHERE stall_no = 'ZZ-005'")->fetch();
    $zz5Problems = implode(' | ', $r['data']['problems'] ?? []);
    check('inactive tenant stall import adds stall Vacant with inactive problem',
        $r['_status'] === 200
        && ($r['data']['created']['stalls'] ?? 0) === 1
        && $zz5 && $zz5['status'] === 'Vacant' && $zz5['tenant_id'] === null
        && stripos($zz5Problems, 'inactive') !== false,
        json_encode(['res' => $r, 'row' => $zz5]));

    $r = $admin->call('POST', '/import', [
        'billing' => [
            ['tenantName' => 'Zz zz_test_renter3', 'stallNo' => 'ZZ-001', 'period' => '2025-02', 'dueDate' => '2025-02-31', 'amount' => 1200, 'status' => 'Paid', 'paidDate' => '2025-02-31'],
        ],
    ]);
    $febBill = $pdo->query("SELECT due_date, paid_date FROM billing WHERE tenant_id = $t3 AND period = '2025-02'")->fetch();
    check('impossible billing dates fall back safely to valid calendar dates (2025-02-01)',
        $r['_status'] === 200
        && ($r['data']['created']['billing'] ?? 0) === 1
        && $febBill && $febBill['due_date'] === '2025-02-01' && $febBill['paid_date'] === '2025-02-01',
        json_encode(['res' => $r, 'row' => $febBill]));

    $r = $admin->call('POST', '/import', [
        'stalls'    => [['stallNo' => 'ZZ-006', 'section' => 'Meat', 'monthlyRate' => 0]],
        'contracts' => [['stallNo' => 'ZZ-001', 'tenantName' => 'Zz zz_test_renter3', 'monthlyRent' => 0, 'startDate' => '2027-01-01', 'endDate' => '2027-12-31']],
        'billing'   => [['tenantName' => 'Zz zz_test_renter3', 'period' => '2025-06', 'amount' => 0]],
    ]);
    check('zero-amount stall, contract and billing rows are rejected into problems with 0 created',
        $r['_status'] === 200
        && ($r['data']['created'] ?? null) === ['stalls' => 0, 'contracts' => 0, 'billing' => 0]
        && count($r['data']['problems'] ?? []) === 3,
        json_encode($r));

    echo "Audit log\n";
    $n = (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'import.run' AND created_at >= " . $pdo->quote($started))->fetchColumn();
    check('only real runs are logged', $n >= 1);
} finally {
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity IN ('stall', 'user', 'contract', 'billing', 'import') AND created_at >= " . $pdo->quote($started));
}
check('nothing is left behind', [$cnt('stalls'), $cnt('contracts'), $cnt('billing')] === $before);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
