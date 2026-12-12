<?php
declare(strict_types=1);

/*
 * Application documents / remarks / missing-document request tests. Run with Apache and MySQL running:
 *   C:\xampp\php\php.exe tests\application_documents_test.php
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

/** Multipart upload helper (the normal call() only sends JSON). */
function upload(Client $c, string $path, array $fields, ?string $file, string $name = 'doc.pdf', string $mime = 'application/pdf'): array
{
    global $base;
    $ch = curl_init($base . $path);
    if ($file !== null) {
        $fields['file'] = new CURLFile($file, $mime, $name);
    }
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $c->jar, CURLOPT_COOKIEJAR => $c->jar, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $c->csrf]]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode((string) $raw, true) ?? [];
    $json['_status'] = $status;
    return $json;
}

$pdf = tempnam(sys_get_temp_dir(), 'vcd');
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
$fake = tempnam(sys_get_temp_dir(), 'vcd');
file_put_contents($fake, "<?php echo 'x';");
$big = tempnam(sys_get_temp_dir(), 'vcd');
file_put_contents($big, "%PDF-1.4\n" . str_repeat('A', 5 * 1024 * 1024 + 10));

try {
    $admin = new Client(); $admin->login('zz_test_admin', $pw, 'admin');
    $staff = new Client(); $staff->login('zz_test_staff', $pw, 'staff');
    $renter = new Client(); $renter->login('zz_test_renter', $pw, 'renter');
    $renter2 = new Client(); $renter2->login('zz_test_renter2', $pw, 'renter');

    $s1 = $admin->call('POST', '/stalls', ['section' => 'Meat', 'monthlyRate' => 1500, 'notes' => 'zz_test docs'])['data'];
    $D = ['birthdate' => '1990-05-04', 'businessName' => 'zz_test Store', 'businessType' => 'Retail', 'productsToSell' => 'Pork',
          'preferredSection' => 'Meat', 'address' => 'Poblacion'];

    echo "Application details\n";
    $r = $renter->call('POST', '/applications', ['stallId' => $s1['id']]);
    check('birthdate is required', $r['_status'] === 422 && $r['code'] === 'birthdate', json_encode($r));
    $r = $renter->call('POST', '/applications', ['birthdate' => '2015-01-01'] + $D + ['stallId' => $s1['id']]);
    check('under 18 refused', $r['_status'] === 422 && $r['code'] === 'birthdate');
    $r = $renter->call('POST', '/applications', ['preferredSection' => 'Gold'] + $D + ['stallId' => $s1['id']]);
    check('unknown section refused', $r['_status'] === 422 && $r['code'] === 'preferredSection');
    $r = $renter->call('POST', '/applications', $D + ['stallId' => $s1['id']]);
    check('application created with details', $r['_status'] === 201 && $r['data']['businessName'] === 'zz_test Store'
        && $r['data']['productsToSell'] === 'Pork' && $r['data']['birthdate'] === '1990-05-04', json_encode($r));
    $app = $r['data']['id'];

    echo "Documents\n";
    $r = $renter->call('GET', "/applications/$app");
    check('detail lists 4 missing required documents', $r['_status'] === 200 && count($r['data']['missingRequired']) === 4 && count($r['data']['documentTypes']) === 10, json_encode($r));
    check('other renter cannot see it', $renter2->call('GET', "/applications/$app")['_status'] === 404);
    check('upload needs a type', upload($renter, "/applications/$app/documents", [], $pdf)['_status'] === 422);
    check('upload needs a file', upload($renter, "/applications/$app/documents", ['type' => 'cedula'], null)['_status'] === 422);
    $r = upload($renter, "/applications/$app/documents", ['type' => 'cedula'], $fake, 'evil.pdf');
    check('a script disguised as pdf is refused', $r['_status'] === 422, json_encode($r));
    $r = upload($renter, "/applications/$app/documents", ['type' => 'cedula'], $big);
    check('over 5 MB is refused', in_array($r['_status'], [413, 422], true), json_encode($r));
    check('other renter cannot upload', upload($renter2, "/applications/$app/documents", ['type' => 'cedula'], $pdf)['_status'] === 404);
    $r = upload($renter, "/applications/$app/documents", ['type' => 'cedula'], $pdf, 'cedula.pdf');
    check('renter uploads a document', $r['_status'] === 201 && count($r['data']['documents']) === 1 && count($r['data']['missingRequired']) === 3, json_encode($r));
    $doc = $r['data']['documents'][0]['id'];
    $r = upload($renter, "/applications/$app/documents", ['type' => 'cedula'], $pdf, 'cedula2.pdf');
    check('same type replaces the old one', count($r['data']['documents']) === 1 && $r['data']['documents'][0]['fileName'] === 'cedula2.pdf');
    $doc = $r['data']['documents'][0]['id'];

    echo "Viewing and verifying\n";
    $ch = curl_init($base . "/applications/$app/documents/$doc");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $staff->jar, CURLOPT_COOKIEJAR => $staff->jar]);
    $body = curl_exec($ch);
    check('staff can view the file', curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && str_starts_with((string) $body, '%PDF'));
    curl_close($ch);
    check('other renter cannot download', $renter2->call('GET', "/applications/$app/documents/$doc")['_status'] === 404);
    check('signed-out cannot download', (new Client())->call('GET', "/applications/$app/documents/$doc")['_status'] === 401);
    check('renter cannot verify', $renter->call('POST', "/applications/$app/documents/$doc/verify", ['verified' => true])['_status'] === 403);
    $r = $staff->call('POST', "/applications/$app/documents/$doc/verify", ['verified' => true]);
    check('staff verifies a document', $r['_status'] === 200 && $r['data']['documents'][0]['verified'] === true && $r['data']['documents'][0]['verifiedBy'] !== null, json_encode($r));
    $r = $renter->call('DELETE', "/applications/$app/documents/$doc");
    check('renter cannot remove a verified document', $r['_status'] === 409);

    echo "Remarks and missing documents\n";
    check('renter cannot add remarks', $renter->call('POST', "/applications/$app/remarks", ['text' => 'hi'])['_status'] === 403);
    check('empty remark refused', $staff->call('POST', "/applications/$app/remarks", ['text' => ''])['_status'] === 422);
    $r = $staff->call('POST', "/applications/$app/remarks", ['text' => 'Checked the ID in person.']);
    check('staff adds a remark', $r['_status'] === 201 && $r['data'][0]['text'] === 'Checked the ID in person.');
    check('request needs documents', $staff->call('POST', "/applications/$app/request-documents", ['documents' => []])['_status'] === 422);
    check('request rejects unknown type', $staff->call('POST', "/applications/$app/request-documents", ['documents' => ['nope']])['_status'] === 422);
    $r = $staff->call('POST', "/applications/$app/request-documents", ['documents' => ['barangay_clearance', 'government_id'], 'note' => 'Photocopy is fine.']);
    check('staff requests missing documents', $r['_status'] === 200 && $r['data']['status'] === 'Incomplete Requirements', json_encode($r));
    $d = $renter->call('GET', "/applications/$app")['data'];
    check('renter sees the request in the history', $d['remarks'][0]['kind'] === 'Request' && str_contains($d['remarks'][0]['text'], 'Barangay Clearance'));
    check('renter still has one open application', $renter->call('POST', '/applications', $D + ['stallId' => $s1['id']])['_status'] === 409);
    $r = upload($renter, "/applications/$app/documents", ['type' => 'barangay_clearance'], $pdf, 'bc.pdf');
    check('renter can upload while incomplete', $r['_status'] === 201);
    check('only the renter can resubmit', $staff->call('POST', "/applications/$app/resubmit", [])['_status'] === 403);
    $r = $renter->call('POST', "/applications/$app/resubmit", []);
    check('resubmit returns it to Pending', $r['_status'] === 200 && $r['data']['status'] === 'Pending');
    check('resubmit twice is refused', $renter->call('POST', "/applications/$app/resubmit", [])['_status'] === 409);
    $r = $staff->call('POST', "/applications/$app/verify", []);
    check('then it can be verified (Under Review)', $r['_status'] === 200 && $r['data']['status'] === 'Verified');

    echo "Approve and finish\n";
    $r = $admin->call('POST', "/applications/$app/approve", []);
    check('admin approves', $r['_status'] === 200 && $r['data']['status'] === 'Approved');
    check('no uploads after approval', upload($renter, "/applications/$app/documents", ['type' => 'other'], $pdf)['_status'] === 409);
    check('documents remain viewable after approval', $staff->call('GET', "/applications/$app")['data']['documentCount'] === 2);
    check('uploads are not reachable by URL', (function () use ($base, $app) {
        $root = preg_replace('#/api$#', '', $base);
        $ch = curl_init($root . "/uploads/applications/$app/");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return $code === 403 || $code === 404;
    })());
} finally {
    $ids = $pdo->query("SELECT a.id FROM applications a JOIN tenants t ON t.id = a.tenant_id WHERE t.full_name LIKE 'Zz %'")->fetchAll(PDO::FETCH_COLUMN);
    cleanup($pdo, $started);
    foreach ($ids as $aid) {
        foreach (glob(__DIR__ . "/../uploads/applications/$aid/*") ?: [] as $f) { @unlink($f); }
        @rmdir(__DIR__ . "/../uploads/applications/$aid");
    }
    foreach ([$pdf, $fake, $big] as $f) { @unlink($f); }
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
