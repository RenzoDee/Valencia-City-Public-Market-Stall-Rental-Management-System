<?php
declare(strict_types=1);

/*
 * B7 hardening tests. Run with Apache and MySQL running:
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
    $pdo->exec("DELETE FROM billing WHERE tenant_id IN $tenants OR recorded_by IN $ids");
    $pdo->exec("DELETE FROM contracts WHERE tenant_id IN $tenants OR created_by IN $ids OR stall_id IN (SELECT id FROM stalls WHERE notes LIKE 'zz\\_test%' OR stall_no LIKE 'ZZ-%')");
    $pdo->exec("DELETE FROM stalls WHERE notes LIKE 'zz\\_test%' OR stall_no LIKE 'ZZ-%'");
    $pdo->exec("UPDATE stalls SET tenant_id = NULL WHERE tenant_id IN $tenants");
    $pdo->exec("DELETE FROM tenants WHERE full_name LIKE 'Zz %' OR user_id IN $ids");
    $pdo->exec("DELETE FROM audit_log WHERE user_id IN $ids");
    $pdo->exec("DELETE FROM users WHERE username LIKE 'zz\\_test\\_%'");
    $pdo->exec("DELETE FROM login_attempts WHERE username LIKE 'zz\\_test\\_%'");
    if ($since !== null) {
        $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('127.0.0.1', '::1') AND attempted_at >= ?")->execute([$since]);
        $pdo->prepare("DELETE FROM audit_log WHERE user_id IS NULL AND action LIKE 'login.%' AND created_at >= ?")->execute([$since]);
    }
}

cleanup($pdo);
$started = (string) $pdo->query('SELECT NOW()')->fetchColumn();
$pw = 'Test-pass-123';
make_user($pdo, 'zz_test_admin', 'admin', 'Active', $pw);

$cleanAll = function () use ($pdo, $started) {
    cleanup($pdo, $started);
    $pdo->prepare("DELETE FROM audit_log WHERE action = 'register' AND user_id IS NULL AND created_at >= ?")->execute([$started]);
    $pdo->exec("DELETE FROM audit_log WHERE action = 'register' AND details LIKE '%zz\\_test%'");
};

try {
    echo "Headers\n";
    $ch = curl_init($base . '/auth/me');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
    $h = (string) curl_exec($ch);
    curl_close($ch);
    check('X-Frame-Options sent', stripos($h, 'X-Frame-Options: SAMEORIGIN') !== false);
    check('Referrer-Policy sent', stripos($h, 'Referrer-Policy: same-origin') !== false);
    check('nosniff sent', stripos($h, 'X-Content-Type-Options: nosniff') !== false);
    check('PHP version hidden', stripos($h, 'X-Powered-By') === false);

    echo "Cross-site writes\n";
    $post = function (string $path, array $body, array $extra) use ($base) {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $extra)]);
        $r = json_decode((string) curl_exec($ch), true) ?? [];
        $r['_status'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $r;
    };
    $login = ['username' => 'zz_test_admin', 'password' => $pw, 'portal' => 'admin'];
    $r = $post('/auth/login', $login, ['Origin: http://evil.example.com']);
    check('login from another site refused 403', $r['_status'] === 403 && ($r['code'] ?? '') === 'origin', json_encode($r));
    $r = $post('/auth/login', $login, ['Origin: http://localhost']);
    check('login from this site allowed', $r['_status'] === 200, json_encode($r));
    $r = $post('/auth/login', $login, []);
    check('login with no Origin (tools) allowed', $r['_status'] === 200, json_encode($r));
    $r = $post('/auth/register', ['fullName' => 'Zz Cross', 'username' => 'zz_test_cross'], ['Origin: http://evil.example.com']);
    check('register from another site refused', $r['_status'] === 403);

    echo "Register throttle\n";
    $c = new Client();
    $reg = fn(string $n) => $c->call('POST', '/auth/register', [
        'fullName' => "Zz Reg $n", 'username' => "zz_test_reg$n", 'email' => "zz_test_reg$n@example.test",
        'mobile' => '09171234' . str_pad($n, 3, '0', STR_PAD_LEFT), 'password' => $pw, 'role' => 'renter',
    ], false);
    $first = $reg('1');
    check('first sign-up works', $first['_status'] === 201, json_encode($first));
    $ip = (string) $pdo->query("SELECT ip_address FROM audit_log WHERE action='register' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('sign-up recorded the address', $ip !== '');
    $limit = 20;
    $ins = $pdo->prepare("INSERT INTO audit_log (user_id, action, ip_address) VALUES (NULL, 'register', ?)");
    for ($i = 0; $i < $limit; $i++) {
        $ins->execute([$ip]);
    }
    $blocked = $reg('2');
    check('too many sign-ups gets 429', $blocked['_status'] === 429 && ($blocked['code'] ?? '') === 'rate_limit', json_encode($blocked));
    $pdo->prepare("DELETE FROM audit_log WHERE action='register' AND user_id IS NULL AND created_at >= ?")->execute([$started]);
    $pdo->prepare("UPDATE audit_log SET created_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE action='register' AND ip_address = ? AND created_at >= ?")->execute([$ip, $started]);
    $again = $reg('3');
    check('sign-ups work again after the hour passes', $again['_status'] === 201, json_encode($again));

    echo "Backup and restore\n";
    $php = PHP_BINARY;
    $root = dirname(__DIR__);
    // Work in a private temp folder so the real vault is never touched, and always put
    // the live due_day back, even if a step below fails or throws.
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'valcity_test_' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0775, true);
    $prevBackupDir = getenv('VALCITY_BACKUP_DIR');
    putenv('VALCITY_BACKUP_DIR=' . $tmpDir);
    $origDue = $pdo->query("SELECT value FROM settings WHERE name='due_day'")->fetchColumn();
    $restoreDue = $pdo->prepare("UPDATE settings SET value = ? WHERE name = 'due_day'");
    try {
        exec(escapeshellarg($php) . ' ' . escapeshellarg($root . '/tools/backup.php') . ' 2>&1', $out, $code);
        $files = glob($tmpDir . '/valcity_*.sql') ?: [];
        check('backup runs', $code === 0 && count($files) === 1, implode(' | ', $out));
        $sql = $files ? (string) file_get_contents($files[0]) : '';
        check('backup holds the users table', str_contains($sql, 'CREATE TABLE `users`'));
        check('backup holds the admin row', str_contains($sql, "'admin'"));
        check('backup does not include a password in its header', !str_contains($sql, (string) ($cfg['db']['password'] ?: 'no-password-set')));

        // Round trip: change data, restore, see it come back.
        if ($files && $origDue !== false) {
            $sentinel = $origDue === '28' ? '27' : '28';
            $restoreDue->execute([$sentinel]);
            exec(escapeshellarg($php) . ' ' . escapeshellarg($root . '/tools/restore.php') . ' ' . escapeshellarg($files[0]) . ' --yes 2>&1', $out2, $code2);
            $due = (string) $pdo->query("SELECT value FROM settings WHERE name='due_day'")->fetchColumn();
            check('restore runs', $code2 === 0, implode(' | ', $out2));
            check('restore brings the old value back', $due === (string) $origDue, "due_day=$due, expected $origDue");
            check('restore saved a safety backup first', count(glob($tmpDir . '/valcity_*.sql') ?: []) >= 2);
        } else {
            check('restore round trip (skipped: no backup or no due_day setting)', false);
        }
        $exitMissing = 0;
        exec(escapeshellarg($php) . ' ' . escapeshellarg($root . '/tools/restore.php') . ' no_such_file.sql 2>&1', $o3, $exitMissing);
        check('restore refuses a missing file', $exitMissing !== 0);
    } finally {
        if ($origDue !== false) {
            $restoreDue->execute([$origDue]);
        }
        putenv($prevBackupDir === false ? 'VALCITY_BACKUP_DIR' : 'VALCITY_BACKUP_DIR=' . $prevBackupDir);
        foreach (glob($tmpDir . '/*') ?: [] as $f) { @unlink($f); }
        @rmdir($tmpDir);
    }

    echo "Backups are private\n";
    $ch = curl_init(str_replace('/api', '', $base) . '/backups/');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    check('backups folder is blocked', in_array((int) curl_getinfo($ch, CURLINFO_HTTP_CODE), [403, 404], true));
    curl_close($ch);
} finally {
    $cleanAll();
    echo "\n$passed passed, $failed failed\n";
    exit($failed > 0 ? 1 : 0);
}
