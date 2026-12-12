<?php
declare(strict_types=1);

/* JSON answers. Success: {ok:true,...}. Failure: {ok:false, code, message}. */

function json_send(array $body, int $status = 200): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        header_remove('X-Powered-By');
    }
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function json_ok(mixed $data = null, array $extra = [], int $status = 200): never
{
    $body = ['ok' => true];
    if ($data !== null) {
        $body['data'] = $data;
    }
    json_send($body + $extra, $status);
}

function json_error(string $code, string $message, int $status = 400): never
{
    json_send(['ok' => false, 'code' => $code, 'message' => $message], $status);
}
