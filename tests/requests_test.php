<?php
declare(strict_types=1);

/*
 * B3 stall and tenant tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\requests_test.php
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
    $admin = new Client();
    $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client();
    $staff->login('zz_test_staff', $pw, 'staff');
    $renter = new Client();
    $renter->login('zz_test_renter', $pw, 'renter');
    $renter2 = new Client();
    $renter2->login('zz_test_renter2', $pw, 'renter');
    $out = new Client();

    $mk = fn(string $section, int $rate, string $tag) => $admin->call('POST', '/stalls', ['section' => $section, 'monthlyRate' => $rate, 'notes' => "zz_test $tag"])['data'];
    $s1 = $mk('Meat', 1500, 'a');
    $s2 = $mk('Fish', 900, 'b');
    $s3 = $mk('Rice', 1200, 'c');
    $D = ['birthdate' => '1990-05-04', 'businessName' => 'zz_test Store', 'businessType' => 'Retail', 'productsToSell' => 'Pork and beef'];

    echo "Who may call what\n";
    foreach ([['GET', '/applications'], ['GET', '/maintenance'], ['GET', '/reports/collections'], ['GET', '/reports/overdue'], ['GET', '/reports/occupancy'], ['GET', '/reports/requests']] as [$m, $p]) {
        check("signed-out $m $p is 401", $out->call($m, $p)['_status'] === 401);
        check("renter $m $p is 403", $renter->call($m, $p)['_status'] === 403);
        check("staff $m $p is 200", $staff->call($m, $p)['_status'] === 200);
        check("admin $m $p is 200", $admin->call($m, $p)['_status'] === 200);
    }
    foreach ([['GET', '/stalls/available'], ['GET', '/applications/mine'], ['GET', '/maintenance/mine']] as [$m, $p]) {
        check("staff $m $p is 403", $staff->call($m, $p)['_status'] === 403);
        check("admin $m $p is 403", $admin->call($m, $p)['_status'] === 403);
        check("renter $m $p is 200", $renter->call($m, $p)['_status'] === 200);
    }
    check('staff cannot approve', $staff->call('POST', '/applications/1/approve', [])['_status'] === 403);
    check('renter cannot verify', $renter->call('POST', '/applications/1/verify', [])['_status'] === 403);
    check('renter cannot update maintenance', $renter->call('PATCH', '/maintenance/1', ['status' => 'Resolved'])['_status'] === 403);
    check('renter write without CSRF is refused', $renter->call('POST', '/applications', $D + ['stallId' => $s1['id']], false)['_status'] === 403);

    echo "Available stalls\n";
    $ids = array_column($renter->call('GET', '/stalls/available')['data'], 'id');
    check('vacant stalls are listed', in_array($s1['id'], $ids, true) && in_array($s2['id'], $ids, true));
    $r = $renter->call('GET', '/stalls/available?section=Fish');
    check('section filter works', array_unique(array_column($r['data'], 'section')) === ['Fish']);

    echo "Applying for a stall\n";
    $r = $renter->call('POST', '/applications', []);
    check('a stall must be chosen', $r['_status'] === 422 && $r['code'] === 'stallId');
    $r = $renter->call('POST', '/applications', $D + ['stallId' => 999999999]);
    check('an unknown stall is 404', $r['_status'] === 404);
    $r = $renter->call('POST', '/applications', $D + ['stallId' => $s1['id'], 'message' => str_repeat('x', 501)]);
    check('a 501-character message is refused', $r['_status'] === 422 && $r['code'] === 'message');
    $r = $renter->call('POST', '/applications', $D + ['stallId' => $s1['id'], 'message' => 'I sell fresh pork.']);
    check('a renter can apply (201, Pending)', $r['_status'] === 201 && $r['data']['status'] === 'Pending' && str_starts_with($r['data']['code'], 'APP-'), json_encode($r));
    $a1 = $r['data'];
    $r = $renter->call('POST', '/applications', $D + ['stallId' => $s2['id']]);
    check('a second open application is refused', $r['_status'] === 409 && $r['code'] === 'open_application');
    $r = $renter2->call('POST', '/applications', $D + ['stallId' => $s1['id']]);
    check('another renter can apply for the same stall', $r['_status'] === 201);
    $a2 = $r['data'];
    $mine = $renter->call('GET', '/applications/mine')['data'];
    check('a renter sees only their own applications', count($mine) === 1 && $mine[0]['id'] === $a1['id']);

    echo "Cancelling\n";
    $r = $renter->call('POST', "/applications/{$a2['id']}/cancel", []);
    check("a renter cannot cancel someone else's application (404)", $r['_status'] === 404);
    $r = $renter2->call('POST', "/applications/{$a2['id']}/cancel", []);
    check('a renter can cancel their own', $r['_status'] === 200 && $r['data']['status'] === 'Cancelled');
    $r = $renter2->call('POST', "/applications/{$a2['id']}/cancel", []);
    check('cancelling twice is 409', $r['_status'] === 409 && $r['code'] === 'not_open');
    $r = $renter2->call('POST', '/applications', $D + ['stallId' => $s1['id']]);
    $a2 = $r['data'];
    check('after cancelling, the renter can apply again', $r['_status'] === 201);

    echo "Staff and admin review\n";
    $list = $staff->call('GET', '/applications?status=Pending')['data'];
    check('staff sees pending applications', count(array_filter($list, fn($a) => $a['id'] === $a1['id'])) === 1);
    check('search by tenant works', count($admin->call('GET', '/applications?q=' . urlencode('zz_test_renter2'))['data']) >= 1);
    $r = $staff->call('POST', "/applications/{$a1['id']}/verify", ['note' => 'ID checked']);
    check('staff can verify', $r['_status'] === 200 && $r['data']['status'] === 'Verified' && $r['data']['verifiedBy'] !== null, json_encode($r));
    $r = $staff->call('POST', "/applications/{$a1['id']}/verify", []);
    check('verifying twice is 409', $r['_status'] === 409 && $r['code'] === 'not_pending');
    $r = $staff->call('POST', "/applications/{$a2['id']}/reject", []);
    check('rejecting needs a reason', $r['_status'] === 422 && $r['code'] === 'note');
    $r = $staff->call('POST', "/applications/{$a2['id']}/reject", ['note' => 'Incomplete requirements']);
    check('staff can reject with a reason', $r['_status'] === 200 && $r['data']['status'] === 'Rejected' && $r['data']['reviewNote'] === 'Incomplete requirements');
    $r = $admin->call('POST', "/applications/{$a2['id']}/approve", []);
    check('a rejected application cannot be approved', $r['_status'] === 409 && $r['code'] === 'not_open');

    echo "Approving\n";
    $r = $renter2->call('POST', '/applications', $D + ['stallId' => $s1['id']]);
    $a3 = $r['data'];
    $r = $admin->call('POST', "/applications/{$a1['id']}/approve", ['note' => 'Welcome']);
    check('admin approves (Approved)', $r['_status'] === 200 && $r['data']['status'] === 'Approved', json_encode($r));
    $stall = $pdo->query("SELECT status, tenant_id FROM stalls WHERE id = {$s1['id']}")->fetch();
    check('the stall is now Occupied by the applicant', $stall['status'] === 'Occupied' && (int) $stall['tenant_id'] === $t1);
    $other = $pdo->query("SELECT status, review_note FROM applications WHERE id = {$a3['id']}")->fetch();
    check('a competing application is rejected automatically', $other['status'] === 'Rejected' && $other['review_note'] !== null);
    $r = $admin->call('POST', "/applications/{$a1['id']}/approve", []);
    check('approving twice is 409', $r['_status'] === 409);
    check('the stall is no longer available', !in_array($s1['id'], array_column($renter->call('GET', '/stalls/available')['data'], 'id'), true));
    $r = $renter->call('POST', '/applications', $D + ['stallId' => $s2['id']]);
    check('a renter who has a stall cannot apply', $r['_status'] === 409 && $r['code'] === 'already_assigned');
    $r = $renter2->call('POST', '/applications', $D + ['stallId' => $s1['id']]);
    check('an occupied stall cannot be applied for', $r['_status'] === 409 && $r['code'] === 'unavailable');

    $r = $renter2->call('POST', '/applications', $D + ['stallId' => $s2['id']]);
    $a4 = $r['data'];
    $pdo->exec("UPDATE stalls SET status = 'Maintenance' WHERE id = {$s2['id']}");
    $r = $admin->call('POST', "/applications/{$a4['id']}/approve", []);
    check('approval fails if the stall is no longer vacant', $r['_status'] === 409 && $r['code'] === 'unavailable');
    check('and nothing was changed', $pdo->query("SELECT status FROM applications WHERE id = {$a4['id']}")->fetchColumn() === 'Pending');
    $pdo->exec("UPDATE stalls SET status = 'Vacant' WHERE id = {$s2['id']}");
    $pdo->exec("UPDATE tenants SET status = 'Inactive' WHERE id = $t2");
    $r = $admin->call('POST', "/applications/{$a4['id']}/approve", []);
    check('an inactive applicant cannot be approved', $r['_status'] === 422 && $r['code'] === 'tenant');
    $pdo->exec("UPDATE applications SET status = 'Cancelled' WHERE id = {$a4['id']}");
    $r = $renter2->call('POST', '/applications', $D + ['stallId' => $s3['id']]);
    check('an inactive tenant cannot apply', $r['_status'] === 403 && $r['code'] === 'inactive');
    $pdo->exec("UPDATE tenants SET status = 'Active' WHERE id = $t2");
    $r = $renter2->call('POST', '/applications', $D + ['stallId' => $s2['id']]);
    $a5 = $r['data'];
    $r = $admin->call('POST', "/applications/{$a5['id']}/approve", []);
    check('after reactivating, approval works', $r['_status'] === 200, json_encode($r));

    echo "Maintenance requests\n";
    $pdo->exec("UPDATE stalls SET tenant_id = NULL, status = 'Vacant' WHERE id = {$s2['id']}");
    $r = $renter2->call('POST', '/maintenance', ['category' => 'Plumbing', 'description' => 'The water pipe is leaking badly.']);
    check('a renter with no stall cannot report', $r['_status'] === 409 && $r['code'] === 'no_stall');
    $r = $renter->call('POST', '/maintenance', ['category' => 'Magic', 'description' => 'The water pipe is leaking badly.']);
    check('unknown category is refused', $r['_status'] === 422 && $r['code'] === 'category');
    $r = $renter->call('POST', '/maintenance', ['category' => 'Plumbing', 'priority' => 'Urgent', 'description' => 'The water pipe is leaking badly.']);
    check('unknown priority is refused', $r['_status'] === 422 && $r['code'] === 'priority');
    $r = $renter->call('POST', '/maintenance', ['category' => 'Plumbing', 'description' => 'short']);
    check('a too-short description is refused', $r['_status'] === 422 && $r['code'] === 'description');
    $r = $renter->call('POST', '/maintenance', ['category' => 'Plumbing', 'priority' => 'High', 'description' => 'The water pipe is leaking badly.']);
    check('a renter can report a problem (201, Open)', $r['_status'] === 201 && $r['data']['status'] === 'Open' && str_starts_with($r['data']['code'], 'MR-') && $r['data']['stallNo'] === $s1['stallNo'], json_encode($r));
    $m1 = $r['data'];
    $r = $renter->call('POST', '/maintenance', ['category' => 'Cleaning', 'description' => 'Garbage is piling up near my stall.']);
    $m2 = $r['data'];
    check('a second request is accepted', $r['_status'] === 201 && $m2['priority'] === 'Normal');
    check('a renter sees only their own requests', count($renter->call('GET', '/maintenance/mine')['data']) === 2);
    $r = $renter2->call('POST', "/maintenance/{$m1['id']}/cancel", []);
    check("a renter cannot cancel someone else's request (404)", $r['_status'] === 404);
    $r = $renter->call('POST', "/maintenance/{$m2['id']}/cancel", []);
    check('a renter can cancel an Open request', $r['_status'] === 200 && $r['data']['status'] === 'Cancelled');

    $list = $staff->call('GET', '/maintenance?status=Open')['data'];
    check('staff sees open requests', count(array_filter($list, fn($m) => $m['id'] === $m1['id'])) === 1);
    $r = $staff->call('PATCH', "/maintenance/{$m1['id']}", ['status' => 'Open']);
    check('an invalid target status is refused', $r['_status'] === 422 && $r['code'] === 'status');
    $r = $staff->call('PATCH', "/maintenance/{$m1['id']}", ['status' => 'In Progress', 'note' => 'Plumber is coming tomorrow']);
    check('staff can start work', $r['_status'] === 200 && $r['data']['status'] === 'In Progress' && $r['data']['handledBy'] !== null, json_encode($r));
    $r = $renter->call('POST', "/maintenance/{$m1['id']}/cancel", []);
    check('a renter cannot cancel once work started', $r['_status'] === 409 && $r['code'] === 'not_open');
    $r = $staff->call('PATCH', "/maintenance/{$m1['id']}", ['status' => 'Resolved']);
    check('resolving needs a note', $r['_status'] === 422 && $r['code'] === 'note');
    $r = $staff->call('PATCH', "/maintenance/{$m1['id']}", ['status' => 'Resolved', 'note' => 'Pipe replaced']);
    check('staff can resolve', $r['_status'] === 200 && $r['data']['status'] === 'Resolved' && $r['data']['resolvedAt'] !== null);
    $r = $admin->call('PATCH', "/maintenance/{$m1['id']}", ['status' => 'In Progress']);
    check('a resolved request is final', $r['_status'] === 409 && $r['code'] === 'transition');
    $r = $admin->call('PATCH', "/maintenance/{$m2['id']}", ['status' => 'In Progress']);
    check('a cancelled request is final', $r['_status'] === 409);
    $notes = array_column($renter->call('GET', '/maintenance/mine')['data'], 'staffNote');
    check('the renter sees the staff note', in_array('Pipe replaced', $notes, true));

    echo "Reports\n";
    $today = date('Y-m-d');
    $period = date('Y-m');
    $paidOr = 'ZZ-' . substr(bin2hex(random_bytes(4)), 0, 8);
    $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount, status, paid_date, or_number) VALUES (?, ?, ?, ?, 750.00, 'Paid', ?, ?)")
        ->execute([$t1, $s1['stallNo'], $period, "$period-01", $today, $paidOr]);
    $oldPeriod = date('Y-m', strtotime('first day of this month -3 months'));
    $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount, status) VALUES (?, ?, ?, ?, 600.00, 'Unpaid')")
        ->execute([$t1, $s1['stallNo'], $oldPeriod, "$oldPeriod-01"]);

    $r = $staff->call('GET', '/reports/collections');
    $row = array_values(array_filter($r['data']['rows'], fn($x) => $x['orNumber'] === $paidOr))[0] ?? null;
    check("collections lists today's payment", $row !== null && $row['amount'] === 750.0 && $row['tenant'] === 'Zz zz_test_renter');
    check('collections has a summary and columns', count($r['data']['summary']) === 3 && count($r['data']['columns']) === 7);
    $total = array_sum(array_column($r['data']['rows'], 'amount'));
    check('collections total equals the sum of its rows', abs($r['data']['summary'][1]['value'] - $total) < 0.005);
    $r = $staff->call('GET', "/reports/collections?from=$today&to=$today");
    check('a one-day range works', $r['_status'] === 200 && count($r['data']['rows']) >= 1);
    $r = $staff->call('GET', '/reports/collections?from=2026-12-31&to=2026-01-01');
    check('an inverted range is refused', $r['_status'] === 422 && $r['code'] === 'to');
    $r = $staff->call('GET', '/reports/collections?from=2020-01-01&to=2026-01-01');
    check('a range over a year is refused', $r['_status'] === 422);
    $r = $staff->call('GET', '/reports/collections?from=abc');
    check('a bad date is refused', $r['_status'] === 422 && $r['code'] === 'from');

    $r = $admin->call('GET', '/reports/overdue');
    $row = array_values(array_filter($r['data']['rows'], fn($x) => $x['period'] === $oldPeriod && $x['tenant'] === 'Zz zz_test_renter'))[0] ?? null;
    check('overdue lists the old unpaid bill', $row !== null && $row['amount'] === 600.0 && $row['daysLate'] > 30, json_encode($row));
    check('overdue leaves the paid bill out', count(array_filter($r['data']['rows'], fn($x) => $x['period'] === $period && $x['tenant'] === 'Zz zz_test_renter')) === 0);

    $r = $admin->call('GET', '/reports/occupancy');
    $sections = array_column($r['data']['rows'], null, 'section');
    check('occupancy has one row per section', isset($sections['Meat'], $sections['Fish'], $sections['Rice']));
    check('occupancy percent is within 0 to 100', $r['data']['summary'][1]['value'] >= 0 && $r['data']['summary'][1]['value'] <= 100);
    check('occupancy rows add up to the total', array_sum(array_column($r['data']['rows'], 'total')) === $r['data']['summary'][0]['value']);
    check('occupied + vacant + maintenance = stalls in each section', array_reduce($r['data']['rows'], fn($ok, $x) => $ok && $x['occupied'] + $x['vacant'] + $x['maintenance'] === $x['total'], true));

    $r = $admin->call('GET', "/reports/requests?from=$today&to=$today");
    $cnt = fn(string $kind, string $status) => array_values(array_filter($r['data']['rows'], fn($x) => $x['kind'] === $kind && $x['status'] === $status))[0]['count'] ?? -1;
    check("requests report counts today's applications", $cnt('Rental applications', 'Approved') >= 2 && $cnt('Rental applications', 'Rejected') >= 2);
    check("requests report counts today's maintenance", $cnt('Maintenance requests', 'Completed') >= 1 && $cnt('Maintenance requests', 'Cancelled') >= 1);

    echo "Audit log\n";
    $rows = fn(string $x) => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $pdo->quote($x) . " AND created_at >= " . $pdo->quote($started))->fetchColumn();
    foreach (['application.create', 'application.cancel', 'application.verify', 'application.reject', 'application.approve', 'maintenance.create', 'maintenance.cancel', 'maintenance.update'] as $action) {
        check("$action is logged", $rows($action) >= 1);
    }
} finally {
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity IN ('stall', 'user', 'application', 'maintenance') AND created_at >= " . $pdo->quote($started));
}
$left = (int) $pdo->query('SELECT COUNT(*) FROM stalls')->fetchColumn();
check('no test stalls are left behind', $left === $stallCountBefore);
check('no test applications are left behind', (int) $pdo->query("SELECT COUNT(*) FROM applications a JOIN tenants t ON t.id = a.tenant_id WHERE t.full_name LIKE 'Zz %'")->fetchColumn() === 0);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
