<?php
/**
 * Usage logging for 3wordID and Bumperchat (admin graph page: 3wid_usage.php).
 * ---------------------------------------------------------------------------
 * Counts, per day (Europe/Amsterdam) and per site ('3wordid' | 'bumperchat'):
 *   requests        every PHP request that loads this file (via php/session_boot.php)
 *   polls           chat polls: js/chat.js re-fetches the chat page with X-Usage-Poll: 1
 *   page:<type>     page loads (not polls) by page type: home, chat, message_form, ...
 *   messages        messages sent (db_3wordid_messageform_insert + Bumperchat pending messages)
 *   active_users    distinct logged-in users that day (owners, and chat-login members)
 *   php_ms          total PHP time of all requests, in milliseconds
 *
 * Storage (sql/2026-12-04_usage_stats.sql, run once):
 *   usage_daily      one row per day / site / metric, updated with INSERT ... ON DUPLICATE KEY UPDATE
 *   usage_active     one row per day / site / hashed user, only to count distinct users;
 *                    rows older than 2 days are deleted
 *   usage_daily_salt one random salt per day for those hashes; deleted after 2 days too
 *
 * Privacy: no IP addresses, no user agents, no cookies, nothing sent to third parties. A user id
 * is only stored as HMAC-SHA256 with that day's random salt, so it cannot be linked across days.
 *
 * Cheap: the counters are collected in memory and written once, at the end of the request
 * (register_shutdown_function), in one statement (plus the active-user check). Logging never
 * breaks a page: every failure (tables not created yet, database down) is ignored silently, and
 * after a failure logging stops for 10 minutes (a small flag file in the temp folder).
 */

if (!defined('USAGE_STATS_TZ')) {
    define('USAGE_STATS_TZ', 'Europe/Amsterdam');
}

/** In-memory counters for this request. */
function &usage_state(): array
{
    static $state = [
        'registered' => false,
        'site'       => null,   // explicit override (usage_set_site / usage_note_wid)
        'messages'   => [],     // site => count ('' = decide at the end)
        'written'    => false,
    ];
    return $state;
}

/** Register the end-of-request writer once. Called at the bottom of this file. */
function usage_register(): void
{
    $s = &usage_state();
    if ($s['registered'] || PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return;
    }
    $s['registered'] = true;
    register_shutdown_function('usage_shutdown');
}

/** Force the site of this request ('bumperchat' or '3wordid'). */
function usage_set_site(string $site): void
{
    if ($site === 'bumperchat' || $site === '3wordid') {
        $s = &usage_state();
        $s['site'] = $site;
    }
}

/**
 * A shared message page (chat, message form) shows this 3WordID: when it is a Bumperchat
 * licence plate, the hit counts for Bumperchat. Uses the row the page already loaded.
 */
function usage_note_wid($row): void
{
    if (is_array($row) && function_exists('bumperchat_is_plate_row') && bumperchat_is_plate_row($row)) {
        usage_set_site('bumperchat');
    }
}

/** Count one sent message (called after a successful insert). */
function usage_note_message_sent(): void
{
    $s = &usage_state();
    $s['messages'][''] = (int) ($s['messages'][''] ?? 0) + 1;
}

/** Today, as 'Y-m-d' in the usage time zone. */
function usage_today(?int $now = null): string
{
    $dt = new DateTimeImmutable('@' . ($now ?? time()));
    return $dt->setTimezone(new DateTimeZone(USAGE_STATS_TZ))->format('Y-m-d');
}

/** Script path relative to the web root folders we know: 'index.php', 'bumperchat/chat.php', 'login/email_login.php'. */
function usage_script_path(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? ''));
    $parts = array_values(array_filter(explode('/', $script), 'strlen'));
    if (!$parts) {
        return '';
    }
    $file = array_pop($parts);
    $dir = $parts ? end($parts) : '';
    if (in_array($dir, ['bumperchat', 'login', 'payments'], true)) {
        return $dir . '/' . $file;
    }
    return $file;
}

/** Site of this request. */
function usage_site(): string
{
    $s = &usage_state();
    if ($s['site'] !== null) {
        return $s['site'];
    }
    if (strpos(usage_script_path(), 'bumperchat/') === 0) {
        return 'bumperchat';
    }
    if (function_exists('bumperchat_active') && bumperchat_active()) {
        return 'bumperchat';
    }
    return '3wordid';
}

/** True when this request is a chat poll from js/chat.js (same page fetched again for new messages). */
function usage_is_poll(): bool
{
    return (string) ($_SERVER['HTTP_X_USAGE_POLL'] ?? '') === '1';
}

