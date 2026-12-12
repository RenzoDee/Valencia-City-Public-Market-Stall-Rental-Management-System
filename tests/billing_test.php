<?php
declare(strict_types=1);

/*
 * B5 billing tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\billing_test.php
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
$sid = make_user($pdo, 'zz_test_staff', 'staff', 'Active', $pw);
$u1 = make_user($pdo, 'zz_test_renter', 'renter', 'Active', $pw, true);
$u2 = make_user($pdo, 'zz_test_renter2', 'renter', 'Active', $pw, true);
$u3 = make_user($pdo, 'zz_test_renter3', 'renter', 'Active', $pw, true);
$tid = fn(int $uid): int => (int) $pdo->query("SELECT id FROM tenants WHERE user_id = $uid")->fetchColumn();
$t1 = $tid($u1);
$t2 = $tid($u2);
$t3 = $tid($u3);
$billsBefore = (int) $pdo->query('SELECT COUNT(*) FROM billing')->fetchColumn();
$y = (int) date('Y');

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

    $s1 = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 1500, 'notes' => 'zz_test 1'])['data'];
    $s2 = $admin->call('POST', '/stalls', ['section' => 'Fish', 'monthlyRate' => 900, 'notes' => 'zz_test 2'])['data'];
    $admin->call('POST', "/stalls/{$s1['id']}/assign", ['tenantId' => $t1]);
    $admin->call('POST', "/stalls/{$s2['id']}/assign", ['tenantId' => $t2]);
    $c1 = $admin->call('POST', '/contracts', ['stallId' => $s1['id'], 'monthlyRent' => 1600, 'startDate' => '2026-10-01', 'endDate' => '2027-10-01'])['data'];
    $c2 = $admin->call('POST', '/contracts', ['stallId' => $s2['id'], 'monthlyRent' => 900, 'startDate' => '2026-12-01', 'endDate' => '2027-12-01'])['data'];

    echo "Who may call what\n";
    foreach ([['GET', '/billing'], ['GET', "/billing/tenant/$t1"], ['GET', '/billing/suggest']] as [$m, $p]) {
        check("signed-out $m $p is 401", $out->call($m, $p)['_status'] === 401);
        check("renter $m $p is 403", $renter->call($m, $p)['_status'] === 403);
    }
    check('staff can list bills', $staff->call('GET', '/billing')['_status'] === 200);
    check('staff cannot use the suggestion route', $staff->call('GET', "/billing/suggest?tenantId=$t1&period=2026-10")['_status'] === 403);
    foreach ([['POST', '/billing'], ['POST', '/billing/generate'], ['PATCH', '/billing/1'], ['DELETE', '/billing/1']] as [$m, $p]) {
        check("staff $m $p is 403", $staff->call($m, $p, [])['_status'] === 403);
        check("renter $m $p is 403", $renter->call($m, $p, [])['_status'] === 403);
    }
    check('renter cannot record a payment', $renter->call('POST', '/billing/1/pay', [])['_status'] === 403);
    check('admin cannot use the renter route', $admin->call('GET', '/billing/mine')['_status'] === 403);

    echo "Suggestion\n";
    $r = $admin->call('GET', "/billing/suggest?tenantId=$t1&period=2026-11");
    check('rent comes from the covering contract', $r['_status'] === 200 && $r['data']['rent'] === 1600.0 && $r['data']['stallNo'] === $s1['stallNo'] && $r['data']['billed'] === false);
    $r = $admin->call('GET', "/billing/suggest?tenantId=$t1&period=2026-05");
    check('without a contract it falls back to the stall rate', $r['data']['rent'] === 1500.0);
    check('a bad month is refused', $admin->call('GET', "/billing/suggest?tenantId=$t1&period=2026-13")['_status'] === 422);

    echo "Generating a month\n";
    $r = $admin->call('POST', '/billing/generate', ['period' => '2026-11']);
    check('November bills the one contract that covers it', $r['_status'] === 200 && count($r['data']['created']) === 1 && $r['data']['skipped'] === []);
    $bill = $admin->call('GET', "/billing?period=2026-11&tenantId=$t1")['data'][0] ?? null;
    check('the bill has the contract rent, stall and due day', $bill && $bill['amount'] === 1600.0 && $bill['stallNo'] === $s1['stallNo'] && $bill['dueDate'] === '2026-11-01' && $bill['contractId'] === $c1['id']);
    $r = $admin->call('POST', '/billing/generate', ['period' => '2026-11']);
    check('running it again creates nothing and skips the billed tenant', count($r['data']['created']) === 0 && count($r['data']['skipped']) === 1);
    $r = $admin->call('POST', '/billing/generate', ['period' => '2026-12']);
    check('December bills both contracts', count($r['data']['created']) === 2 && $r['data']['skipped'] === []);
    $r = $admin->call('POST', '/billing/generate', ['period' => '2025-01']);
    check('a month with no contract creates nothing', $r['_status'] === 200 && $r['data']['created'] === [] && $r['data']['skipped'] === []);
    check('a bad month is refused', $admin->call('POST', '/billing/generate', ['period' => 'abc'])['_status'] === 422);
    $dupes = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM billing GROUP BY tenant_id, period HAVING COUNT(*) > 1) x")->fetchColumn();
    check('no tenant has two bills in one month', $dupes === 0);
    $admin->call('POST', "/contracts/{$c2['id']}/terminate");
    $r = $admin->call('POST', '/billing/generate', ['period' => '2027-01']);
    check('a terminated contract is not billed', $r['_status'] === 200 && count($r['data']['created']) === 1);

    echo "Mid-month contract renewal (MED-03)\n";
    $u4 = make_user($pdo, 'zz_test_renter4', 'renter', 'Active', $pw, true);
    $t4 = $tid($u4);
    $s4 = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 800, 'notes' => 'zz_test 4'])['data'];
    $admin->call('POST', "/stalls/{$s4['id']}/assign", ['tenantId' => $t4]);
    $cOld = $admin->call('POST', '/contracts', ['stallId' => $s4['id'], 'monthlyRent' => 1000, 'startDate' => '2026-01-01', 'endDate' => '2026-06-15'])['data'];
    $cNew = $admin->call('POST', '/contracts', ['stallId' => $s4['id'], 'monthlyRent' => 1500, 'startDate' => '2026-06-16', 'endDate' => '2026-12-31'])['data'];
    check('mid-month old and renewed contracts are created', !empty($cOld['id']) && !empty($cNew['id']));
    $r = $admin->call('GET', "/billing/suggest?tenantId=$t4&period=2026-06");
    check('suggest picks the renewed contract rent (1500) for mid-month renewal', $r['_status'] === 200 && ($r['data']['rent'] ?? null) === 1500.0 && ($r['data']['billed'] ?? true) === false, json_encode($r));
    $r = $admin->call('POST', '/billing/generate', ['period' => '2026-06']);
    check('generate bills the renewed tenant once for 2026-06', $r['_status'] === 200 && count($r['data']['created'] ?? []) === 1 && ($r['data']['skipped'] ?? null) === [], json_encode($r));
    $renewBill = $admin->call('GET', "/billing?period=2026-06&tenantId=$t4")['data'][0] ?? null;
    check('generated bill matches the renewed contract (1500 and new contractId)', $renewBill && $renewBill['amount'] === 1500.0 && $renewBill['contractId'] === $cNew['id'] && $renewBill['stallNo'] === $s4['stallNo'], json_encode($renewBill));
    $r = $admin->call('POST', '/billing/generate', ['period' => '2026-06']);
    check('repeating generate skips the already-billed renewed tenant cleanly', $r['_status'] === 200 && ($r['data']['created'] ?? null) === [] && count($r['data']['skipped'] ?? []) === 1, json_encode($r));

    echo "Creating by hand\n";
    $r = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-09', 'amount' => 700]);
    check('a bill is created (201)', $r['_status'] === 201 && $r['data']['status'] === 'Overdue' && $r['data']['stallNo'] === '' && preg_match('/^BILL-\d{4}$/', $r['data']['code']) === 1);
    $b3 = $r['data'];
    $r = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-09', 'amount' => 700]);
    check('the same month twice is refused', $r['_status'] === 409 && $r['code'] === 'duplicate');
    $r = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-08', 'amount' => 650, 'status' => 'Paid']);
    check('a bill can be created already paid', $r['_status'] === 201 && $r['data']['status'] === 'Paid' && $r['data']['paidDate'] === date('Y-m-d'));
    check('negative amount is refused on "amount"', ($x = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-07', 'amount' => -1]))['_status'] === 422 && $x['code'] === 'amount');
    check('zero amount is refused on "amount"', ($x = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-07', 'amount' => 0]))['_status'] === 422 && ($x['code'] ?? '') === 'amount', json_encode($x));
    check('missing tenant is refused', ($x = $admin->call('POST', '/billing', ['period' => '2026-07', 'amount' => 1]))['code'] === 'tenantId');
    check('missing month is refused', ($x = $admin->call('POST', '/billing', ['tenantId' => $t3, 'amount' => 1]))['code'] === 'period');
    check('unknown tenant is 404', $admin->call('POST', '/billing', ['tenantId' => 99999999, 'period' => '2026-07', 'amount' => 1])['_status'] === 404);
    check('a bad status is refused', $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-07', 'amount' => 1, 'status' => 'Maybe'])['code'] === 'status');
    check('a future payment date is refused', $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-07', 'amount' => 1, 'status' => 'Paid', 'paidDate' => '2099-01-01'])['code'] === 'paidDate');
    $uInactive = make_user($pdo, 'zz_test_inactive_renter', 'renter', 'Inactive', $pw, true);
    $tInactive = $tid($uInactive);
    $pdo->exec("UPDATE tenants SET status = 'Inactive' WHERE id = $tInactive");
    $r = $admin->call('POST', '/billing', ['tenantId' => $tInactive, 'period' => '2026-07', 'amount' => 500]);
    check('an inactive tenant cannot be billed (422 tenantId)', $r['_status'] === 422 && ($r['code'] ?? '') === 'tenantId', json_encode($r));

    echo "Statuses\n";
    $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount) VALUES (?, '', '2099-02', '2099-02-01', 100)")->execute([$t3]);
    $list = $admin->call('GET', "/billing?tenantId=$t3")['data'];
    $byPeriod = array_column($list, null, 'period');
    check('an old unpaid bill is Overdue', $byPeriod['2026-09']['status'] === 'Overdue');
    check('a future unpaid bill is Pending', $byPeriod['2099-02']['status'] === 'Pending');
    check('a paid bill is Paid', $byPeriod['2026-08']['status'] === 'Paid');
    check('status filter returns only that status', count(array_filter($admin->call('GET', "/billing?tenantId=$t3&status=Overdue")['data'], fn($b) => $b['status'] !== 'Overdue')) === 0);
    check('year filter works', count($admin->call('GET', "/billing?tenantId=$t3&year=2099")['data']) === 1);

    echo "Grace-period boundary (MED-10)\n";
    $uGrace = make_user($pdo, 'zz_test_grace', 'renter', 'Active', $pw, true);
    $tGrace = $tid($uGrace);
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount) VALUES (?, '', '2025-04', ?, 100)")->execute([$tGrace, $today]);
    $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount) VALUES (?, '', '2025-05', ?, 100)")->execute([$tGrace, $yesterday]);
    $dueTodayBill = $admin->call('GET', "/billing?tenantId=$tGrace&period=2025-04")['data'][0] ?? null;
    $dueYestBill  = $admin->call('GET', "/billing?tenantId=$tGrace&period=2025-05")['data'][0] ?? null;
    check('bill whose due_date is today is still Pending (on boundary)', ($dueTodayBill['status'] ?? '') === 'Pending', json_encode($dueTodayBill));
    check('bill whose due_date was yesterday is Overdue (past boundary)', ($dueYestBill['status'] ?? '') === 'Overdue', json_encode($dueYestBill));
    $curPeriod = date('Y-m');
    $curDay = (int) date('j');
    $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount) VALUES (?, '', ?, ?, 100)")->execute([$tGrace, $curPeriod, "$curPeriod-01"]);
    $origGrace = $pdo->query("SELECT value FROM settings WHERE name = 'overdue_after_day'")->fetchColumn();
    $setGrace = $pdo->prepare("UPDATE settings SET value = ? WHERE name = 'overdue_after_day'");
    try {
        if ($origGrace !== false) {
            $setGrace->execute([(string) $curDay]);
            $onGrace = $admin->call('GET', "/billing?tenantId=$tGrace&period=$curPeriod")['data'][0] ?? null;
            check('day-of-grace (overdue_after_day = today) is Pending', ($onGrace['status'] ?? '') === 'Pending', json_encode($onGrace));
            if ($curDay > 1) {
                $setGrace->execute([(string) ($curDay - 1)]);
                $pastGrace = $admin->call('GET', "/billing?tenantId=$tGrace&period=$curPeriod")['data'][0] ?? null;
                check('day-after-grace (overdue_after_day = yesterday) is Overdue', ($pastGrace['status'] ?? '') === 'Overdue', json_encode($pastGrace));
            }
        }
    } finally {
        if ($origGrace !== false) {
            $setGrace->execute([(string) $origGrace]);
        }
    }

    echo "Recording a payment\n";
    $r = $staff->call('POST', "/billing/{$b3['id']}/pay", ['orNumber' => 'OR-1']);
    check('staff can record a payment', $r['_status'] === 200 && $r['data']['status'] === 'Paid' && $r['data']['orNumber'] === 'OR-1' && $r['data']['paidDate'] === date('Y-m-d'));
    check('the payment is credited to the staff member', (int) $pdo->query("SELECT recorded_by FROM billing WHERE id = {$b3['id']}")->fetchColumn() === $sid);
    check('paying twice is refused', $staff->call('POST', "/billing/{$b3['id']}/pay", [])['code'] === 'already_paid');
    check('paying a missing bill is 404', $staff->call('POST', '/billing/99999999/pay', [])['_status'] === 404);

    echo "Paid bills are locked\n";
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", ['status' => 'Unpaid']);
    check('a paid bill cannot be set back to Unpaid (409)', $r['_status'] === 409 && ($r['code'] ?? '') === 'paid_bill', json_encode($r));
    $still = $pdo->query("SELECT status, or_number, recorded_by FROM billing WHERE id = {$b3['id']}")->fetch();
    check('the payment, receipt and cashier are untouched', $still['status'] === 'Paid' && $still['or_number'] === 'OR-1' && (int) $still['recorded_by'] === $sid);
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", ['amount' => 1]);
    check('a paid bill\'s amount cannot change (409)', $r['_status'] === 409 && ($r['code'] ?? '') === 'paid_bill');
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", ['period' => '2026-06']);
    check('a paid bill\'s month cannot change (409)', $r['_status'] === 409 && ($r['code'] ?? '') === 'paid_bill');
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", [
        'period' => $b3['period'], 'dueDate' => $b3['dueDate'], 'amount' => $b3['amount'], 'status' => 'Paid', 'paidDate' => '2026-09-15',
    ]);
    check('the edit form can still correct the payment date', $r['_status'] === 200 && $r['data']['paidDate'] === '2026-09-15' && $r['data']['orNumber'] === 'OR-1', json_encode($r));
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", ['orNumber' => 'OR-1A']);
    check('the receipt number can be corrected', $r['_status'] === 200 && $r['data']['orNumber'] === 'OR-1A');
    $log = json_decode((string) $pdo->query("SELECT details FROM audit_log WHERE action = 'billing.update' AND entity_id = {$b3['id']} ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    check('the update log keeps before and after', ($log['before']['orNumber'] ?? '') === 'OR-1' && ($log['after']['orNumber'] ?? '') === 'OR-1A');
    $deleted = $admin->call('DELETE', "/billing/{$b3['id']}");
    check('a paid bill still cannot be deleted', $deleted['_status'] === 409);

    echo "Voiding a payment\n";
    check('staff cannot void a payment', $staff->call('POST', "/billing/{$b3['id']}/void", ['reason' => 'staff try'])['_status'] === 403);
    $r = $admin->call('POST', "/billing/{$b3['id']}/void", []);
    check('voiding needs a reason', $r['_status'] === 422 && ($r['code'] ?? '') === 'reason');
    $r = $admin->call('POST', "/billing/{$b3['id']}/void", ['reason' => 'zz_test wrong tenant']);
    check('a payment can be voided with a reason', $r['_status'] === 200 && $r['data']['status'] === 'Overdue' && $r['data']['paidDate'] === null && $r['data']['orNumber'] === null, json_encode($r));
    $log = json_decode((string) $pdo->query("SELECT details FROM audit_log WHERE action = 'billing.void' AND entity_id = {$b3['id']} ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    check('the void log keeps the old payment and the reason', ($log['reason'] ?? '') === 'zz_test wrong tenant' && ($log['before']['orNumber'] ?? '') === 'OR-1A' && ($log['before']['recordedBy'] ?? 0) === $sid);
    check('voiding an unpaid bill is refused', $admin->call('POST', "/billing/{$b3['id']}/void", ['reason' => 'again please'])['code'] === 'not_paid');
    $r = $admin->call('DELETE', "/billing/{$b3['id']}");
    check('a voided bill cannot be deleted (409)', $r['_status'] === 409 && ($r['code'] ?? '') === 'paid_bill');

    echo "Receipt (OR) numbers\n";
    $r = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2025-11', 'amount' => 100, 'status' => 'Paid', 'orNumber' => 'OR-T-100']);
    check('a bill created already paid keeps its OR number', $r['_status'] === 201 && ($r['data']['orNumber'] ?? '') === 'OR-T-100', json_encode($r));
    $r = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2025-09', 'amount' => 100, 'orNumber' => 'OR-T-102']);
    check('an unpaid bill ignores an OR number', $r['_status'] === 201 && $r['data']['orNumber'] === null);
    $orBill = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2025-12', 'amount' => 100])['data'];
    $r = $staff->call('POST', "/billing/{$orBill['id']}/pay", ['orNumber' => 'or-t-100']);
    check('paying with a used OR number is refused (409 orNumber, any letter case)', $r['_status'] === 409 && ($r['code'] ?? '') === 'orNumber', json_encode($r));
    check('the refused payment left the bill unpaid', $pdo->query("SELECT status FROM billing WHERE id = {$orBill['id']}")->fetchColumn() === 'Unpaid');
    $r = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2025-10', 'amount' => 100, 'status' => 'Paid', 'orNumber' => 'OR-T-100']);
    check('creating a paid bill with a used OR number is refused', $r['_status'] === 409 && ($r['code'] ?? '') === 'orNumber');
    check('and no bill was created for it', (int) $pdo->query("SELECT COUNT(*) FROM billing WHERE tenant_id = $t3 AND period = '2025-10'")->fetchColumn() === 0);
    $r = $admin->call('PATCH', "/billing/{$orBill['id']}", ['status' => 'Paid', 'orNumber' => 'OR-T-100']);
    check('marking paid in the edit form with a used OR number is refused', $r['_status'] === 409 && ($r['code'] ?? '') === 'orNumber');
    check('that bill is still unpaid', $pdo->query("SELECT status FROM billing WHERE id = {$orBill['id']}")->fetchColumn() === 'Unpaid');
    $r = $staff->call('POST', "/billing/{$orBill['id']}/pay", ['orNumber' => 'OR-T-101']);
    check('a new OR number is accepted', $r['_status'] === 200 && $r['data']['orNumber'] === 'OR-T-101');
    $log = json_decode((string) $pdo->query("SELECT details FROM audit_log WHERE action = 'billing.pay' AND entity_id = {$orBill['id']} ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
    check('the payment log records the OR number', ($log['orNumber'] ?? '') === 'OR-T-101');
    $r = $admin->call('PATCH', "/billing/{$orBill['id']}", ['orNumber' => 'OR-T-100']);
    check('correcting an OR number to a used one is refused', $r['_status'] === 409 && ($r['code'] ?? '') === 'orNumber');
    check('the original OR number is kept', $pdo->query("SELECT or_number FROM billing WHERE id = {$orBill['id']}")->fetchColumn() === 'OR-T-101');
    $a = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2025-08', 'amount' => 50])['data'];
    $b = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2025-07', 'amount' => 50])['data'];
    check('two payments with no OR number are both allowed',
        $staff->call('POST', "/billing/{$a['id']}/pay", [])['_status'] === 200 && $staff->call('POST', "/billing/{$b['id']}/pay", [])['_status'] === 200);

    echo "Stale edit form\n";
    // Admin opened the form while the bill was unpaid; a cashier pays it before the admin saves.
    $stale = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-05', 'amount' => 300])['data'];
    $staff->call('POST', "/billing/{$stale['id']}/pay", ['orNumber' => 'OR-STALE']);
    $r = $admin->call('PATCH', "/billing/{$stale['id']}", ['period' => '2026-05', 'dueDate' => $stale['dueDate'], 'amount' => 350, 'status' => 'Unpaid']);
    check('saving a stale form over a fresh payment is refused (409)', $r['_status'] === 409 && ($r['code'] ?? '') === 'paid_bill');
    $row = $pdo->query("SELECT status, or_number, amount FROM billing WHERE id = {$stale['id']}")->fetch();
    check('the cashier\'s payment survives', $row['status'] === 'Paid' && $row['or_number'] === 'OR-STALE' && (float) $row['amount'] === 300.0);

    echo "Editing\n";
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", ['amount' => 725.5, 'dueDate' => '2026-09-10']);
    check('amount and due date change', $r['data']['amount'] === 725.5 && $r['data']['dueDate'] === '2026-09-10');
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", ['amount' => 0]);
    check('zero amount on edit is refused on "amount"', $r['_status'] === 422 && ($r['code'] ?? '') === 'amount', json_encode($r));
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", ['period' => '2026-08']);
    check('moving to a month already billed is refused', $r['_status'] === 409 && $r['code'] === 'duplicate');
    $r = $admin->call('PATCH', "/billing/{$b3['id']}", ['status' => 'Paid', 'paidDate' => '2026-09-12']);
    check('marking paid with a date', $r['data']['status'] === 'Paid' && $r['data']['paidDate'] === '2026-09-12');
    check('a missing bill is 404', $admin->call('PATCH', '/billing/99999999', ['amount' => 1])['_status'] === 404);

    echo "Tenant history and My Billing\n";
    $r = $admin->call('GET', "/billing/tenant/$t3?year=2026");
    check('history has twelve months', $r['_status'] === 200 && count($r['data']['months']) === 12);
    $m = array_column($r['data']['months'], null, 'period');
    check('billed months show their bill, others "Not billed"', $m['2026-08']['status'] === 'Paid' && $m['2026-03']['status'] === 'Not billed' && $m['2026-03']['bill'] === null);
    check('the years list includes bill years and this year', in_array('2099', $r['data']['years'], true) && in_array((string) $y, $r['data']['years'], true));

    // The October-to-December story: 3 x 1500, one paid, one overdue.
    foreach (['2026-10' => ['Paid', '2026-10-02'], '2026-11' => ['Unpaid', null], '2026-12' => ['Unpaid', null]] as $p => [$st, $pd]) {
        $pdo->prepare("DELETE FROM billing WHERE tenant_id = ? AND period = ?")->execute([$t2, $p]);
        $pdo->prepare("INSERT INTO billing (tenant_id, stall_no, period, due_date, amount, status, paid_date) VALUES (?, 'X', ?, ?, 1500, ?, ?)")->execute([$t2, $p, "$p-01", $st, $pd]);
    }
    $r = $admin->call('GET', "/billing/tenant/$t2?year=2026")['data']['totals'];
    check('year totals add up (billed 4500, paid 1500, owed 3000)', $r['billed'] === 4500.0 && $r['paid'] === 1500.0 && $r['balance'] === 3000.0);
    check('overdue months are counted', $r['overdueCount'] >= 1);

    $r = $renter2->call('GET', '/billing/mine?year=2026');
    check('a renter reads their own billing', $r['_status'] === 200 && $r['data']['tenant']['id'] === $t2 && $r['data']['totals']['billed'] === 4500.0);
    check('the summary has bill count, paid count and balance', $r['data']['summary']['billCount'] >= 3 && $r['data']['summary']['paidCount'] >= 1 && $r['data']['summary']['balance'] >= 3000.0);
    check('the next due bill is the oldest unpaid one', $r['data']['summary']['nextDue']['period'] === '2026-11');
    check('the renter sees only their own bills', array_reduce($r['data']['months'], fn($ok, $mo) => $ok && (!$mo['bill'] || $mo['bill']['tenantId'] === $t2), true));
    check('the contract shows on the renter view', ($r['data']['contract']['code'] ?? '') === $c2['code']);
    $r = $renter->call('GET', '/billing/mine?year=2026');
    check('another renter gets their own figures, not the first one', $r['data']['tenant']['id'] === $t1);

    echo "Deleting\n";
    $paidDel = $admin->call('DELETE', "/billing/{$b3['id']}");
    check('a paid bill cannot be deleted (409)', $paidDel['_status'] === 409 && ($paidDel['code'] ?? '') === 'paid_bill');
    $r = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2026-07', 'amount' => 100]);
    $unpaidId = $r['data']['id'] ?? 0;
    check('an unpaid bill can be deleted', $admin->call('DELETE', "/billing/$unpaidId")['_status'] === 200);
    check('deleting again is 404', $admin->call('DELETE', "/billing/$unpaidId")['_status'] === 404);
    // Pay-vs-delete: the bill is paid straight after the delete's first check. Simulated by
    // paying it directly in the database, then asking for the delete.
    $raced = $admin->call('POST', '/billing', ['tenantId' => $t3, 'period' => '2025-06', 'amount' => 80])['data'];
    $pdo->exec("UPDATE billing SET status = 'Paid', paid_date = CURDATE() WHERE id = {$raced['id']}");
    $delLogs = fn() => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'billing.delete' AND entity_id = {$raced['id']}")->fetchColumn();
    $r = $admin->call('DELETE', "/billing/{$raced['id']}");
    check('deleting a bill that was just paid is refused (409), not a false 200', $r['_status'] === 409 && ($r['code'] ?? '') === 'paid_bill', json_encode($r));
    check('the paid bill is still there and no delete was logged', (int) $pdo->query("SELECT COUNT(*) FROM billing WHERE id = {$raced['id']}")->fetchColumn() === 1 && $delLogs() === 0);
    $again = $staff->call('POST', "/billing/{$b3['id']}/pay", ['orNumber' => 'OR-2']);
    check('paying an already paid bill is refused (409)', $again['_status'] === 409 && ($again['code'] ?? '') === 'already_paid');
    $u = $admin->call('DELETE', "/users/$u3");
    check('a renter with bills still cannot be deleted', $u['_status'] === 409);

    echo "Audit log\n";
    $rows = fn(string $x) => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $pdo->quote($x) . " AND created_at >= " . $pdo->quote($started))->fetchColumn();
    foreach (['billing.create', 'billing.generate', 'billing.update', 'billing.pay', 'billing.void', 'billing.delete'] as $action) {
        check("$action is logged", $rows($action) >= 1);
    }
} finally {
    cleanup($pdo, $started);
    $pdo->exec("DELETE FROM audit_log WHERE entity IN ('stall', 'user', 'contract', 'billing') AND created_at >= " . $pdo->quote($started));
}
check('no test bills are left behind', (int) $pdo->query('SELECT COUNT(*) FROM billing')->fetchColumn() === $billsBefore);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
