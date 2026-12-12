<?php
declare(strict_types=1);

/*
 * Server sessions, the signed-in user and CSRF.
 * The session holds only user_id, the CSRF token and the last-activity time.
 * Everything else about the user is read fresh from the database on each
 * request, so deactivating an account takes effect at once.
 */

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $cfg = valcity_config()['session'];
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) ((int) $cfg['idle_minutes'] * 60));
    session_name($cfg['name']);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => app_base_path(),
        'secure'   => (bool) $cfg['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    $idle = (int) $cfg['idle_minutes'] * 60;
    if (isset($_SESSION['last_activity']) && time() - (int) $_SESSION['last_activity'] > $idle) {
        session_end();
        session_start();
    }
}

/** Ends the session and removes the cookie. */
function session_end(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }
    $cfg = valcity_config()['session'];
    if (!headers_sent()) {
        setcookie($cfg['name'], '', [
            'expires'  => time() - 3600,
            'path'     => app_base_path(),
            'secure'   => (bool) $cfg['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    unset($GLOBALS['valcity_user']);
}

function user_json(array $row, ?int $tenantId): array
{
    return [
        'id'                 => (int) $row['id'],
        'fullName'           => $row['full_name'],
        'username'           => $row['username'],
        'email'              => $row['email'],
        'mobile'             => $row['mobile'],
        'role'               => $row['role'],
        'status'             => $row['status'],
        'tenantId'           => $tenantId,
        'mustChangePassword' => (bool) $row['must_change_password'],
    ];
}

function tenant_id_for_user(int $userId): ?int
{
    $stmt = db()->prepare('SELECT id FROM tenants WHERE user_id = ?');
    $stmt->execute([$userId]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int) $id;
}

/** Fingerprint of the stored password hash; a session is valid only while it still matches. */
function session_password_stamp(string $passwordHash): string
{
    return hash('sha256', $passwordHash);
}

/** Signed-in user (fresh from the database), or null. */
function current_user(): ?array
{
    if (array_key_exists('valcity_user', $GLOBALS)) {
        return $GLOBALS['valcity_user'];
    }

    // No session cookie means nobody is signed in; do not start a session just for that.
    $cfg = valcity_config()['session'];
    if (session_status() !== PHP_SESSION_ACTIVE && !isset($_COOKIE[$cfg['name']])) {
        return $GLOBALS['valcity_user'] = null;
    }

    session_boot();
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return $GLOBALS['valcity_user'] = null;
    }

    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if (!$row || $row['status'] !== 'Active') {
        session_end();
        return $GLOBALS['valcity_user'] = null;
    }

    // A password change or admin reset ends every other session of this account.
    if (!hash_equals(session_password_stamp((string) $row['password_hash']), (string) ($_SESSION['pw'] ?? ''))) {
        session_end();
        return $GLOBALS['valcity_user'] = null;
    }

    $_SESSION['last_activity'] = time();
    $user = user_json($row, $row['role'] === 'renter' ? tenant_id_for_user($userId) : null);
    return $GLOBALS['valcity_user'] = $user;
}

/** Starts a fresh signed-in session for a user (call only after the password is verified). */
function session_sign_in(array $row): array
{
    session_boot();
    session_regenerate_id(true);
    $_SESSION = [
        'user_id'       => (int) $row['id'],
        'csrf'          => bin2hex(random_bytes(32)),
        'last_activity' => time(),
        'pw'            => session_password_stamp((string) $row['password_hash']),
    ];
    unset($GLOBALS['valcity_user']);
    return $_SESSION;
}

function csrf_token(): string
{
    session_boot();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): void
{
    session_boot();
    $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $real = (string) ($_SESSION['csrf'] ?? '');
    if ($real === '' || $sent === '' || !hash_equals($real, $sent)) {
        json_error('csrf', 'Your session check failed. Refresh the page and try again.', 403);
    }
}

/**
 * Role gate used by the router. $roles is true (any signed-in user) or a
 * list of allowed roles. Returns the signed-in user.
 */
function enforce_access(array|bool $roles, bool $allowPasswordChange): array
{
    $user = current_user();
    if ($user === null) {
        json_error('auth', 'Please sign in to continue.', 401);
    }
    if ($user['mustChangePassword'] && !$allowPasswordChange) {
        json_error('password_change', 'You must choose a new password before continuing.', 403);
    }
    if (is_array($roles) && !in_array($user['role'], $roles, true)) {
        json_error('forbidden', 'You do not have access to this.', 403);
    }
    return $user;
}
