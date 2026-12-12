<?php
declare(strict_types=1);

/*
 * The only door into the backend. Every /api/... request lands here (see
 * api/.htaccess), so sessions, CSRF and role checks can run in one place.
 */

require __DIR__ . '/../backend/lib/bootstrap.php';

foreach (glob(VALCITY_BACKEND . '/routes/*.php') as $routeFile) {
    require $routeFile;
}

dispatch();
