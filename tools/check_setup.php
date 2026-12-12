<?php
declare(strict_types=1);

/*
 * Security and setup checklist. Two ways to run it:
 *
 *   Where the site lives (this PC, or the online host):
 *     php tools/check_setup.php [site address]
 *     Checks the local settings, the database, the folders AND what the browser can reach.
 *
 *   From any other computer, to audit a site that is online:
 *     php tools/check_setup.php --remote https://myshop.example.com
 *     Checks only what the outside world can see (HTTPS, blocked files, headers). It does not
 *     read this PC's settings or database, which say nothing about the remote site.
 *
 * Default address is http://localhost/valcity. Prints PASS / WARN / FAIL for each item.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/vault.php';

define('VALCITY_BACKEND', dirname(__DIR__) . '/backend');
$cfg = require VALCITY_BACKEND . '/config/config.example.php';
foreach (['config.local.php', 'config.production.php'] as $file) {
    if (is_file(VALCITY_BACKEND . '/config/' . $file)) {
        $cfg = array_replace_recursive($cfg, require VALCITY_BACKEND . '/config/' . $file);
    }
}
$flags = array_filter(array_slice($argv, 1), static fn ($a) => str_starts_with($a, '--'));
$words = array_values(array_filter(array_slice($argv, 1), static fn ($a) => !str_starts_with($a, '--')));
$remote = in_array('--remote', $flags, true);
if ($remote && $words === []) {
    fwrite(STDERR, "--remote needs the site address, e.g. php tools/check_setup.php --remote https://myshop.example.com\n");
    exit(2);
}
$site = rtrim($words[0] ?? 'http://localhost/valcity', '/');
$online = !preg_match('#^https?://(localhost|127\.0\.0\.1)#', $site);

$fails = 0;
$warns = 0;
function item(string $level, string $text): void
{
    global $fails, $warns;
    $level === 'FAIL' && $fails++;
    $level === 'WARN' && $warns++;
    echo str_pad($level, 5) . '  ' . $text . "\n";
}

function fetch(string $url, string $method = 'GET'): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false]);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [$status, substr($raw, 0, $size), substr($raw, $size)];
}

echo "Checking $site\n\n";

/* ---- settings, database and folders: only where the site lives ---- */
if ($remote) {
    echo "Remote audit: this PC's own settings, database and folders are not checked.\n"
        . "Run the script WITHOUT --remote on the host itself to check debug, the database user and the admin password.\n\n";
    str_starts_with($site, 'https://') ? item('PASS', 'site address uses HTTPS') : item('FAIL', 'site address is not HTTPS');
} else {
$cfg['debug'] ? item($online ? 'FAIL' : 'WARN', 'debug is ON: turn it off online (error details would reach visitors)') : item('PASS', 'debug is off');
if ($online) {
    $cfg['session']['secure'] ? item('PASS', 'session cookie is HTTPS-only') : item('FAIL', 'session.secure is false: set it true once the site is on HTTPS');
    str_starts_with($site, 'https://') ? item('PASS', 'site address uses HTTPS') : item('FAIL', 'site address is not HTTPS');
    $cfg['db']['password'] === '' || $cfg['db']['user'] === 'root'
        ? item('FAIL', 'database uses root or an empty password: use the host\'s own database user')
        : item('PASS', 'database user is not root and has a password');
} else {
    item('PASS', 'running locally (HTTPS and database-user checks apply only online)');
}

/* ---- database and the built-in admin ---- */
try {
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['db']['host'], $cfg['db']['port'], $cfg['db']['name']),
        $cfg['db']['user'], $cfg['db']['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    item('PASS', 'database connection works');
    // The starting account is called "admin", but the owner may rename it, so look at every active admin.
    $admins = $pdo->query("SELECT username, password_hash FROM users WHERE role = 'admin' AND status = 'Active'")->fetchAll(PDO::FETCH_ASSOC);
    $defaultPw = array_values(array_filter($admins, static fn ($a) => password_verify('ChangeMe123!', (string) $a['password_hash'])));
    if (!$admins) {
        item('FAIL', 'no active admin account found: import database/seed.sql');
    } elseif ($defaultPw) {
        item($online ? 'FAIL' : 'WARN', 'admin "' . $defaultPw[0]['username'] . '" still has the starting password ChangeMe123!: sign in and change it');
    } else {
        item('PASS', count($admins) . ' admin account(s) found; none uses the starting password');
    }
    $weak = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'")->fetchColumn();
    $weak === 0 ? item('PASS', 'no leftover test accounts') : item('FAIL', "$weak leftover test account(s) named zz_test_*: delete them");
} catch (Throwable $e) {
    item('FAIL', 'database connection failed: ' . $e->getMessage());
}

/* ---- folders ---- */
$logDir = VALCITY_BACKEND . '/logs';
is_dir($logDir) && is_writable($logDir) ? item('PASS', 'logs folder is writable') : item('FAIL', 'backend/logs is missing or not writable');
// Backups live in the vault (see tools/vault.php), not in the project's backups/ folder.
$latest = glob(valcity_vault_dir() . '/valcity_*.sql') ?: [];
if ($latest) {
    // Newest by file time: names like valcity_before-restore_... do not sort by date.
    usort($latest, static fn ($a, $b) => filemtime($b) <=> filemtime($a));
    $age = (time() - filemtime($latest[0])) / 86400;
    $age <= 7 ? item('PASS', 'a backup exists from the last 7 days') : item('WARN', 'newest backup is ' . (int) $age . ' days old: run Backup Database.bat');
} else {
    item('WARN', 'no backup yet: run Backup Database.bat');
}
}

/* ---- what the browser can reach ---- */
foreach (['backend/config/config.example.php', 'backend/logs/php-error.log', 'database/schema.sql', 'database/seed.sql', 'tests/auth_test.php', 'tools/backup.php', 'backups/', 'deploy/config.production.php', 'Backup%20Database.bat', 'Backend%20Panel.bat', '.htaccess'] as $path) {
    [$status] = fetch($site . '/' . $path);
    in_array($status, [403, 404], true) ? item('PASS', "not downloadable: /$path") : item('FAIL', "/$path answers $status: it must be blocked");
}
[$status, $headers, $body] = fetch($site . '/shared/');
$status === 200 && stripos($body, 'Index of') !== false ? item('FAIL', 'folder listing is on (/shared/)') : item('PASS', 'folder listing is off');

[$status, $headers] = fetch($site . '/api/auth/me');
$status === 401 ? item('PASS', 'API answers (signed-out check returned 401)') : item('FAIL', "API check returned $status instead of 401");
foreach (['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => '', 'Referrer-Policy' => ''] as $name => $value) {
    stripos($headers, $name . ':') !== false ? item('PASS', "API sends $name") : item('FAIL', "API is missing the $name header");
}
stripos($headers, 'X-Powered-By') === false ? item('PASS', 'PHP version is not advertised') : item('WARN', 'X-Powered-By header shows the PHP version');
if ($online) {
    [$status, $headers] = fetch(preg_replace('#^https:#', 'http:', $site) . '/api/auth/me');
    in_array($status, [301, 302, 308], true) ? item('PASS', 'http:// redirects to https://') : item('WARN', 'http:// does not redirect to https:// (see the end of .htaccess)');
}

echo "\n" . ($fails === 0 ? 'No failures' : "$fails FAIL") . ", $warns warning(s).\n";
exit($fails === 0 ? 0 : 1);
