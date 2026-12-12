<?php
declare(strict_types=1);

/* Sign-in rules: the password check, the failed-attempt lock and registration. */

const LOGIN_MAX_FAILS_PER_USER = 5;
const LOGIN_MAX_FAILS_PER_IP   = 20;
const LOGIN_WINDOW_MINUTES     = 15;

// A real bcrypt hash of a throwaway password. Checked when the username does not
// exist, so a wrong user takes as long as a wrong password and the two look alike.
const DUMMY_HASH = '$2y$10$w9/7hG.qbpeiySUlLvXi3.FGbONU2RIqdfNyYFd70/LCiaHZfefke';

/** Seconds left on a lock for this username or address; 0 when not locked. */
function login_lock_seconds(string $username, string $ip): int
{
    $window = LOGIN_WINDOW_MINUTES * 60;
    $checks = [
        ['username', $username, LOGIN_MAX_FAILS_PER_USER],
        ['ip_address', $ip, LOGIN_MAX_FAILS_PER_IP],
    ];
    $wait = 0;
    // Failures are stored cut to 120 characters (login_attempts.username), so look them up the same way.
    $checks[0][1] = substr($username, 0, 120);

    foreach ($checks as [$column, $value, $limit]) {
        $stmt = db()->prepare(
            "SELECT attempted_at FROM login_attempts
             WHERE $column = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL " . LOGIN_WINDOW_MINUTES . " MINUTE)
             ORDER BY attempted_at DESC LIMIT $limit"
        );
        $stmt->execute([$value]);
        $times = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($times) >= $limit) {
            // The lock ends when the oldest of these failures leaves the window.
            $wait = max($wait, strtotime((string) end($times)) + $window - time());
        }
    }
    return max(0, $wait);
}

function login_record_failure(string $username, string $ip): void
{
    $pdo = db();
    $stmt = $pdo->prepare('INSERT INTO login_attempts (username, ip_address) VALUES (?, ?)');
    $stmt->execute([substr($username, 0, 120), $ip]);

    if (random_int(1, 50) === 1) {
        try {
            $pdo->exec('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)');
        } catch (Throwable $e) {
            // Best-effort pruning; never interrupt the auth response.
        }
    }
}

function login_clear_failures(string $username): void
{
    $stmt = db()->prepare('DELETE FROM login_attempts WHERE username = ?');
    $stmt->execute([substr($username, 0, 120)]);
}

function lock_message(int $seconds): string
{
    $minutes = max(1, (int) ceil($seconds / 60));
    return "Too many wrong tries. Please wait $minutes minute" . ($minutes === 1 ? '' : 's') . ' and try again.';
}

/**
 * Self-registration: always a Pending renter account. Only stall applicants sign themselves
 * up; staff accounts are created by an admin under Users Management, so a stranger can never
 * ask to be a cashier.
 */
function register_account(array $in): array
{
    $role = $in['role'] ?? 'renter';
    if ($role !== 'renter') {
        json_error('role', 'Only stall renters can sign up here. Staff accounts are created by the market office.', 422);
    }
    $created = create_account($in, 'Pending', ['renter']);
    audit('register', $created['id'], 'user', $created['id'], ['role' => $created['role']]);
    return $created;
}
