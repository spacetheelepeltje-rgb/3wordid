<?php
/**
 * Password reset by email.
 *
 * The visitor types an email, a 3WordID or a licence plate. The page always
 * shows the same neutral message. If an account with a stored (encrypted)
 * email is found, a single-use token is emailed as a link. Only the hash of
 * the token is stored, for one hour; an earlier unused token for that account
 * is dropped. After a successful reset the token is marked used, remember-me
 * cookies for the account are revoked, and google_users.token is rotated so
 * other sessions end.
 *
 * Throttling is per normalised identifier and per account, via hashed keys in
 * password_reset_attempts. IP addresses are never stored.
 *
 * Google-only accounts may use the same link to set a password (Google sign-in
 * still works). The forgot page never says whether the account exists or uses Google.
 *
 * Needs sql/2026-12-03_password_reset.sql. Until that has run, requests are
 * accepted (neutral message) but no mail is sent.
 */

if (!defined('PASSWORD_RESET_TTL')) {
    define('PASSWORD_RESET_TTL', 3600);
}
if (!defined('PASSWORD_RESET_MAX_PER_HOUR')) {
    define('PASSWORD_RESET_MAX_PER_HOUR', 3);
}

function password_reset_load_helpers(): void
{
    foreach (['pii_store.php', 'bumperchat.php', 'mailer.php', 'email_auth.php', 'remember.php'] as $file) {
        $path = __DIR__ . '/' . $file;
        if (is_file($path)) {
            require_once $path;
        }
    }
}

password_reset_load_helpers();

