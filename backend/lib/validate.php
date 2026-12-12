<?php
declare(strict_types=1);

/*
 * Input checks. Each one stops the request with a 422 whose "code" is the
 * form field, so the page can highlight the right input.
 */

function input_string(array $in, string $key, int $min, int $max, string $label, bool $required = true): string
{
    $value = $in[$key] ?? '';
    if (!is_string($value)) {
        json_error($key, "$label is not valid.", 422);
    }
    $value = trim($value);
    if ($value === '' && !$required) {
        return '';
    }
    $length = mb_strlen($value);
    if ($length < $min) {
        json_error($key, ($min <= 1 || $value === '') ? "$label is required." : "$label must be at least $min characters.", 422);
    }
    if ($length > $max) {
        json_error($key, "$label must be $max characters or fewer.", 422);
    }
    return $value;
}

function input_username(array $in, string $key = 'username'): string
{
    $value = strtolower(input_string($in, $key, 4, 50, 'Username'));
    if (!preg_match('/^[a-z0-9._-]+$/', $value)) {
        json_error($key, 'Username can only use letters, numbers, dots, dashes and underscores.', 422);
    }
    return $value;
}

function input_email(array $in, string $key = 'email', bool $required = false): ?string
{
    $value = strtolower(input_string($in, $key, 3, 120, 'Email', $required));
    if ($value === '') {
        return null;
    }
    if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
        json_error($key, 'Enter a valid email address.', 422);
    }
    return $value;
}

function input_mobile(array $in, string $key = 'mobile', bool $required = false): ?string
{
    $value = input_string($in, $key, 11, 20, 'Mobile number', $required);
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^09\d{9}$/', $value)) {
        json_error($key, 'Mobile number must look like 09XXXXXXXXX.', 422);
    }
    return $value;
}

/** A new password: 8 to 72 characters (bcrypt ignores everything after 72 bytes). */
function input_new_password(array $in, string $key = 'password'): string
{
    $value = $in[$key] ?? '';
    if (!is_string($value) || $value === '') {
        json_error($key, 'Password is required.', 422);
    }
    if (mb_strlen($value) < 8) {
        json_error($key, 'Password must be at least 8 characters.', 422);
    }
    if (strlen($value) > 72) {
        json_error($key, 'Password must be 72 characters or fewer.', 422);
    }
    return $value;
}
