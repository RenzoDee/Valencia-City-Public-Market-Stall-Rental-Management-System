<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * Forward-only migration runner.
 *
 *   php tools/migrate.php             apply pending migrations (backs up first)
 *   php tools/migrate.php --status    list applied / pending / modified
 *   php tools/migrate.php --dry-run   show what would run, change nothing
 *   php tools/migrate.php --no-backup skip the automatic backup (not recommended)
 *
 * Files: database/migrations/NNN_name.sql, applied in numeric order, once each.
 * The SHA-256 of every applied file is stored; if an applied file is edited later the
 * runner refuses to continue. Needs the database itself to exist (created by the panel / setup).
 */

require __DIR__ . '/vault.php';

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$status = in_array('--status', $args, true);
$dry = in_array('--dry-run', $args, true);
$noBackup = in_array('--no-backup', $args, true);

$cfg = valcity_db($root);
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['name']),
        $cfg['user'],
        $cfg['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    fwrite(STDERR, 'Cannot connect to the database: ' . $e->getMessage() . "\n");
    exit(1);
}

// Same session time zone as the website, so DEFAULT CURRENT_TIMESTAMP and NOW() in a migration
// agree with what the app writes.
$pdo->exec('SET time_zone = ' . $pdo->quote($cfg['db_timezone']));

$pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
  version     VARCHAR(10)  NOT NULL,
  name        VARCHAR(120) NOT NULL,
  checksum    CHAR(64)     NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  applied_by  VARCHAR(80)  NOT NULL DEFAULT '',
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$applied = [];
foreach ($pdo->query('SELECT version, name, checksum FROM schema_migrations') as $row) {
    $applied[$row['version']] = $row;
}

$files = glob($root . '/database/migrations/*.sql') ?: [];
sort($files, SORT_STRING);
$pending = [];
$modified = [];
foreach ($files as $file) {
    if (!preg_match('/^(\d{3})_(.+)\.sql$/', basename($file), $m)) {
        continue;
    }
    $sum = hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents($file)));
    if (isset($applied[$m[1]])) {
        if ($applied[$m[1]]['checksum'] !== $sum) {
            $modified[] = basename($file);
        }
        continue;
    }
    $pending[] = ['version' => $m[1], 'name' => $m[2], 'file' => $file, 'sum' => $sum];
}

if ($status) {
    foreach ($applied as $v => $row) {
        echo "applied   $v {$row['name']}\n";
    }
    foreach ($pending as $p) {
        echo "pending   {$p['version']} {$p['name']}\n";
    }
    foreach ($modified as $f) {
        echo "MODIFIED  $f (edited after it was applied)\n";
    }
    exit($modified ? 2 : 0);
}

if ($modified) {
    fwrite(STDERR, "Refusing to run: applied migration(s) were edited: " . implode(', ', $modified) . "\n");
    exit(2);
}
if (!$pending) {
    echo "Database is up to date.\n";
    exit(0);
}
if ($dry) {
    foreach ($pending as $p) {
        echo "would apply {$p['version']} {$p['name']}\n";
    }
    exit(0);
}

// Safety copy first (skipped on a brand-new empty database).
$tables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'schema_migrations'")->fetchColumn();
if (!$noBackup && $tables > 0) {
    echo "Backing up before migrating...\n";
    [$code, $backupOutput] = valcity_run([PHP_BINARY, __DIR__ . DIRECTORY_SEPARATOR . 'backup.php', 'pre-migrate']);
    echo $backupOutput === '' ? '' : $backupOutput . "\n";
    if ($code !== 0) {
        fwrite(STDERR, "Backup failed; nothing was changed. Fix the backup or pass --no-backup.\n");
        exit(1);
    }
}

/**
 * Splits a .sql file into statements. Aware of quotes ('...', "...", `...`, with backslash and
 * doubled-quote escapes), so a ';' inside a string literal does not end a statement, and it drops
 * -- and # line comments and block comments. No DELIMITER / stored-procedure support.
 *
 * @return string[]
 */
function valcity_statements(string $sql): array
{
    $sql = str_replace("\r\n", "\n", $sql);
    $length = strlen($sql);
    $out = [];
    $current = '';
    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';

        if ($char === "'" || $char === '"' || $char === '`') {
            $current .= $char;
            for ($i++; $i < $length; $i++) {
                $current .= $sql[$i];
                if ($sql[$i] === chr(92) &&$char !== '`' && $i + 1 < $length) {
                    $current .= $sql[++$i];
                } elseif ($sql[$i] === $char) {
                    if ($i + 1 < $length && $sql[$i + 1] === $char) {
                        $current .= $sql[++$i]; // doubled quote stays inside the string
                    } else {
                        break;
                    }
                }
            }
            continue;
        }
        if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2])))) {
            while ($i < $length && $sql[$i] !== "\n") {
                $i++;
            }
            $current .= "\n";
            continue;
        }
        if ($char === '/' && $next === '*' && ($i + 2 >= $length || $sql[$i + 2] !== '!')) {
            $end = strpos($sql, '*/', $i + 2);
            $i = $end === false ? $length : $end + 1;
            $current .= ' ';
            continue;
        }
        if ($char === ';') {
            if (trim($current) !== '') {
                $out[] = trim($current);
            }
            $current = '';
            continue;
        }
        $current .= $char;
    }
    if (trim($current) !== '') {
        $out[] = trim($current);
    }
    return $out;
}

$who = (string) (getenv('USERNAME') ?: getenv('USER') ?: 'cli');
foreach ($pending as $p) {
    echo "Applying {$p['version']} {$p['name']} ... ";
    try {
        foreach (valcity_statements((string) file_get_contents($p['file'])) as $stmt) {
            $pdo->exec($stmt);
        }
        $ins = $pdo->prepare('INSERT INTO schema_migrations (version, name, checksum, applied_by) VALUES (?, ?, ?, ?)');
        $ins->execute([$p['version'], $p['name'], $p['sum'], $who]);
        echo "ok\n";
    } catch (PDOException $e) {
        echo "FAILED\n";
        fwrite(STDERR, $e->getMessage() . "\nStopped. Earlier migrations stay applied; fix this file and run again.\n");
        exit(1);
    }
}
echo "Done.\n";
