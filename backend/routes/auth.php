<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/users.php';
require_once VALCITY_BACKEND . '/services/auth.php';

/* POST /api/auth/login: username (or email), password and the portal being used. */
route('POST', '/auth/login', function (): void {
    $in = json_body();
    $identifier = is_string($in['identifier'] ?? null) ? $in['identifier'] : ($in['username'] ?? '');
    $password   = $in['password'] ?? '';
    $portal     = $in['portal'] ?? '';

    if (!is_string($identifier) || !is_string($password) || !is_string($portal)) {
        json_error('credentials', 'Enter your username and password.', 400);
    }
    $identifier = strtolower(trim($identifier));
    if ($identifier === '' || $password === '') {
        json_error('credentials', 'Enter your username and password.', 400);
    }
    if (!in_array($portal, ['admin', 'staff', 'renter'], true)) {
        json_error('portal', 'Open the sign-in page of your portal.', 400);
    }

    $ip = client_ip();
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1');
    $stmt->execute([$identifier, $identifier]);
    $row = $stmt->fetch();

    // Canonicalize username/email to one lockout key so both identifiers share a single attempt budget.
    $lockKey = $row ? strtolower((string) $row['username']) : $identifier;
    $lock = login_lock_seconds($lockKey, $ip);
    if ($lock > 0) {
        header('Retry-After: ' . $lock);
        audit('login.locked', null, null, null, ['username' => substr($identifier, 0, 120)]);
        json_send(['ok' => false, 'code' => 'locked', 'message' => lock_message($lock), 'retryAfter' => $lock], 429);
    }

    $valid = password_verify($password, $row ? $row['password_hash'] : DUMMY_HASH) && $row;
    if (!$valid) {
        login_record_failure($lockKey, $ip);
        audit('login.failed', $row ? (int) $row['id'] : null, null, null, ['username' => substr($identifier, 0, 120)]);
        json_error('credentials', 'The username or password is incorrect.', 401);
    }

    // The password is right from here on, so specific reasons are safe to give.
    if ($row['role'] !== $portal) {
        audit('login.refused', (int) $row['id'], null, null, ['reason' => 'portal', 'portal' => $portal]);
        json_error('role', 'This account belongs to a different portal.', 403);
    }
    if ($row['status'] === 'Pending') {
        json_error('pending', 'Your account is waiting for approval by the market office.', 403);
    }
    if ($row['status'] !== 'Active') {
        json_error('inactive', 'This account is inactive. Contact the market office.', 403);
    }

    login_clear_failures($lockKey);
    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        $row['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([$row['password_hash'], $row['id']]);
    }
    db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$row['id']]);

    $session = session_sign_in($row);
    audit('login', (int) $row['id'], 'user', (int) $row['id'], ['portal' => $portal]);

    $tenantId = $row['role'] === 'renter' ? tenant_id_for_user((int) $row['id']) : null;
    json_ok(['user' => user_json($row, $tenantId), 'csrfToken' => $session['csrf']]);
}, ['public' => true, 'csrf' => false]);

/* POST /api/auth/logout: ends the session. Fine to call when already signed out. */
route('POST', '/auth/logout', function (): void {
    $user = current_user();
    if ($user !== null) {
        audit('logout', $user['id'], 'user', $user['id']);
    }
    session_end();
    json_ok();
}, ['public' => true, 'csrf' => 'optional']);

/* GET /api/auth/me: who is signed in. Pages call this on load. */
route('GET', '/auth/me', function (array $params, array $user): void {
    json_ok(['user' => $user, 'csrfToken' => csrf_token()]);
}, ['roles' => true, 'allow_password_change' => true]);

/* POST /api/auth/register: renter (or staff) sign-up. The account waits for approval. */
route('POST', '/auth/register', function (): void {
    $limit = (int) (valcity_config()['limits']['register_per_hour_per_ip'] ?? 20);
    $stmt = db()->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'register' AND ip_address = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $stmt->execute([client_ip()]);
    if ((int) $stmt->fetchColumn() >= $limit) {
        header('Retry-After: 3600');
        json_error('rate_limit', 'Too many sign-ups from this address. Try again in an hour.', 429);
    }
    $created = register_account(json_body());
    json_ok($created, [], 201);
}, ['public' => true, 'csrf' => false]);

/* POST /api/auth/password: change your own password. */
route('POST', '/auth/password', function (array $params, array $user): void {
    $in = json_body();
    $current = $in['currentPassword'] ?? '';
    if (!is_string($current) || $current === '') {
        json_error('currentPassword', 'Enter your current password.', 422);
    }
    $new = input_new_password($in, 'newPassword');

    $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$user['id']]);
    $hash = (string) $stmt->fetchColumn();

    if (!password_verify($current, $hash)) {
        audit('password.failed', $user['id'], 'user', $user['id']);
        json_error('currentPassword', 'Your current password is not correct.', 422);
    }
    if (hash_equals($current, $new)) {
        json_error('newPassword', 'Choose a password different from the current one.', 422);
    }

    $newHash = password_hash($new, PASSWORD_DEFAULT);
    db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
        ->execute([$newHash, $user['id']]);

    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['pw'] = session_password_stamp($newHash); // keeps this session; all others now fail the check
    unset($GLOBALS['valcity_user']);
    audit('password.change', $user['id'], 'user', $user['id']);
    json_ok(['csrfToken' => csrf_token()]);
}, ['roles' => true, 'allow_password_change' => true]);
