<?php
declare(strict_types=1);

/*
 * Saves the whole database into the hidden backup vault (see vault.php) and keeps the newest
 * 30 automatic backups plus the newest 30 manual / safety backups.
 *   php tools\backup.php [label]        label: auto, before-restore, or empty for a manual backup
 * Works with no web server; it only needs MySQL running.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/vault.php';

$db = valcity_db(dirname(__DIR__));
date_default_timezone_set($db['timezone']);
$dump = valcity_binary('VALCITY_MYSQLDUMP', 'mysqldump');
$dir = valcity_vault_dir();

$label = preg_replace('/[^a-z-]/', '', strtolower($argv[1] ?? ''));
$prefix = $dir . '/valcity_' . ($label !== '' ? $label . '_' : '') . date('Y-m-d_His');
$file = $prefix . '.sql';
// Never overwrite an existing backup.
for ($n = 2; is_file($file); $n++) {
    $file = $prefix . '_' . $n . '.sql';
}

[$code, $output] = valcity_run([
    $dump, '--host=' . $db['host'], '--port=' . $db['port'], '--user=' . $db['user'],
    '--single-transaction', '--routines', '--default-character-set=utf8mb4',
    '--result-file=' . $file, $db['name'],
], null, ['MYSQL_PWD' => $db['password']]);

if ($code !== 0 || !is_file($file) || filesize($file) < 500) {
    @unlink($file);
    fwrite(STDERR, "Backup FAILED.\n" . $output . "\n");
    exit(1);
}

// Retention: automatic backups and everything else are trimmed separately.
$all = glob($dir . '/valcity_*.sql') ?: [];
usort($all, static fn ($a, $b) => filemtime($b) <=> filemtime($a));
$auto = $other = 0;
foreach ($all as $old) {
    $isAuto = str_starts_with(basename($old), 'valcity_auto_');
    if ($isAuto ? ++$auto > 30 : ++$other > 30) {
        @unlink($old);
    }
}

echo 'Backup saved: ' . basename($file) . ' (' . number_format(filesize($file) / 1024, 1) . " KB)\n";
