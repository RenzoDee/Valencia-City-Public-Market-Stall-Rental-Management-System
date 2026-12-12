<?php
declare(strict_types=1);

/*
 * Locked out of the admin account? Run this on the PC where the system lives:
 *
 *   C:\xampp\php\php.exe tools\reset_admin_password.php
 *
 * It lists the admin accounts, asks which one to reset, and sets its password to the
 * starting password ChangeMe123! with "must change password" turned on. The next sign-in
 * goes straight to the Change Password page, so the starting password works only once.
 * Failed sign-in attempts for that account are cleared too, so it is not locked out.
 * Command line only: it does nothing when opened in a browser.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/vault.php';

$cfg = valcity_db(dirname(__DIR__));
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['name']),
        $cfg['user'],
        $cfg['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    fwrite(STDERR, "Cannot reach the database. Start MySQL in the Backend Panel first.\n(" . $e->getMessage() . ")\n");
    exit(1);
}

$admins = $pdo->query("SELECT username, full_name, status FROM users WHERE role = 'admin' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
if (!$admins) {
    fwrite(STDERR, "No admin account exists. Import database/seed.sql to create the starting admin.\n");
    exit(1);
}

echo "Admin accounts:\n";
foreach ($admins as $i => $a) {
    printf("  %d. %s (%s, %s)\n", $i + 1, $a['username'], $a['full_name'], $a['status']);
}
$answer = count($admins) === 1 ? '1' : '';
if ($answer === '') {
    echo "Number of the account to reset: ";
    $answer = trim((string) fgets(STDIN));
}
$pick = $admins[((int) $answer) - 1] ?? null;
if (!$pick) {
    fwrite(STDERR, "No such number. Nothing was changed.\n");
    exit(1);
}

echo "Reset the password of \"{$pick['username']}\" to ChangeMe123! ? Type yes: ";
if (strtolower(trim((string) fgets(STDIN))) !== 'yes') {
    echo "Cancelled. Nothing was changed.\n";
    exit(0);
}

$pdo->beginTransaction();
$pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 1, status = 'Active' WHERE username = ? AND role = 'admin'")
    ->execute([password_hash('ChangeMe123!', PASSWORD_DEFAULT), $pick['username']]);
$pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$pick['username']]);
$pdo->commit();

echo "\nDone. Sign in to the Admin portal as \"{$pick['username']}\" with ChangeMe123!\n"
    . "You will be asked to choose a new password right away.\n";
