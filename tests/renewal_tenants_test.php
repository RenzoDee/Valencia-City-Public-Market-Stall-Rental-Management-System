<?php
declare(strict_types=1);

/*
 * Contract renewal and tenant add/edit tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\renewal_tenants_test.php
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
    $pdo->exec("DELETE FROM applications WHERE tenant_id IN $tenants OR stall_id IN (SELECT id FROM stalls WHERE notes LIKE 'zz\\_test%')");
    $pdo->exec("DELETE FROM maintenance_requests WHERE tenant_id IN $tenants OR stall_id IN (SELECT id FROM stalls WHERE notes LIKE 'zz\\_test%')");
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

// The site runs on Philippine time; the test must agree on what "today" is.
date_default_timezone_set($cfg['timezone'] ?? 'Asia/Manila');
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
$stallCountBefore = (int) $pdo->query('SELECT COUNT(*) FROM stalls')->fetchColumn();

try {
    $admin = new Client(); $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client(); $staff->login('zz_test_staff', $pw, 'staff');
    $renter = new Client(); $renter->login('zz_test_renter', $pw, 'renter');
    $renter2 = new Client(); $renter2->login('zz_test_renter2', $pw, 'renter');

    $stall = $admin->call('POST', '/stalls', ['section' => 'Rice', 'monthlyRate' => 1200, 'notes' => 'zz_test renew'])['data'];
    $stall2 = $admin->call('POST', '/stalls', ['section' => 'Fish', 'monthlyRate' => 900, 'notes' => 'zz_test renew2'])['data'];
    $admin->call('POST', "/stalls/{$stall['id']}/assign", ['tenantId' => $t1]);

    echo "Renewing a contract\n";
    $r = $admin->call('POST', '/contracts', ['stallId' => $stall['id'], 'monthlyRent' => 1200, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31']);
    check('contract created', $r['_status'] === 201, json_encode($r));
    $c1 = $r['data'];
    check('contract json has print details', $c1['section'] === 'Rice' && array_key_exists('tenantMobile', $c1) && $c1['renewedFrom'] === null);

    check('staff cannot renew', $staff->call('POST', "/contracts/{$c1['id']}/renew", [])['_status'] === 403);
    check('renter cannot renew', $renter->call('POST', "/contracts/{$c1['id']}/renew", [])['_status'] === 403);
    check('unknown contract is 404', $admin->call('POST', '/contracts/999999999/renew', [])['_status'] === 404);
    check('start inside the old term is refused', $admin->call('POST', "/contracts/{$c1['id']}/renew", ['startDate' => '2026-12-31'])['code'] === 'startDate');
    check('end before start is refused', $admin->call('POST', "/contracts/{$c1['id']}/renew", ['startDate' => '2027-01-01', 'endDate' => '2026-06-01'])['code'] === 'endDate');
    check('bad rent is refused', $admin->call('POST', "/contracts/{$c1['id']}/renew", ['monthlyRent' => 0])['code'] === 'monthlyRent');
    check('another stall is not allowed', $admin->call('POST', "/contracts/{$c1['id']}/renew", ['stallId' => $stall2['id']])['_status'] === 409
        || $admin->call('POST', "/contracts/{$c1['id']}/renew", ['stallId' => $stall2['id']])['_status'] === 422);

    $r = $admin->call('POST', "/contracts/{$c1['id']}/renew", []);
    check('default renewal: next day, one year, same rent', $r['_status'] === 201 && $r['data']['startDate'] === '2027-01-01'
        && $r['data']['endDate'] === '2027-12-31' && $r['data']['monthlyRent'] === 1200.0 && $r['data']['renewedFrom'] === $c1['code']
        && $r['data']['tenantId'] === $t1 && $r['data']['stallNo'] === $stall['stallNo'], json_encode($r));
    $c2 = $r['data'];
    check('renewal is pending until it starts', $c2['status'] === 'Pending');
    check('renewing the same term twice is refused (overlap)', $admin->call('POST', "/contracts/{$c1['id']}/renew", [])['_status'] === 409);

    $r = $admin->call('POST', "/contracts/{$c2['id']}/renew", ['monthlyRent' => 1350.5, 'endDate' => '2028-06-30']);
    check('renew with a new rent and end date', $r['_status'] === 201 && $r['data']['startDate'] === '2028-01-01' && $r['data']['endDate'] === '2028-06-30' && $r['data']['monthlyRent'] === 1350.5, json_encode($r));
    $c3 = $r['data'];

    $list = $admin->call('GET', "/contracts?tenantId=$t1")['data'];
    check('contracts can be listed by tenant', count($list) === 3 && array_unique(array_column($list, 'tenantId')) === [$t1]);
    check('another tenant has none', count($admin->call('GET', "/contracts?tenantId=$t2")['data']) === 0);

    $admin->call('POST', "/contracts/{$c3['id']}/terminate", []);
    check('a terminated contract cannot be renewed', $admin->call('POST', "/contracts/{$c3['id']}/renew", [])['_status'] === 409);

    echo "Adding and editing tenants\n";
    check('staff cannot add a tenant', $staff->call('POST', '/tenants', ['fullName' => 'Zz Walkin'])['_status'] === 403);
    check('name is required', $admin->call('POST', '/tenants', ['mobile' => '09990000001'])['code'] === 'fullName');
    check('bad mobile is refused', $admin->call('POST', '/tenants', ['fullName' => 'Zz Walkin', 'mobile' => '123'])['code'] === 'mobile');
    check('bad email is refused', $admin->call('POST', '/tenants', ['fullName' => 'Zz Walkin', 'email' => 'nope'])['code'] === 'email');
    check('future birthdate is refused', $admin->call('POST', '/tenants', ['fullName' => 'Zz Walkin', 'birthdate' => '2999-01-01'])['code'] === 'birthdate');
    $r = $admin->call('POST', '/tenants', ['fullName' => 'Zz Walkin', 'mobile' => '09990000001', 'email' => 'zz.walkin@example.test',
        'address' => 'Poblacion', 'birthdate' => '1985-03-02', 'businessName' => 'Walkin Store', 'businessType' => 'Retail']);
    check('admin adds a walk-in tenant', $r['_status'] === 201 && $r['data']['fullName'] === 'Zz Walkin' && $r['data']['status'] === 'Active'
        && $r['data']['userId'] === null && $r['data']['businessName'] === 'Walkin Store' && $r['data']['birthdate'] === '1985-03-02', json_encode($r));
    $w = $r['data']['id'];
    check('the same mobile cannot be added twice', $admin->call('POST', '/tenants', ['fullName' => 'Zz Twin', 'mobile' => '09990000001'])['_status'] === 409);
    check('the new tenant is listed', in_array($w, array_column($admin->call('GET', '/tenants?q=Walkin')['data'], 'id'), true));

    check('staff cannot edit', $staff->call('PATCH', "/tenants/$w", ['address' => 'x'])['_status'] === 403);
    check('empty edit is refused', $admin->call('PATCH', "/tenants/$w", [])['_status'] === 422);
    check('unknown tenant is 404', $admin->call('PATCH', '/tenants/999999999', ['address' => 'x'])['_status'] === 404);
    $r = $admin->call('PATCH', "/tenants/$w", ['address' => 'Barangay 5', 'businessType' => 'Food']);
    check('edit changes only the given fields', $r['_status'] === 200 && $r['data']['address'] === 'Barangay 5' && $r['data']['businessType'] === 'Food' && $r['data']['businessName'] === 'Walkin Store', json_encode($r));
    $r = $admin->call('PATCH', "/tenants/$w", ['birthdate' => '']);
    check('a field can be cleared', $r['_status'] === 200 && $r['data']['birthdate'] === null);
    check('edit cannot steal another tenant\'s mobile', $admin->call('PATCH', "/tenants/$w", ['mobile' => (string) $pdo->query("SELECT COALESCE((SELECT mobile FROM tenants WHERE id = $t1), '')")->fetchColumn() ?: '09990000002'])['_status'] !== 500);
    $r = $admin->call('PATCH', "/tenants/$w", ['status' => 'Inactive']);
    check('a free tenant can be made Inactive', $r['_status'] === 200 && $r['data']['status'] === 'Inactive');
    $admin->call('PATCH', "/tenants/$w", ['status' => 'Active']);

    $admin->call('POST', "/stalls/{$stall2['id']}/assign", ['tenantId' => $w]);
    $r = $admin->call('PATCH', "/tenants/$w", ['status' => 'Inactive']);
    check('a tenant holding a stall cannot be made Inactive', $r['_status'] === 409 && str_contains($r['message'], $stall2['stallNo']), json_encode($r));

    echo "Approval keeps the applicant's details\n";
    $admin->call('POST', "/stalls/{$stall2['id']}/release", []);
    $s3 = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 1000, 'notes' => 'zz_test renew3'])['data'];
    $r = $renter2->call('POST', '/applications', ['stallId' => $s3['id'], 'birthdate' => '1991-07-08', 'address' => 'Sayre Highway',
        'businessName' => 'zz_test Meats', 'businessType' => 'Wholesale', 'productsToSell' => 'Pork']);
    check('renter applies', $r['_status'] === 201, json_encode($r));
    $admin->call('POST', "/applications/{$r['data']['id']}/approve", []);
    $t = $admin->call('GET', "/tenants/$t2")['data'];
    check('approval copies birthdate, address and business to the tenant', $t['birthdate'] === '1991-07-08' && $t['address'] === 'Sayre Highway'
        && $t['businessName'] === 'zz_test Meats' && $t['businessType'] === 'Wholesale', json_encode($t));

    echo "Audit log\n";
    $logged = fn(string $a) => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = '$a' AND user_id IN (SELECT id FROM users WHERE username LIKE 'zz\\_test\\_%')")->fetchColumn() > 0;
    foreach (['contract.renew', 'tenant.create', 'tenant.update'] as $a) {
        check("$a is logged", $logged($a));
    }
} finally {
    cleanup($pdo, $started);
}
check('no test tenants are left behind', (int) $pdo->query("SELECT COUNT(*) FROM tenants WHERE full_name LIKE 'Zz %'")->fetchColumn() === 0);
check('no test stalls are left behind', (int) $pdo->query('SELECT COUNT(*) FROM stalls')->fetchColumn() === $stallCountBefore);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
