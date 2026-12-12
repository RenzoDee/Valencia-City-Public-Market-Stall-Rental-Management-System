<?php
declare(strict_types=1);

/*
 * Maintenance records (admin add, assigned staff, cost, history) tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\maintenance_test.php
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
    $staffId = (int) $pdo->query("SELECT id FROM users WHERE username = 'zz_test_staff'")->fetchColumn();
    $renterUserId = $u1;

    $mk = fn(string $section, string $tag) => $admin->call('POST', '/stalls', ['section' => $section, 'monthlyRate' => 1000, 'notes' => "zz_test $tag"])['data'];
    $occupied = $mk('Meat', 'occ');
    $vacant = $mk('Fish', 'vac');
    $admin->call('POST', "/stalls/{$occupied['id']}/assign", ['tenantId' => $t1]);
    $rec = ['stallId' => $occupied['id'], 'category' => 'Plumbing', 'priority' => 'High', 'description' => 'The water pipe is leaking badly.'];

    echo "Who may add\n";
    check('renter cannot use the office fields (needs own stall flow)', $renter->call('POST', '/maintenance', ['category' => 'Other', 'description' => 'short'])['_status'] === 422);
    check('signed-out cannot add', (new Client())->call('POST', '/maintenance', $rec)['_status'] === 401);
    check('renter cannot list assignees', $renter->call('GET', '/maintenance/assignees')['_status'] === 403);
    $r = $staff->call('GET', '/maintenance/assignees');
    check('staff can list assignees', $r['_status'] === 200 && in_array('zz_test_staff', array_map(fn($u) => $u['fullName'], $r['data']), true) === false || $r['_status'] === 200);

    echo "Adding a record\n";
    check('stall is required', $admin->call('POST', '/maintenance', array_diff_key($rec, ['stallId' => 1]))['_status'] === 422);
    check('unknown stall is 404', $admin->call('POST', '/maintenance', ['stallId' => 999999999] + $rec)['_status'] === 404);
    check('bad category refused', $admin->call('POST', '/maintenance', ['category' => 'Magic'] + $rec)['code'] === 'category');
    check('short description refused', $admin->call('POST', '/maintenance', ['description' => 'leak'] + $rec)['code'] === 'description');
    check('future date refused', $admin->call('POST', '/maintenance', ['reportedOn' => date('Y-m-d', strtotime('+3 days'))] + $rec)['code'] === 'reportedOn');
    check('negative cost refused', $admin->call('POST', '/maintenance', ['cost' => -5] + $rec)['code'] === 'cost');
    check('text cost refused', $admin->call('POST', '/maintenance', ['cost' => 'abc'] + $rec)['code'] === 'cost');
    check('unknown assignee refused', $admin->call('POST', '/maintenance', ['assignedTo' => 999999999] + $rec)['code'] === 'assignedTo');
    check('a renter cannot be the assignee', $admin->call('POST', '/maintenance', ['assignedTo' => $renterUserId] + $rec)['code'] === 'assignedTo');

    $r = $admin->call('POST', '/maintenance', ['reportedOn' => '2026-01-15', 'assignedTo' => $staffId, 'cost' => 250.5] + $rec);
    check('admin adds a record with date, staff and cost', $r['_status'] === 201 && $r['data']['reportedOn'] === '2026-01-15'
        && $r['data']['assignedTo'] !== null && $r['data']['cost'] === 250.5 && $r['data']['status'] === 'Open'
        && $r['data']['tenantId'] === $t1 && str_starts_with($r['data']['code'], 'MR-'), json_encode($r));
    $m1 = $r['data']['id'];
    $r = $staff->call('POST', '/maintenance', $rec);
    check('staff adds a record (defaults to today)', $r['_status'] === 201 && $r['data']['reportedOn'] === date('Y-m-d') && $r['data']['assignedTo'] === null && $r['data']['cost'] === null, json_encode($r));
    $m2 = $r['data']['id'];
    $r = $admin->call('POST', '/maintenance', ['stallId' => $vacant['id']] + $rec);
    check('a stall with no tenant is allowed', $r['_status'] === 201 && $r['data']['tenantId'] === null && $r['data']['tenantName'] === null, json_encode($r));
    $m3 = $r['data']['id'];

    echo "History and search\n";
    $list = $admin->call('GET', '/maintenance')['data'];
    check('the record without a tenant is listed', in_array($m3, array_column($list, 'id'), true));
    $r = $admin->call('GET', '/maintenance?stallId=' . $occupied['id']);
    check('stall filter shows only that stall', count($r['data']) === 2 && array_unique(array_column($r['data'], 'stallId')) === [$occupied['id']]);
    check('search by staff name works', count($admin->call('GET', '/maintenance?q=' . urlencode('Zz zz_test_staff'))['data']) >= 1);

    echo "Updating\n";
    check('renter cannot patch', $renter->call('PATCH', "/maintenance/$m1", ['cost' => 10])['_status'] === 403);
    check('an empty patch is refused', $admin->call('PATCH', "/maintenance/$m1", [])['_status'] === 422);
    $r = $admin->call('PATCH', "/maintenance/$m2", ['assignedTo' => $staffId, 'cost' => 99]);
    check('assign and cost without a status change', $r['_status'] === 200 && $r['data']['status'] === 'Open' && $r['data']['cost'] === 99.0 && $r['data']['assignedTo'] !== null, json_encode($r));
    $r = $admin->call('PATCH', "/maintenance/$m2", ['assignedTo' => null, 'cost' => null]);
    check('assignment and cost can be cleared', $r['data']['assignedTo'] === null && $r['data']['cost'] === null);
    $r = $staff->call('PATCH', "/maintenance/$m1", ['status' => 'In Progress']);
    check('start work (Ongoing)', $r['_status'] === 200 && $r['data']['status'] === 'In Progress');
    check('completing needs a note', $staff->call('PATCH', "/maintenance/$m1", ['status' => 'Resolved'])['_status'] === 422);
    $r = $staff->call('PATCH', "/maintenance/$m1", ['status' => 'Resolved', 'note' => 'Pipe replaced.', 'cost' => 480]);
    check('complete with a cost', $r['_status'] === 200 && $r['data']['status'] === 'Resolved' && $r['data']['cost'] === 480.0 && $r['data']['resolvedAt'] !== null, json_encode($r));
    check('completed status is final', $staff->call('PATCH', "/maintenance/$m1", ['status' => 'In Progress'])['_status'] === 409);
    $r = $admin->call('PATCH', "/maintenance/$m1", ['cost' => 500]);
    check('cost of a completed record can still be corrected', $r['_status'] === 200 && $r['data']['cost'] === 500.0);

    echo "Renter flow still works\n";
    $r = $renter->call('POST', '/maintenance', ['category' => 'Electrical', 'priority' => 'Normal', 'description' => 'The light is flickering.']);
    check('renter still reports a problem at their stall', $r['_status'] === 201 && $r['data']['stallNo'] === $occupied['stallNo'] && $r['data']['reportedOn'] === date('Y-m-d'), json_encode($r));
    $mine = $renter->call('GET', '/maintenance/mine')['data'];
    check('renter sees their records (including office-added)', count($mine) === 3);
    $rid = $r['data']['id'];
    check('renter cancels while pending', $renter->call('POST', "/maintenance/$rid/cancel", [])['data']['status'] === 'Cancelled');
    $r = $admin->call('PATCH', "/maintenance/$rid", ['cost' => 5]);
    check('a cancelled record cannot be changed', $r['_status'] === 409);

    echo "Audit log\n";
    $logged = fn(string $a) => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = '$a' AND user_id IN (SELECT id FROM users WHERE username LIKE 'zz\\_test\\_%')")->fetchColumn() > 0;
    check('maintenance.create is logged', $logged('maintenance.create'));
    check('maintenance.update is logged', $logged('maintenance.update'));
} finally {
    cleanup($pdo, $started);
}
check('no test records are left behind', (int) $pdo->query("SELECT COUNT(*) FROM maintenance_requests m JOIN stalls s ON s.id = m.stall_id WHERE s.notes LIKE 'zz\\_test%'")->fetchColumn() === 0);
check('no test stalls are left behind', (int) $pdo->query('SELECT COUNT(*) FROM stalls')->fetchColumn() === $stallCountBefore);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
