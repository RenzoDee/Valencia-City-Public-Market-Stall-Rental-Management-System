<?php
declare(strict_types=1);

/*
 * Puts a backup back. This REPLACES everything in the database.
 *   php tools\restore.php <full path of a backup file> [--yes]
 * The Backend Panel's "Restore backup" button runs this for you.
 * It asks you to type YES first (unless --yes is given), and saves a safety backup of the
 * current data before it starts.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/vault.php';

$source = $argv[1] ?? '';
if ($source === '' || !is_file($source)) {
    fwrite(STDERR, "Usage: php tools\\restore.php <backup file>\nBackups in the vault:\n");
    foreach (array_reverse(glob(valcity_vault_dir() . '/valcity_*.sql') ?: []) as $f) {
        fwrite(STDERR, '  ' . $f . "\n");
    }
    exit(1);
}

$db = valcity_db(dirname(__DIR__));

$yes = in_array('--yes', $argv, true);
if (!$yes) {
    echo 'This replaces ALL data in database "' . $db['name'] . '" with ' . basename($source) . ".\nType YES to continue: ";
    if (trim((string) fgets(STDIN)) !== 'YES') {
        echo "Cancelled. Nothing was changed.\n";
        exit(1);
    }
}

// Safety copy of what is there now.
[$safety, $safetyOutput] = valcity_run([PHP_BINARY, __DIR__ . '/backup.php', 'before-restore']);
if ($safetyOutput !== '') {
    echo $safetyOutput . "\n";
}
if ($safety !== 0) {
    fwrite(STDERR, "Could not save a safety backup first, so nothing was restored.\n");
    exit(1);
}

$mysql = valcity_binary('VALCITY_MYSQL', 'mysql');

// The backup file is the program's standard input, so no shell "<" redirect is needed.
[$code, $output] = valcity_run([
    $mysql, '--host=' . $db['host'], '--port=' . $db['port'], '--user=' . $db['user'],
    '--default-character-set=utf8mb4', $db['name'],
], $source, ['MYSQL_PWD' => $db['password']]);
if ($code !== 0) {
    fwrite(STDERR, "Restore FAILED.\n" . $output . "\nYour previous data is in the safety backup just saved.\n");
    exit(1);
}
echo "Restored from " . basename($source) . ".\n";
