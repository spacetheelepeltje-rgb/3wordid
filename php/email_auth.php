<?php
/*
 * Email + password accounts (google_users with auth_provider 'password').
 * The ONE place that creates and checks them; used by login/email_register.php,
 * login/email_login.php and bumperchat/claim.php.
 *
 * The caller checks its own CSRF token (and, for registration, botcheck_failed()) first.
 * Both functions return ['user_id' => int, 'error' => lang key or ''] and never start the
 * session themselves: on success the caller runs establish_user_session().
 * Sign-in accepts an email, a 3WordID or a licence plate, always with the same
 * account password (password_hash / password_verify). Email is stored encrypted
 * at rest (php/pii_store.php) with a keyed lookup hash; the legacy md5 in the
 * email column is kept as a fallback. No verification email is sent (same as before).
 * Unknown identifier and wrong password share one generic error (no enumeration).
 * There is no login rate-limit table on this path (same as before); no IPs are stored.
 */

if (!defined('EMAIL_PW_MIN')) { define('EMAIL_PW_MIN', 10); }

/** New email + password account. Errors: reg.bad_email, reg.short, reg.mismatch, reg.exists, reg.google, reg.failed */
function email_auth_register($conn, string $email, string $password, string $confirm): array
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['user_id' => 0, 'error' => 'reg.bad_email'];
    }
    if (strlen($password) < EMAIL_PW_MIN) {
        return ['user_id' => 0, 'error' => 'reg.short'];
    }
    if ($password !== $confirm) {
        return ['user_id' => 0, 'error' => 'reg.mismatch'];
    }

    $email_hash = md5($email);
    $existing_id = function_exists('email_store_find_id') ? email_store_find_id($conn, $email) : 0;
    $existing = null;
    if ($existing_id > 0) {
        $stmt = $conn->prepare('SELECT id, password_hash FROM google_users WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $existing_id);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } else {
        $email_hash = md5($email);
        $stmt = $conn->prepare('SELECT id, password_hash FROM google_users WHERE email = ? LIMIT 1');
        $stmt->bind_param('s', $email_hash);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    if ($existing && !empty($existing['password_hash'])) {
        return ['user_id' => 0, 'error' => 'reg.exists'];
    }
    if ($existing) {
        return ['user_id' => 0, 'error' => 'reg.google'];
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $token = bin2hex(random_bytes(32));
    $provider = 'password';
    $verified = 0;
    $empty = '';

    $ins = $conn->prepare(
        'INSERT INTO google_users
            (email, password_hash, first_name, last_name, gender, full_name, picture, verifiedEmail, token, auth_provider)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ins->bind_param('sssssssiss', $email_hash, $hash, $empty, $empty, $empty, $empty, $empty, $verified, $token, $provider);

    if ($ins->execute()) {
        $user_id = (int) $ins->insert_id;
        $ins->close();
        return ['user_id' => $user_id, 'error' => ''];
    }
    return ['user_id' => 0, 'error' => 'reg.failed'];
}

/**
 * New account with a password and no email address (Bumperchat "password only": the plate is
 * the login). google_users.email is NOT NULL and UNIQUE, so it holds a random placeholder that
 * is not an address and cannot match any email lookup (md5 of an address, or a hash of it).
 * Adding an email later (bumperchat/account.php) replaces the placeholder.
 * Errors: reg.short, reg.failed.
 */
function email_auth_register_no_email($conn, string $password): array
{
    if (strlen($password) < EMAIL_PW_MIN) {
        return ['user_id' => 0, 'error' => 'reg.short'];
    }
    $placeholder = 'noemail:' . bin2hex(random_bytes(16));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $token = bin2hex(random_bytes(32));
    $provider = 'password';
    $verified = 0;
    $empty = '';

    try {
        $ins = $conn->prepare(
            'INSERT INTO google_users
                (email, password_hash, first_name, last_name, gender, full_name, picture, verifiedEmail, token, auth_provider)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->bind_param('sssssssiss', $placeholder, $hash, $empty, $empty, $empty, $empty, $empty, $verified, $token, $provider);
        if ($ins->execute()) {
            $user_id = (int) $ins->insert_id;
            $ins->close();
            return ['user_id' => $user_id, 'error' => ''];
        }
    } catch (Throwable $e) {
        error_log('email_auth_register_no_email: insert failed');
    }
    return ['user_id' => 0, 'error' => 'reg.failed'];
}

/**
 * Name typed on the Bumperchat "Create account" screen: whitespace collapsed, control characters
 * removed, at most 50 characters. '' when nothing usable was typed.
 */
function email_auth_clean_name(string $raw): string
{
    $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $raw)));
    return trim(mb_substr($name, 0, 50));
}

/**
 * Save the name typed at sign-up in google_users.first_name (the same column Google sign-in fills).
 * Only for a password account that was just created: an empty name changes nothing, and a Google
 * name is never overwritten (Google accounts do not go through the password form).
 */
function email_auth_set_first_name($conn, int $user_id, string $raw): bool
{
    $name = email_auth_clean_name($raw);
    if ($user_id < 1 || $name === '') {
        return false;
    }
    try {
        $stmt = $conn->prepare("UPDATE google_users SET first_name = ? WHERE id = ? AND auth_provider = 'password'");
        $stmt->bind_param('si', $name, $user_id);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool) $ok;
    } catch (Throwable $e) {
        error_log('email_auth_set_first_name failed');
        return false;
    }
}