function password_reset_schema_ready($conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    $ok = false;
    if (!$conn) {
        return false;
    }
    try {
        $a = $conn->query('SELECT user_id, token_hash, expires_at, used_at FROM password_reset_tokens LIMIT 1');
        $b = $conn->query('SELECT rate_key, created_at FROM password_reset_attempts LIMIT 1');
        $ok = ($a !== false && $b !== false);
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

/** Secret used only to hash rate keys (not IPs, not emails). */
function password_reset_pepper(): string
{
    if (defined('PASSWORD_RESET_PEPPER') && trim((string) PASSWORD_RESET_PEPPER) !== '') {
        return (string) PASSWORD_RESET_PEPPER;
    }
    if (function_exists('botcheck_secret')) {
        return botcheck_secret();
    }
    $bits = [];
    foreach (['WRITEPASSWORD', 'DATABASE', 'EMAIL_HASH_KEY'] as $name) {
        if (defined($name)) {
            $bits[] = (string) constant($name);
        }
    }
    return hash('sha256', implode('|', $bits) . '|password-reset');
}

function password_reset_rate_key(string $kind, string $value): string
{
    return hash_hmac('sha256', $kind . ':' . $value, password_reset_pepper());
}

function password_reset_three_tokens(string $raw): string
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

/**
 * 3WordID strings this identifier could mean (three-token reading + plate
 * readings). Optional $country restricts plate conversion.
 *
 * @return list<string>
 */
function password_reset_identifier_words(string $raw, string $country = '', string $region = ''): array
{
    $raw = trim($raw);
    $found = [];
    $add = static function (string $words) use (&$found): void {
        if ($words !== '' && !in_array($words, $found, true)) {
            $found[] = $words;
        }
    };
    $add(password_reset_three_tokens($raw));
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

/** @return list<int> */
function password_reset_unique_ids(array $ids): array
{
    $clean = [];
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0 && !in_array($id, $clean, true)) {
            $clean[] = $id;
        }
    }
    return $clean;
}

/**
 * Owning account ids for an email, 3WordID or plate. 0 or 2+ ids means "do not send".
 *
 * @return list<int>
 */
function password_reset_find_user_ids($conn, string $identifier, string $country = ''): array
{
    $identifier = trim($identifier);
    if ($identifier === '' || !$conn) {
        return [];
    }
    $ids = [];
    try {
        if (filter_var(strtolower($identifier), FILTER_VALIDATE_EMAIL)) {
            $email = strtolower($identifier);
            if (function_exists('email_store_find_id')) {
                $found = email_store_find_id($conn, $email);
                if ($found > 0) {
                    $ids[] = $found;
                }
            }
            if ($ids === []) {
                $hash = md5($email);
                $stmt = $conn->prepare('SELECT id FROM google_users WHERE email = ? LIMIT 1');
                if ($stmt) {
                    $stmt->bind_param('s', $hash);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if ($row) {
                        $ids[] = (int) $row['id'];
                    }
                }
            }
            return password_reset_unique_ids($ids);
        }
        $words = password_reset_identifier_words($identifier, $country);
        $stmt = $conn->prepare('SELECT user_id FROM 3wordid WHERE threeword = ?');
        if (!$stmt) {
            return [];
        }
        foreach ($words as $w) {
            $stmt->bind_param('s', $w);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $ids[] = (int) ($row['user_id'] ?? 0);
            }
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('password_reset_find_user_ids: lookup failed');
        return [];
    }
    return password_reset_unique_ids($ids);
}

function password_reset_record_attempt($conn, string $rate_key): void
{
    if (!$conn || $rate_key === '' || !password_reset_schema_ready($conn)) {
        return;
    }
    try {
        $stmt = $conn->prepare('INSERT INTO password_reset_attempts (rate_key, created_at) VALUES (?, NOW())');
        if ($stmt) {
            $stmt->bind_param('s', $rate_key);
            $stmt->execute();
            $stmt->close();
        }
        $stmt = $conn->prepare('DELETE FROM password_reset_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)');
        if ($stmt) {
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('password_reset_record_attempt: failed');
    }
}

function password_reset_too_many($conn, string $rate_key): bool
{
    if (!$conn || $rate_key === '' || !password_reset_schema_ready($conn)) {
        return false;
    }
    $max = (int) PASSWORD_RESET_MAX_PER_HOUR;
    if ($max < 1) {
        return false;
    }
    try {
        $stmt = $conn->prepare(
            'SELECT COUNT(*) AS n FROM password_reset_attempts
              WHERE rate_key = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)'
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $rate_key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int) ($row['n'] ?? 0) >= $max;
    } catch (Throwable $e) {
        return false;
    }
}

function password_reset_public_base(string $via = ''): string
{
    if ($via === 'bumperchat' && defined('PUBLIC_BUMPERCHAT_BASE_URL') && trim((string) PUBLIC_BUMPERCHAT_BASE_URL) !== '') {
        return rtrim(trim((string) PUBLIC_BUMPERCHAT_BASE_URL), '/');
    }
    if (defined('PUBLIC_BASE_URL') && trim((string) PUBLIC_BASE_URL) !== '') {
        return rtrim(trim((string) PUBLIC_BASE_URL), '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $host = preg_replace('/[^A-Za-z0-9.-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'www.3wordid.com'));
    if ($host === '') {
        $host = 'www.3wordid.com';
    }
    return ($https ? 'https://' : 'http://') . $host;
}

/** Absolute reset URL for a raw token. $via is 'bumperchat' or ''. */
function password_reset_link(string $raw_token, string $via = ''): string
{
    $path = $via === 'bumperchat' ? '/bumperchat/reset.php' : '/login/reset.php';
    return password_reset_public_base($via) . $path . '?token=' . rawurlencode($raw_token);
}

function password_reset_country_select(string $selected = '', string $id = 'reset_country', string $class = ''): string
{
    $selected = strtoupper(trim($selected));
    $e = static function (string $s): string {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };
    $attr = $class !== '' ? ' class="' . $e($class) . '"' : '';
    $out = '<select id="' . $e($id) . '" name="country"' . $attr . '>';
    $any = function_exists('t') ? t('elogin.country_any') : 'Not needed';
    if ($any === 'elogin.country_any') {
        $any = 'Not needed';
    }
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

/**
 * Handle a forgot-password request. Always safe to show the neutral message
 * afterwards (unless CSRF failed — the caller checks that).
 */
function password_reset_request($conn, string $identifier, string $country = '', string $via = ''): void
{
    $identifier = trim($identifier);
    $country = strtoupper(trim($country));
    if ($identifier === '') {
        return;
    }
    $id_key = password_reset_rate_key('ident', strtolower($identifier));
    if (!password_reset_schema_ready($conn)) {
        error_log('password_reset: schema is not ready; request ignored');
        return;
    }
    if (password_reset_too_many($conn, $id_key)) {
        return;
    }
    password_reset_record_attempt($conn, $id_key);
    $ids = password_reset_find_user_ids($conn, $identifier, $country);
    if (count($ids) !== 1) {
        return;
    }
    $user_id = $ids[0];
    $user_key = password_reset_rate_key('user', (string) $user_id);
    if (password_reset_too_many($conn, $user_key)) {
        return;
    }
    password_reset_record_attempt($conn, $user_key);

    $user = null;
    try {
        $stmt = $conn->prepare('SELECT id, user_type, password_hash, email, email_enc FROM google_users WHERE id = ? LIMIT 1');
        if (!$stmt) {
            // Older databases may not have email_enc yet.
            $stmt = $conn->prepare('SELECT id, user_type, password_hash, email FROM google_users WHERE id = ? LIMIT 1');
        }
        if ($stmt) {
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    } catch (Throwable $e) {
        try {
            $stmt = $conn->prepare('SELECT id, user_type, password_hash, email FROM google_users WHERE id = ? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('i', $user_id);
                $stmt->execute();
                $user = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            }
        } catch (Throwable $e2) {
            error_log('password_reset: could not load user');
            return;
        }
    }
    if (!$user || (int) ($user['user_type'] ?? 0) === 9) {
        return;
    }
    $email = function_exists('email_store_plain') ? email_store_plain($user) : '';
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        error_log('password_reset: no stored email to write to');
        return;
    }
    if (!function_exists('mailer_configured') || !mailer_configured()) {
        error_log('password_reset: SMTP is not configured; message not sent');
        return;
    }

    $raw = bin2hex(random_bytes(32));
    $hash = hash('sha256', $raw);
    $expires = date('Y-m-d H:i:s', time() + (int) PASSWORD_RESET_TTL);
    try {
        $inv = $conn->prepare('UPDATE password_reset_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL');
        if ($inv) {
            $inv->bind_param('i', $user_id);
            $inv->execute();
            $inv->close();
        }
        $ins = $conn->prepare(
            'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at, used_at, created_at)
             VALUES (?, ?, ?, NULL, NOW())'
        );
        if (!$ins) {
            return;
        }
        $ins->bind_param('iss', $user_id, $hash, $expires);
        if (!$ins->execute()) {
            $ins->close();
            return;
        }
        $ins->close();
    } catch (Throwable $e) {
        error_log('password_reset: could not store token');
        return;
    }

    $link = password_reset_link($raw, $via);
    $google_only = empty($user['password_hash']);
    $subject = function_exists('t_plain')
        ? t_plain($google_only ? 'reset.mail_google_subject' : 'reset.mail_subject')
        : 'Reset your 3WordID password';
    $body_key = $google_only ? 'reset.mail_google_body' : 'reset.mail_body';
    $body = function_exists('t_plain')
        ? t_plain($body_key, ['link' => $link, 'hours' => (string) max(1, (int) ceil(PASSWORD_RESET_TTL / 3600))])
        : $link;
    if (!mailer_send($email, $subject, $body)) {
        error_log('password_reset: mailer failed to send');
    }
}

function password_reset_find_token($conn, string $raw_token): ?array
{
    $raw_token = strtolower(trim($raw_token));
    if ($raw_token === '' || !preg_match('/^[a-f0-9]{64}$/', $raw_token) || !$conn || !password_reset_schema_ready($conn)) {
        return null;
    }
    $hash = hash('sha256', $raw_token);
    try {
        $stmt = $conn->prepare(
            'SELECT id, user_id, expires_at, used_at
               FROM password_reset_tokens
              WHERE token_hash = ?
              LIMIT 1'
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        return null;
    }
    if (!$row || !empty($row['used_at'])) {
        return null;
    }
    $exp = strtotime((string) $row['expires_at']);
    if ($exp === false || $exp < time()) {
        return null;
    }
    return $row;
}

/**
 * Set a new password from a valid token. Returns ['ok' => bool, 'error' => lang key].
 */
function password_reset_apply($conn, string $raw_token, string $password, string $confirm): array
{
    $min = defined('EMAIL_PW_MIN') ? (int) EMAIL_PW_MIN : 10;
    if (strlen($password) < $min) {
        return ['ok' => false, 'error' => 'reg.short'];
    }
    if ($password !== $confirm) {
        return ['ok' => false, 'error' => 'reg.mismatch'];
    }
    $row = password_reset_find_token($conn, $raw_token);
    if (!$row) {
        return ['ok' => false, 'error' => 'reset.invalid'];
    }
    $user_id = (int) $row['user_id'];
    $token_id = (int) $row['id'];
    if ($user_id < 1) {
        return ['ok' => false, 'error' => 'reset.invalid'];
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $session_token = bin2hex(random_bytes(32));
    try {
        $upd = $conn->prepare('UPDATE google_users SET password_hash = ?, token = ? WHERE id = ? AND user_type <> 9');
        if (!$upd) {
            return ['ok' => false, 'error' => 'reset.failed'];
        }
        $upd->bind_param('ssi', $hash, $session_token, $user_id);
        if (!$upd->execute() || $upd->affected_rows < 1) {
            $upd->close();
            return ['ok' => false, 'error' => 'reset.failed'];
        }
        $upd->close();
        $use = $conn->prepare('UPDATE password_reset_tokens SET used_at = NOW() WHERE id = ?');
        if ($use) {
            $use->bind_param('i', $token_id);
            $use->execute();
            $use->close();
        }
    } catch (Throwable $e) {
        error_log('password_reset_apply: could not update password');
        return ['ok' => false, 'error' => 'reset.failed'];
    }
    if (function_exists('remember_revoke_user')) {
        remember_revoke_user($conn, $user_id);
    }
    return ['ok' => true, 'error' => ''];
}