/** Page type for "page loads by page type". */
function usage_page_type(?string $path = null): string
{
    static $map = [
        'index.php'                          => 'home',
        'bumperchat/index.php'               => 'home',
        '3wid_forward.php'                   => 'search',
        '3wid_exists.php'                    => 'ajax_check',
        '3wid_recipient_check.php'           => 'ajax_check',
        '3wid_embed.php'                     => 'embed',
        '3wid_list.php'                      => 'list',
        '3wid_list_messages.php'             => 'chat',
        '3wid_chat.php'                      => 'chat',
        'bumperchat/chat.php'                => 'chat',
        'bumperchat/list_messages.php'       => 'chat',
        '3wid_messageform.php'               => 'message_form',
        '3wid_messageform_ext.php'           => 'message_form',
        'bumperchat/pending_send.php'        => 'message_form',
        '3wid_messageform_process.php'       => 'message_send',
        '3wid_messageform_ext_process.php'   => 'message_send',
        'bumperchat/pending_process.php'     => 'message_send',
        '3wid_message_view.php'              => 'message_view',
        '3wid_chat_print.php'                => 'message_view',
        'login/options.php'                  => 'login',
        'login/email_login.php'              => 'login',
        'login/welcome.php'                  => 'login',
        'bumperchat/login.php'               => 'login',
        'bumperchat/google.php'              => 'login',
        '3wid_chat_login.php'                => 'login',
        'login/logout.php'                   => 'logout',
        'bumperchat/logout.php'              => 'logout',
        '3wid_chat_logout.php'               => 'logout',
        'login/forgot.php'                   => 'password_reset',
        'login/reset.php'                    => 'password_reset',
        'bumperchat/forgot.php'              => 'password_reset',
        'bumperchat/reset.php'               => 'password_reset',
        'login/email_register.php'           => 'register',
        '3wid_signup.php'                    => 'register',
        '3wid_signup_process.php'            => 'register',
        '3wid_signup_payment.php'            => 'register',
        'bumperchat/claim.php'               => 'register',
        'bumperchat/claim_plate.php'         => 'register',
        'bumperchat/claim_register.php'      => 'register',
        'bumperchat/google_details.php'      => 'register',
        'bumperchat/account.php'             => 'account',
        '3wid_settings.php'                  => 'account',
        '3wid_chat_settings.php'             => 'account',
        '3wid_privacy_consent.php'           => 'account',
        '3wid_privacy_consent_process.php'   => 'account',
        'bumperchat/pay.php'                 => 'payment',
        'bumperchat/pay_return.php'          => 'payment',
        'payments/return.php'                => 'payment',
        'payments/webhook.php'               => 'payment',
        '3wid_credit.php'                    => 'payment',
    ];
    $path = $path ?? usage_script_path();
    if (isset($map[$path])) {
        return $map[$path];
    }
    if (preg_match('#^(3wid_(admin_|user_|list_ips)|3wid_usage)#', $path)) {
        return 'admin';
    }
    if (preg_match('#^3wid_(add|insert|update|delete|toggle|3wid|photo|notification|message_delete)\.php$#', $path)) {
        return 'manage_3wid';
    }
    return 'other';
}

/**
 * The logged-in user of this request as a stable label ('u:<id>' owner, 'm:<wid>' chat-login
 * member), or '' when nobody is logged in. Only reads the session; no database lookup.
 */
function usage_user_label(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION) || !is_array($_SESSION)) {
        return '';
    }
    if (!empty($_SESSION['chat_member']['wid'])) {
        return 'm:' . (int) $_SESSION['chat_member']['wid'];
    }
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['user_token'])) {
        return 'u:' . (int) $_SESSION['user_id'];
    }
    return '';
}

/** Milliseconds of PHP time since the request started. */
function usage_elapsed_ms(): int
{
    $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
    if ($start <= 0) {
        return 0;
    }
    return max(0, (int) round((microtime(true) - $start) * 1000));
}

/** Flag file: while it is fresh, logging is paused (after a database error). */
function usage_pause_file(): string
{
    return rtrim(sys_get_temp_dir(), '/') . '/3wid_usage_pause_' . substr(md5(__DIR__), 0, 10);
}

function usage_is_paused(): bool
{
    $f = usage_pause_file();
    return is_file($f) && (time() - (int) @filemtime($f)) < 600;
}

function usage_pause(): void
{
    @touch(usage_pause_file());
}

/** Own database connection for the logger (pages may have closed theirs). Null on failure. */
function usage_db(): ?mysqli
{
    if (!class_exists('mysqli') || !defined('SERVER') || !defined('WRITEUSER') || !defined('WRITEPASSWORD') || !defined('DATABASE')) {
        return null;
    }
    try {
        $conn = function_exists("mysqli_init") ? @mysqli_init() : new mysqli();
        if (!$conn instanceof mysqli) {
            return null;
        }
        if (defined('MYSQLI_OPT_CONNECT_TIMEOUT')) {
            @$conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
        }
        if (!@$conn->real_connect(SERVER, WRITEUSER, WRITEPASSWORD, DATABASE)) {
            return null;
        }
        return $conn;
    } catch (Throwable $e) {
        return null;
    }
}

