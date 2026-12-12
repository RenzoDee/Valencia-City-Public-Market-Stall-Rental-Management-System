<?php
declare(strict_types=1);

/* Reading the request: the JSON body, the caller's address, the app's base path. */

function json_body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 1048577);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    if (strlen($raw) > 1048576) {
        json_error('body', 'That request is too large.', 413);
    }
    // Cross-site forms can only send text/plain or form types without a preflight; require real JSON.
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if (strpos($type, 'application/json') !== 0) {
        json_error('content_type', 'Send the request as application/json.', 415);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_error('body', 'The request could not be read. Send JSON.', 400);
    }
    return $data;
}

/** The caller's address as the web server sees it. Forwarded headers are not trusted. */
function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** URL path of the site root, e.g. "/valcity/" locally or "/" online. */
function app_base_path(): string
{
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/api/index.php');
    $root = dirname(dirname($script));
    return $root === '/' || $root === '.' || $root === '\\' ? '/' : rtrim($root, '/') . '/';
}

/**
 * A browser always names the page a write came from. If it names a different site, the
 * request is refused (a second wall behind the CSRF token). Tools without an Origin header pass.
 */
function same_origin_or_fail(): void
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return;
    }
    if ($origin === 'null') {
        // Sent by sandboxed iframes and some cross-site redirects; never by this app's own pages.
        json_error('origin', 'This request came from another site and was refused.', 403);
    }
    $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST) . ((($p = parse_url($origin, PHP_URL_PORT)) !== null) ? ':' . $p : ''));
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($originHost !== $host) {
        error_log('Refused cross-site request from ' . $origin . ' to ' . $host);
        json_error('origin', 'This request came from another site and was refused.', 403);
    }
}
