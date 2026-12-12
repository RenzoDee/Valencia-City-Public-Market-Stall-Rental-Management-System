<?php
/*
 * Settings for the ONLINE host. Copy this file into backend/config/ ON THE HOST (never locally), fill in the four
 * database values from the host's control panel, and leave the rest.
 * It is applied after config.local.php, so it wins on the host.
 * Do not put real passwords here if you keep a copy of the project elsewhere;
 * fill them in on the host itself.
 */
return [
    'db' => [
        'host'     => 'localhost',            // usually localhost; the host's panel says
        'port'     => 3306,
        'name'     => 'CHANGE_ME_database',
        'user'     => 'CHANGE_ME_user',
        'password' => 'CHANGE_ME_password',
    ],
    'debug'   => false,                       // errors go only to backend/logs/php-error.log
    'session' => [
        'secure' => true,                     // cookies only over HTTPS
    ],
];