/** One password_verify when no hash was found, so timing is similar to a real check. */
function email_auth_dummy_verify(string $password): void
{
    static $dummy = null;
    if ($dummy === null) {
        $dummy = password_hash('not-a-real-password-' . bin2hex(random_bytes(4)), PASSWORD_DEFAULT);
    }
    password_verify($password, $dummy);
}

/** True when $raw is an email address (the email login path). */
function email_auth_is_email(string $raw): bool
{
    $email = strtolower(trim($raw));
    return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);
}

/**
 * If $raw is exactly three letter/digit groups (spaces, dashes, dots or commas
 * between them), return the normalised 3WordID ("ab 123 c", "red blue fox").
 * Otherwise ''.
 */
function email_auth_three_tokens(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $parts = preg_split('/[^A-Za-z0-9]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts) || count($parts) !== 3) {
        return '';
    }
    $words = strtolower(implode(' ', $parts));
    if (function_exists('bumperchat_normalize_words')) {
        return bumperchat_normalize_words($words);
    }
    return preg_match('/^[a-z0-9]+ [a-z0-9]+ [a-z0-9]+$/', $words) ? $words : '';
}

/** Load plate helpers when this file is used from login/email_login.php (no functions.php). */
function email_auth_load_plate_helpers(): void
{
    if (function_exists('bumperchat_plate_to_words')) {
        return;
    }
    $file = __DIR__ . '/bumperchat.php';
    if (is_file($file)) {
        require_once $file;
    }
}

/**
 * Normalised 3WordID strings this identifier could mean: the three-token
 * reading, plus every official (or otherwise unique) plate reading.
 * $country, when set, restricts plate conversion to that country.
 *
 * @return list<string>
 */
function email_auth_identifier_words(string $raw, string $country = '', string $region = ''): array
{
    $raw = trim($raw);
    $found = [];
    $add = static function (string $words) use (&$found): void {
        if ($words !== '' && !in_array($words, $found, true)) {
            $found[] = $words;
        }
    };
    $add(email_auth_three_tokens($raw));

    email_auth_load_plate_helpers();
    if (!function_exists('bumperchat_plate_to_words') || !function_exists('bumperchat_country')) {
        return $found;
    }

    $country = strtoupper(trim($country));
    $region = strtoupper(trim($region));
    $codes = [];
    if ($country !== '' && bumperchat_country($country)) {
        $codes = [$country];
    } else {
        $official = function_exists('bumperchat_infer_official_countries')
            ? bumperchat_infer_official_countries($raw, $region)
            : [];
        $codes = $official !== []
            ? $official
            : (function_exists('bumperchat_infer_countries') ? bumperchat_infer_countries($raw, $region) : []);
    }
    foreach ($codes as $code) {
        $entry = bumperchat_country((string) $code);
        if (!$entry) {
            continue;
        }
        if (!empty($entry['regions']) && $region === '') {
            continue;
        }
        $plate = function_exists('bumperchat_format_plate')
            ? bumperchat_format_plate($entry, $raw, $region)
            : $raw;
        $add(bumperchat_plate_to_words($entry, $plate, $region));
    }
    return $found;
}

/**
 * Owning account ids for these 3WordIDs. Never logs the words. Missing
 * tables or columns return [] (login then uses the generic error).
 *
 * @param list<string> $words_list
 * @return list<int>
 */
