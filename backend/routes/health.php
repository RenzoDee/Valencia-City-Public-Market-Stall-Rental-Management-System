<?php
declare(strict_types=1);

/* GET /api/health: is PHP up, and can it reach the database? */

route('GET', '/health', function (): void {
    $debug = (bool) (valcity_config()['debug'] ?? false);

    try {
        $pdo = db();
        $user = current_user();
        $detailed = $debug || ($user !== null && $user['role'] === 'admin');

        if ($detailed) {
            $row = $pdo->query('SELECT DATABASE() AS name, NOW() AS now_time')->fetch();
            $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
            $payload = [
                'ok'       => true,
                'db'       => 'connected',
                'database' => $row['name'],
                'tables'   => $tables,
                'php'      => PHP_VERSION,
                'time'     => date('Y-m-d H:i:s'),
                'timezone' => date_default_timezone_get(),
            ];
        } else {
            $pdo->query('SELECT 1')->fetchColumn();
            $payload = ['ok' => true, 'db' => 'connected'];
        }
    } catch (Throwable $error) {
        error_log('health check: ' . $error->getMessage());
        $payload = $debug
            ? [
                'ok'       => false,
                'db'       => 'unreachable',
                'message'  => $error->getMessage(),
                'php'      => PHP_VERSION,
                'time'     => date('Y-m-d H:i:s'),
                'timezone' => date_default_timezone_get(),
            ]
            : ['ok' => false, 'db' => 'unreachable'];
        json_send($payload, 503);
    }

    json_send($payload);
}, ['public' => true]);
