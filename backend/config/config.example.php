<?php
/*
 * Copy this file to config.local.php and change the values for the PC or
 * host you are running on. config.local.php is never committed or uploaded
 * with the code; it is the only file that changes when the site goes online.
 */
return [
    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'name'     => 'valcity_market',
        'user'     => 'root',      // XAMPP default
        'password' => '',          // XAMPP default is empty
    ],
    'timezone'    => 'Asia/Manila',
    'db_timezone' => '+08:00',
    'debug'       => true,         // set false online: errors then go only to backend/logs/php-error.log
    'limits'      => [
        'register_per_hour_per_ip' => 20,   // sign-up requests one address may make per hour
    ],
    'session'     => [
        'name'         => 'VALCITYSESSID',
        'idle_minutes' => 30,
        'secure'       => false,   // set true once the site runs on HTTPS
    ],
];