function email_auth_user_ids_for_words($conn, array $words_list): array
{
    $ids = [];
    if (!$conn || $words_list === []) {
        return $ids;
    }
    try {
        $stmt = $conn->prepare('SELECT user_id FROM 3wordid WHERE threeword = ?');
        if (!$stmt) {
            return $ids;
        }
        foreach ($words_list as $words) {
            if (!is_string($words) || $words === '') {
                continue;
            }
            $stmt->bind_param('s', $words);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $id = (int) ($row['user_id'] ?? 0);
                if ($id > 0 && !in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('email_auth_user_ids_for_words: lookup failed');
    }
    return $ids;
}

/** 0 unless $ids is exactly one positive account id (collisions are rejected). */
function email_auth_unique_user_id(array $ids): int
{
    $clean = [];
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0 && !in_array($id, $clean, true)) {
            $clean[] = $id;
        }
    }
    return count($clean) === 1 ? $clean[0] : 0;
}

/**
 * Optional country list for the login form (plates that fit more than one
 * country). Empty option means "not needed / automatic".
 */
function email_auth_country_select(string $selected = '', string $id = 'login_country', string $class = ''): string
{
    email_auth_load_plate_helpers();
    $selected = strtoupper(trim($selected));
    $e = static function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };
    $class_attr = $class !== '' ? ' class="' . $e($class) . '"' : '';
    $out = '<select id="' . $e($id) . '" name="country"' . $class_attr . '>';
    $any = function_exists('t') ? t('elogin.country_any') : 'Not needed';
    $out .= '<option value="">' . $e($any) . '</option>';
    if (function_exists('bumperchat_formats')) {
        foreach (bumperchat_formats()['countries'] as $c) {
            $code = strtoupper((string) ($c['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $label = function_exists('bumperchat_text') ? bumperchat_text($c['name'] ?? $code) : $code;
            if ($label === '') {
                $label = $code;
            }
            $sel = ($code === $selected) ? ' selected' : '';
            $out .= '<option value="' . $e($code) . '"' . $sel . '>' . $e($label) . '</option>';
        }
    }
    $out .= '</select>';
    return $out;
}

function email_auth_find_email_user_id($conn, string $email): int
{
    $email = strtolower(trim($email));
    if ($email === '' || !$conn) {
        return 0;
    }
    try {
        $user_id = function_exists('email_store_find_id') ? email_store_find_id($conn, $email) : 0;
        if ($user_id > 0) {
            return $user_id;
        }
        $email_hash = md5($email);
        $stmt = $conn->prepare('SELECT id FROM google_users WHERE email = ? LIMIT 1');
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('s', $email_hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? (int) $row['id'] : 0;
    } catch (Throwable $e) {
        error_log('email_auth_find_email_user_id: lookup failed');
        return 0;
    }
}

/**
 * Check identifier + password. The identifier may be an email, a 3WordID or a
 * licence plate. $country is optional and only used for plates.
 * Errors: elogin.invalid; elogin.google_account only when the identifier was an
 * email and the account has no password (existing email-login behaviour).
 * A plate or 3WordID never uses that message, so it cannot confirm the identifier is registered.
 * On success, 'email' is the plaintext address when the identifier was an email
 * (so the session can store it); otherwise it is left empty.
 */
function email_auth_login($conn, string $identifier, string $password, string $country = ''): array
{
    $fail = ['user_id' => 0, 'error' => 'elogin.invalid', 'email' => ''];
    $identifier = trim($identifier);
    $country = strtoupper(trim($country));
    if ($identifier === '' || $password === '') {
        return $fail;
    }

    $plain_email = '';
    $user_ids = [];
    if (email_auth_is_email($identifier)) {
        $plain_email = strtolower($identifier);
        $found = email_auth_find_email_user_id($conn, $plain_email);
        if ($found > 0) {
            $user_ids[] = $found;
        }
    } else {
        $words = email_auth_identifier_words($identifier, $country);
        $user_ids = email_auth_user_ids_for_words($conn, $words);
    }

    $user_id = email_auth_unique_user_id($user_ids);
    if ($user_id < 1) {
        email_auth_dummy_verify($password);
        return $fail;
    }

    $user = null;
    try {
        $stmt = $conn->prepare('SELECT id, password_hash, user_type FROM google_users WHERE id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('email_auth_login: could not load user');
        email_auth_dummy_verify($password);
        return $fail;
    }

    if (!$user || (int) ($user['user_type'] ?? 0) === 9) {
        email_auth_dummy_verify($password);
        return $fail;
    }
    if (empty($user['password_hash'])) {
        // Email login may say this is a Google account (existing behaviour).
        // A plate or 3WordID must not confirm that the identifier is registered.
        if ($plain_email !== '') {
            return ['user_id' => 0, 'error' => 'elogin.google_account', 'email' => ''];
        }
        email_auth_dummy_verify($password);
        return $fail;
    }
    if (!password_verify($password, $user['password_hash'])) {
        return $fail;
    }
    return ['user_id' => (int) $user['id'], 'error' => '', 'email' => $plain_email];
}
