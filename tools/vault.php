<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * Shared by backup.php and restore.php: where backups live and how to reach MySQL.
 * Nothing here is tied to one PC. The Backend Panel passes each PC's real values through
 * environment variables; run by hand, the defaults below are used.
 *
 *   VALCITY_BACKUP_DIR   folder for backups (default: LOCALAPPDATA\ValcityMarket\vault, hidden)
 *   VALCITY_MYSQLDUMP    full path to mysqldump.exe
 *   VALCITY_MYSQL        full path to mysql.exe
 *   VALCITY_DB_HOST / VALCITY_DB_PORT / VALCITY_DB_NAME / VALCITY_DB_USER / VALCITY_DB_PASS
 */

/** @return array<string, mixed> */
function valcity_panel_settings(): array
{
    $file = __DIR__ . DIRECTORY_SEPARATOR . 'backend_panel_settings.json';
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function valcity_vault_dir(): string
{
    $custom = getenv('VALCITY_BACKUP_DIR');
    if (!is_string($custom) || $custom === '') {
        $panelDir = valcity_panel_settings()['backup_dir'] ?? '';
        $custom = is_string($panelDir) ? trim($panelDir) : '';
    }
    $isDefault = $custom === '';
    if ($isDefault) {
        $base = getenv('LOCALAPPDATA');
        if (!is_string($base) || $base === '') {
            $base = getenv('HOME') ?: sys_get_temp_dir();
        }
        $dir = rtrim((string) $base, '\\/') . DIRECTORY_SEPARATOR . 'ValcityMarket' . DIRECTORY_SEPARATOR . 'vault';
    } else {
        $dir = rtrim($custom, '\\/');
    }
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fwrite(STDERR, "Cannot create the backup folder: $dir\n");
        exit(1);
    }
    if ($isDefault && DIRECTORY_SEPARATOR === '\\') {
        // Hidden + System: not shown in Explorer, only the panel opens it.
        @exec('attrib +h +s ' . escapeshellarg(dirname($dir)) . ' 2>&1');
        @exec('attrib +h +s ' . escapeshellarg($dir) . ' 2>&1');
    }
    return $dir;
}

/** @return array{host:string,port:int,name:string,user:string,password:string,timezone:string,db_timezone:string} */
function valcity_db(string $root): array
{
    $backend = $root . '/backend';
    $cfg = is_file($backend . '/config/config.example.php')
        ? require $backend . '/config/config.example.php'
        : ['db' => [], 'timezone' => 'Asia/Manila'];
    foreach (['config.local.php', 'config.production.php'] as $file) {
        if (is_file($backend . '/config/' . $file)) {
            $cfg = array_replace_recursive($cfg, require $backend . '/config/' . $file);
        }
    }
    $db = ($cfg['db'] ?? []) + ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'valcity_market', 'user' => 'root', 'password' => ''];

    // Fallback to backend_panel_settings.json (strictly below VALCITY_* env vars).
    // Never overwrite a configured password with an empty string from the panel defaults.
    $panel = valcity_panel_settings();
    foreach (['name' => 'db_name', 'user' => 'db_user', 'password' => 'db_password'] as $key => $panelKey) {
        $value = $panel[$panelKey] ?? null;
        if (is_string($value) && $value !== '') {
            $db[$key] = $value;
        }
    }

    $map = ['host' => 'VALCITY_DB_HOST', 'port' => 'VALCITY_DB_PORT', 'name' => 'VALCITY_DB_NAME', 'user' => 'VALCITY_DB_USER'];
    foreach ($map as $key => $env) {
        $value = getenv($env);
        if (is_string($value) && $value !== '') {
            $db[$key] = $value;
        }
    }
    $pass = getenv('VALCITY_DB_PASS');
    if ($pass !== false) {
        $db['password'] = $pass;
    }
    $db['host'] = (string) $db['host'];
    $db['name'] = (string) $db['name'];
    $db['user'] = (string) $db['user'];
    $db['password'] = (string) $db['password'];
    $db['port'] = (int) $db['port'];
    $db['timezone'] = (string) ($cfg['timezone'] ?? 'Asia/Manila');
    $db['db_timezone'] = (string) ($cfg['db_timezone'] ?? '+08:00');
    return $db;
}

/**
 * Runs a program WITHOUT a shell: the command is an argument array, so paths with spaces
 * (C:\Users\Some Name\...) never go through cmd.exe's quote handling.
 * $stdinFile is fed to the program as its standard input. Output and errors come back together.
 *
 * @param string[]             $command
 * @param array<string,string> $extraEnv
 * @return array{0:int,1:string} exit code and output
 */
function valcity_run(array $command, ?string $stdinFile = null, array $extraEnv = []): array
{
    $descriptors = [
        0 => $stdinFile === null ? ['pipe', 'r'] : ['file', $stdinFile, 'r'],
        1 => ['pipe', 'w'],
        2 => ['redirect', 1],
    ];
    $env = array_merge(getenv(), $extraEnv);
    $process = @proc_open($command, $descriptors, $pipes, null, $env);
    if (!is_resource($process)) {
        return [-1, 'Could not start ' . ($command[0] ?? 'the program') . '.'];
    }
    if (isset($pipes[0])) {
        fclose($pipes[0]);
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($process);
    return [$code, trim((string) $output)];
}

function valcity_binary(string $envName, string $exe): string
{
    $env = getenv($envName);
    if (is_string($env) && $env !== '' && is_file($env)) {
        return $env;
    }
    $candidates = [];
    $xamppDir = valcity_panel_settings()['xampp_dir'] ?? '';
    if (is_string($xamppDir) && trim($xamppDir) !== '') {
        $candidates[] = rtrim(trim($xamppDir), '\\/') . DIRECTORY_SEPARATOR . 'mysql' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $exe . '.exe';
    }
    $candidates[] = 'C:\\xampp\\mysql\\bin\\' . $exe . '.exe';
    $candidates[] = '/usr/bin/' . $exe;
    $candidates[] = '/usr/local/bin/' . $exe;
    foreach ($candidates as $path) {
        if (is_file($path)) {
            return $path;
        }
    }
    return $exe;
}
