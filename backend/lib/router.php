<?php
declare(strict_types=1);

/*
 * Tiny router. Every route must say who may call it, so a role check
 * cannot be forgotten:
 *
 *   route('GET',  '/health', $fn, ['public' => true]);
 *   route('GET',  '/users',  $fn, ['roles' => ['admin']]);
 *   route('GET',  '/auth/me', $fn, ['roles' => true]);          // any signed-in user
 *
 * Other options:
 *   'csrf' => false       skip the CSRF check (sign-in and registration)
 *   'csrf' => 'optional'  check it only when a session exists (sign-out)
 *   'allow_password_change' => true   reachable while a password change is pending
 *
 * {name} in a path matches one segment and is passed to the handler.
 */

$GLOBALS['valcity_routes'] = [];

function route(string $method, string $pattern, callable $handler, array $opts = []): void
{
    if (empty($opts['public']) && !array_key_exists('roles', $opts)) {
        throw new LogicException("Route $method $pattern must say who may call it ('public' or 'roles').");
    }
    $regex = preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern);
    $GLOBALS['valcity_routes'][] = [strtoupper($method), '#^' . $regex . '$#', $handler, $opts];
}

/** The path after /api, whatever folder the site is served from. */
function request_path(): string
{
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $apiBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/api/index.php')), '/');
    if ($apiBase !== '' && str_starts_with($uri, $apiBase)) {
        $uri = substr($uri, strlen($apiBase));
    }
    return '/' . trim(rawurldecode($uri), '/');
}

function dispatch(): never
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $path = request_path();
    $pathMatched = false;

    foreach ($GLOBALS['valcity_routes'] as [$routeMethod, $regex, $handler, $opts]) {
        if (!preg_match($regex, $path, $matches)) {
            continue;
        }
        $pathMatched = true;
        if ($routeMethod !== $method) {
            continue;
        }

        $user = null;
        if (empty($opts['public'])) {
            $user = enforce_access($opts['roles'], !empty($opts['allow_password_change']));
        }

        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            same_origin_or_fail();
            $csrf = $opts['csrf'] ?? true;
            if ($csrf === true || ($csrf === 'optional' && current_user() !== null)) {
                csrf_check();
            }
        }

        $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
        $handler($params, $user);
        json_error('server', 'The route did not send an answer.', 500);
    }

    if ($pathMatched) {
        json_error('method', 'That request type is not allowed here.', 405);
    }
    json_error('not_found', 'There is nothing at ' . $path . '.', 404);
}
