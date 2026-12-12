<?php
declare(strict_types=1);

/*
 * Loaded first by api/index.php: config, error handling, time zone and the
 * small helper files. Nothing here talks to the database yet.
 */

define('VALCITY_ROOT', dirname(__DIR__, 2));
define('VALCITY_BACKEND', dirname(__DIR__));

function valcity_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $defaults = require VALCITY_BACKEND . '/config/config.example.php';
    $localFile = VALCITY_BACKEND . '/config/config.local.php';
    $local = is_file($localFile) ? require $localFile : [];

    // An online host may carry config.production.php instead of config.local.php; it is applied last.
    $productionFile = VALCITY_BACKEND . '/config/config.production.php';
    if (is_file($productionFile)) {
        $production = require $productionFile;
        $local = array_replace_recursive($local, is_array($production) ? $production : []);
    }

    // Local values win; nested arrays (db, session) are merged key by key.
    $config = $defaults;
    foreach ($local as $key => $value) {
        $config[$key] = (is_array($value) && isset($config[$key]) && is_array($config[$key]))
            ? array_replace($config[$key], $value)
            : $value;
    }
    return $config;
}

$config = valcity_config();

date_default_timezone_set($config['timezone']);

// Errors never reach the browser unless debug is on; they always go to the log.
$logDir = VALCITY_BACKEND . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
// Keep the log from growing without end: past 2 MB it is renamed and a new one starts (last 3 kept).
$logFile = $logDir . '/php-error.log';
if (is_file($logFile) && filesize($logFile) > 2 * 1024 * 1024) {
    @unlink($logFile . '.3');
    @rename($logFile . '.2', $logFile . '.3');
    @rename($logFile . '.1', $logFile . '.2');
    @rename($logFile, $logFile . '.1');
}
ini_set('log_errors', '1');
ini_set('error_log', $logFile);
ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/response.php';
require_once __DIR__ . '/request.php';
require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/router.php';

set_exception_handler(function (Throwable $error): void {
    error_log($error::class . ': ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine());
    $debug = valcity_config()['debug'] ?? false;
    json_error(
        'server',
        $debug ? $error->getMessage() : 'Something went wrong on the server. Please try again.',
        500
    );
});