/** Shutdown handler: write this request's counters. Never throws. */
function usage_shutdown(): void
{
    $s = &usage_state();
    if ($s['written']) {
        return;
    }
    $s['written'] = true;
    try {
        if (usage_is_paused()) {
            return;
        }
        $site = usage_site();
        $day = usage_today();
        $metrics = ['requests' => 1, 'php_ms' => usage_elapsed_ms()];
        if (usage_is_poll()) {
            $metrics['polls'] = 1;
        } else {
            $metrics['page:' . usage_page_type()] = 1;
        }
        foreach ($s['messages'] as $n) {
            $metrics['messages'] = (int) ($metrics['messages'] ?? 0) + (int) $n;
        }
        $user = usage_user_label();

        $conn = usage_db();
        if (!$conn) {
            usage_pause();
            return;
        }
        $ok = usage_add_metrics($conn, $day, $site, $metrics);
        if ($ok && $user !== '') {
            usage_add_active_user($conn, $day, $site, $user);
        }
        @$conn->close();
        if (!$ok) {
            usage_pause();
        }
    } catch (Throwable $e) {
        usage_pause();
    }
}

/** One multi-row INSERT ... ON DUPLICATE KEY UPDATE for all metrics of this request. */
function usage_add_metrics(mysqli $conn, string $day, string $site, array $metrics): bool
{
    if (!$metrics) {
        return true;
    }
    $rows = [];
    $types = '';
    $params = [];
    foreach ($metrics as $metric => $value) {
        $value = (int) $value;
        if ($value <= 0) {
            continue;
        }
        $rows[] = '(?, ?, ?, ?)';
        $types .= 'sssi';
        $params[] = $day;
        $params[] = $site;
        $params[] = (string) $metric;
        $params[] = $value;
    }
    if (!$rows) {
        return true;
    }
    $stmt = $conn->prepare(
        'INSERT INTO usage_daily (day, site, metric, value) VALUES ' . implode(', ', $rows)
        . ' ON DUPLICATE KEY UPDATE value = value + VALUES(value)'
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param($types, ...$params);
    $ok = $stmt->execute();
    $stmt->close();
    return (bool) $ok;
}

/** Daily salt (random, created on first use that day). Creating it also prunes old rows. */
function usage_day_salt(mysqli $conn, string $day): string
{
    $salt = bin2hex(random_bytes(32));
    $stmt = $conn->prepare('INSERT IGNORE INTO usage_daily_salt (day, salt) VALUES (?, ?)');
    if (!$stmt) {
        return '';
    }
    $stmt->bind_param('ss', $day, $salt);
    $stmt->execute();
    $created = $stmt->affected_rows === 1;
    $stmt->close();

    if (!$created) {
        $stmt = $conn->prepare('SELECT salt FROM usage_daily_salt WHERE day = ? LIMIT 1');
        if (!$stmt) {
            return '';
        }
        $stmt->bind_param('s', $day);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $salt = (string) ($row['salt'] ?? '');
    } else {
        // First request of a new day: drop the per-user rows and salts older than 2 days
        $cut = (new DateTimeImmutable($day))->modify('-2 days')->format('Y-m-d');
        @$conn->query("DELETE FROM usage_active WHERE day < '" . $conn->real_escape_string($cut) . "'");
        @$conn->query("DELETE FROM usage_daily_salt WHERE day < '" . $conn->real_escape_string($cut) . "'");
    }
    return $salt;
}

/** Count a logged-in user once per day and site. */
function usage_add_active_user(mysqli $conn, string $day, string $site, string $label): void
{
    $salt = usage_day_salt($conn, $day);
    if ($salt === '') {
        return;
    }
    $hash = hash_hmac('sha256', $label, $salt);
    $stmt = $conn->prepare('INSERT IGNORE INTO usage_active (day, site, user_hash) VALUES (?, ?, ?)');
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('sss', $day, $site, $hash);
    $stmt->execute();
    $new = $stmt->affected_rows === 1;
    $stmt->close();
    if ($new) {
        usage_add_metrics($conn, $day, $site, ['active_users' => 1]);
    }
}

// ---------------------------------------------------------------------------
// Reading (admin graph page)
// ---------------------------------------------------------------------------

/**
 * Daily series for the last $days days (ending today) for both sites.
 * Returns ['days' => ['Y-m-d', ...], 'sites' => [site => [metric => [day => value]]], 'ok' => bool].
 * 'ok' is false when the tables do not exist yet.
 */
function usage_read_series(int $days): array
{
    $days = max(1, min(366, $days));
    $today = new DateTimeImmutable(usage_today());
    $list = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $list[] = $today->modify("-{$i} days")->format('Y-m-d');
    }
    $out = ['days' => $list, 'sites' => ['3wordid' => [], 'bumperchat' => []], 'ok' => false];
    $conn = usage_db();
    if (!$conn) {
        return $out;
    }
    try {
        $from = $list[0];
        $stmt = $conn->prepare('SELECT day, site, metric, value FROM usage_daily WHERE day >= ?');
        if ($stmt) {
            $stmt->bind_param('s', $from);
            if ($stmt->execute()) {
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $site = (string) $row['site'];
                    if (!isset($out['sites'][$site])) {
                        continue;
                    }
                    $out['sites'][$site][(string) $row['metric']][(string) $row['day']] = (int) $row['value'];
                }
                $out['ok'] = true;
            }
            $stmt->close();
        }
    } catch (Throwable $e) {
        $out['ok'] = false;
    }
    @$conn->close();
    return $out;
}

usage_register();
