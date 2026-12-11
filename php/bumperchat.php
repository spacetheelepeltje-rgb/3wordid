<?php
/*
 * Bumperchat (bumperchat.com -> https://www.3wordid.com/bumperchat/index.php)
 * ---------------------------------------------------------------------------
 * A second front door for 3WordID: licence plates as three words, and chat only.
 *   bumperchat/index.php          search box, onboarding steps, plate -> three words lookup
 *   bumperchat/claim.php          country + plate on one page (format, validate, then Next)
 *   bumperchat/claim_plate.php    redirect to claim.php (old links)
 *   bumperchat/claim_register.php register (email + optional mobile); skipped if logged in
 *   bumperchat/login.php          top-right email login (no login form inside the claim flow)
 *   bumperchat/dispute.php        ownership-dispute info (email only; no upload or payment yet)
 *   bumperchat/list_messages.php           the chats of a Bumperchat user (no list / admin pages)
 *
 * No new database columns: a Bumperchat login is marked in the session only
 * ($_SESSION['bumperchat'] = ['words' => the three words they came for, 'at' => time]).
 * Where an account lands after login depends on where it was first registered
 * (bumperchat_account_origin()): a 3wordID account always goes to 3wid_list.php, also when it
 * logs in through Bumperchat; only a Bumperchat account goes to bumperchat/list_messages.php.
 * Every normal login (establish_user_session) removes the flag again. See docs/BUMPERCHAT.md.
 */

/**
 * Public contact address used in terms (terms.s14_p2) and the Bumperchat
 * dispute mailto. Same address the site already publishes; not a new inbox.
 * A later config.php may define this first.
 */
if (!defined('SITE_CONTACT_EMAIL')) {
    define('SITE_CONTACT_EMAIL', 'frits@rincker.nl');
}

/** The plate rules (bumperchat/plate_formats.json), cached per request. */
function bumperchat_formats(): array
{
    static $data = null;
    if ($data === null) {
        $raw = @file_get_contents(dirname(__DIR__) . '/bumperchat/plate_formats.json');
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (!isset($data['countries']) || !is_array($data['countries'])) {
            $data['countries'] = [];
        }
    }
    return $data;
}

/** Text in the current language from a {"en": ..., "nl": ...} object (English fallback). */
function bumperchat_text($obj): string
{
    if (!is_array($obj)) {
        return (string) $obj;
    }
    $lang = function_exists('current_lang') ? current_lang() : 'en';
    return (string) ($obj[$lang] ?? $obj['en'] ?? '');
}

/** " AB 123  C " -> "ab 123 c". Only spaces separate the words; returns an empty string when it is not 3 words of letters/digits. */
function bumperchat_normalize_words(string $words): string
{
    $words = strtolower(trim(preg_replace('/\s+/u', ' ', substr($words, 0, 200))));
    if (strlen($words) > 80 || !preg_match('/^[a-z0-9]+ [a-z0-9]+ [a-z0-9]+$/', $words)) {
        return '';
    }
    return $words;
}

/** Mark this (just established) login as a Bumperchat login. Call AFTER establish_user_session(). */
function bumperchat_mark_session(string $words): void
{
    $_SESSION['bumperchat'] = ['words' => $words, 'at' => time()];
    bumperchat_ctx_remember();
}

/**
 * Bumperchat context ("the visitor came in through Bumperchat"). Set by every Bumperchat
 * page (bumperchat_header) and by 3wid_forward.php?from=bumperchat, cleared by any normal
 * login (establish_user_session) and on the main homepage. Shared pages (chat, message form,
 * consent, forward) use it to keep the visitor inside /bumperchat/ instead of sending them to
 * the main 3wordID homepage, list or login. See docs/BUMPERCHAT.md "No redirects to the main site".
 */
function bumperchat_ctx_remember(): void
{
    if (isset($_SESSION) && is_array($_SESSION)) {
        $_SESSION['bc_ctx'] = 1;
    }
    // Also a plain browser-session cookie, so the context survives an expired PHP session
    // (a missing session on a shared page then goes to the Bumperchat login, not the main one).
    if (PHP_SAPI !== 'cli' && !headers_sent() && (($_COOKIE['bc_ctx'] ?? '') !== '1')) {
        setcookie('bc_ctx', '1', ['expires' => 0, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE['bc_ctx'] = '1';
    }
}

/** Leave Bumperchat context (main homepage, main login page). */
function bumperchat_ctx_forget(): void
{
    unset($_SESSION['bc_ctx'], $_SESSION['oauth_return']);
    if (PHP_SAPI !== 'cli' && !headers_sent() && isset($_COOKIE['bc_ctx'])) {
        setcookie('bc_ctx', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
    }
    unset($_COOKIE['bc_ctx']);
}

/** True for a Bumperchat login (flag) or a visitor in Bumperchat context (session or cookie). */
function bumperchat_active(): bool
{
    return !empty($_SESSION['bumperchat']) || !empty($_SESSION['bc_ctx']) || (($_COOKIE['bc_ctx'] ?? '') === '1');
}

/**
 * Path of a Bumperchat page for a script at the web root (3wid_*.php, php/*): 'bumperchat/list_messages.php'.
 * From a script inside /bumperchat/ use the bare page name instead.
 */
function bumperchat_root_url(string $page = 'list_messages.php'): string
{
    return 'bumperchat/' . ltrim($page, '/');
}

/** $main for ordinary visitors, the Bumperchat page ($bc_page, from the web root) in Bumperchat context. */
function bumperchat_or(string $main, string $bc_page): string
{
    return bumperchat_active() ? bumperchat_root_url($bc_page) : $main;
}

/**
 * A 3WordID row of a Bumperchat licence plate (claimed through Bumperchat, with or without a
 * billing product: paying 3WordID accounts get plates without a trial and have no billing_product).
 */
function bumperchat_is_plate_row($row): bool
{
    return is_array($row) && (((string) ($row['claim_source'] ?? '')) === 'bumperchat' || ((string) ($row['billing_product'] ?? '')) !== '');
}

/**
 * Plate account = owns at least one Bumperchat plate and no other (normal) 3WordID.
 * Such an account only uses the chat view, never the list / add / edit pages of the main site.
 * An account that ALSO has normal 3WordIDs is a 3wordID account: it keeps the normal list,
 * wherever it logs in (bumperchat_account_origin()).
 * @param list<array> $rows 3WordID rows of the account (db_3wordid_list)
 */
function bumperchat_plate_only_account($rows): bool
{
    if (!is_array($rows) || !$rows) {
        return false;
    }
    foreach ($rows as $r) {
        if (!bumperchat_is_plate_row($r)) {
            return false;
        }
    }
    return true;
}

/** True when this account already has at least one claimed Bumperchat licence plate. */
function bumperchat_user_has_plate($user): bool
{
    if (!is_array($user) || (int) ($user['id'] ?? 0) < 1 || !function_exists('db_3wordid_list')) {
        return false;
    }
    try {
        $rows = db_3wordid_list((int) $user['id']);
    } catch (Throwable $e) {
        error_log('bumperchat_user_has_plate: list failed');
        return false;
    }
    if (!is_array($rows)) {
        return false;
    }
    foreach ($rows as $r) {
        if (bumperchat_is_plate_row($r)) {
            return true;
        }
    }
    return false;
}

/** Flash a one-time notice on the next Bumperchat page (e.g. plate registration). */
function bumperchat_set_notice(string $lang_key): void
{
    if ($lang_key !== '' && isset($_SESSION) && is_array($_SESSION)) {
        $_SESSION['bc_notice'] = $lang_key;
    }
}

/** Read and clear the one-time notice. Empty string when none. */
function bumperchat_take_notice(): string
{
    $key = (string) ($_SESSION['bc_notice'] ?? '');
    unset($_SESSION['bc_notice']);
    return $key;
}

/**
 * Where a Bumperchat login should go (path relative to /bumperchat/).
 * Google extras first when still needed; chat only after a plate is claimed;
 * otherwise the plate registration page. $has_plate / $details_needed may be
 * passed by tests so this needs no database.
 */
/**
 * A relative URL to a Bumperchat page that works both from /bumperchat/* and
 * from login/welcome.php (which must prefix ../bumperchat/).
 */
function bumperchat_href(string $path): string
{
    $path = ltrim($path, '/');
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (strpos($script, '/bumperchat/') === false) {
        return '../bumperchat/' . $path;
    }
    return $path;
}

function bumperchat_login_destination(array $user, string $next = '', bool $just_created = false, ?bool $has_plate = null, ?bool $details_needed = null): string
{
    $next = bumperchat_safe_next($next, '');
    // The optional Google extras form (mobile, reseller, stay logged in) is no longer shown
    // after a Bumperchat login: a Google login goes straight on to the chat (or to plate
    // registration when the account has no plate yet). google_details.php still exists for
    // old links but is not a destination any more.
    if ($next !== '' && preg_match('/^(claim|claim_register|claim_plate)\.php/', $next)) {
        return $next;
    }
    if ($has_plate === null) {
        $has_plate = bumperchat_user_has_plate($user);
    }
    if ($has_plate) {
        return $next !== '' ? $next : 'list_messages.php';
    }
    return 'claim.php';
}

/**
 * Where an account was first registered: '3wordid' or 'bumperchat'. No database column
 * records this, so it is read from what the account owns:
 *   - at least one normal 3WordID (not a Bumperchat plate)  -> '3wordid'
 *   - only Bumperchat plates (claim_source / billing_product) -> 'bumperchat'
 *   - nothing yet: a Bumperchat free-month record (billing_trials) -> 'bumperchat',
 *     otherwise '3wordid' (no Bumperchat origin markers)
 * $rows / $has_trial may be passed by tests so this needs no database.
 */
function bumperchat_account_origin($user, ?array $rows = null, ?bool $has_trial = null): string
{
    $user_id = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
    if ($user_id < 1) {
        return '3wordid';
    }
    if ($rows === null) {
        $rows = [];
        if (function_exists('db_3wordid_list')) {
            try {
                $list = db_3wordid_list($user_id);
                $rows = is_array($list) ? $list : [];
            } catch (Throwable $e) {
                error_log('bumperchat_account_origin: list failed');
            }
        }
    }
    if ($rows) {
        return bumperchat_plate_only_account($rows) ? 'bumperchat' : '3wordid';
    }
    if ($has_trial === null) {
        $has_trial = bumperchat_user_had_trial($user_id);
    }
    if ($has_trial) {
        return 'bumperchat';
    }
    // Created on Bumperchat ("Create account" on the Bumperchat login, "Register for a reply").
    return bumperchat_signup_source($user) === 'bumperchat' ? 'bumperchat' : '3wordid';
}

/** True when google_users.signup_source exists (sql/2026-12-09_bumperchat_signup_source.sql). */
function bumperchat_signup_source_column_ready($conn): bool
{
    if (!$conn) {
        return false;
    }
    try {
        $res = $conn->query("SHOW COLUMNS FROM google_users LIKE 'signup_source'");
        return $res && (bool) $res->fetch_assoc();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Where the account itself was created, when that is recorded: google_users.signup_source
 * ('bumperchat' for an account created on Bumperchat: "Create account" on the Bumperchat login,
 * "Register for a reply", or a new Google account through Bumperchat). '' when not recorded.
 * The column is optional (sql/2026-12-09_bumperchat_signup_source.sql). Until it exists, the
 * creating session remembers it (bumperchat_remember_signup_source), so that first session
 * still lands in Bumperchat; later logins then fall back to what the account owns.
 */
function bumperchat_signup_source($user): string
{
    $user_id = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
    if ($user_id < 1) {
        return '';
    }
    if (is_array($user) && array_key_exists('signup_source', $user)) {
        $stored = strtolower(trim((string) $user['signup_source']));
        if ($stored !== '') {
            return $stored;
        }
    }
    $memo = $_SESSION['bc_signup_source'] ?? null;
    if (is_array($memo) && (int) ($memo['user_id'] ?? 0) === $user_id) {
        return strtolower(trim((string) ($memo['source'] ?? '')));
    }
    if (!function_exists('get_db_conn')) {
        return '';
    }
    try {
        $conn = get_db_conn();
        if (!bumperchat_signup_source_column_ready($conn)) {
            return '';
        }
        $stmt = $conn->prepare('SELECT signup_source FROM google_users WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return '';
        }
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return is_array($row) ? strtolower(trim((string) ($row['signup_source'] ?? ''))) : '';
    } catch (Throwable $e) {
        error_log('bumperchat_signup_source: lookup failed');
        return '';
    }
}

/** Record that this account was created on Bumperchat (session always, column when it exists). */
function bumperchat_remember_signup_source($conn, int $user_id, string $source = 'bumperchat'): void
{
    if ($user_id < 1) {
        return;
    }
    if (isset($_SESSION) && is_array($_SESSION)) {
        $_SESSION['bc_signup_source'] = ['user_id' => $user_id, 'source' => $source];
    }
    try {
        if (!bumperchat_signup_source_column_ready($conn)) {
            return;
        }
        $stmt = $conn->prepare("UPDATE google_users SET signup_source = ? WHERE id = ? AND (signup_source IS NULL OR signup_source = '')");
        if ($stmt) {
            $stmt->bind_param('si', $source, $user_id);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('bumperchat_remember_signup_source: update failed');
    }
}

/** True for an account created on Bumperchat that owns no normal 3WordID (see bumperchat_signup_source). */
function bumperchat_signup_is_bumperchat($user, ?array $rows = null): bool
{
    if (bumperchat_signup_source($user) !== 'bumperchat') {
        return false;
    }
    if ($rows === null) {
        $rows = [];
        $user_id = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
        if ($user_id > 0 && function_exists('db_3wordid_list')) {
            try {
                $list = db_3wordid_list($user_id);
                $rows = is_array($list) ? $list : [];
            } catch (Throwable $e) {
                $rows = [];
            }
        }
    }
    return !$rows || bumperchat_plate_only_account($rows);
}

/** True when this account ever started a Bumperchat free month (billing_trials). */
function bumperchat_user_had_trial(int $user_id): bool
{
    if ($user_id < 1 || !function_exists('billing_schema_ready') || !function_exists('get_db_conn')) {
        return false;
    }
    try {
        if (!billing_schema_ready()) {
            return false;
        }
        $conn = get_db_conn();
        $stmt = $conn ? $conn->prepare('SELECT 1 FROM billing_trials WHERE user_id = ? LIMIT 1') : null;
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return is_array($row);
    } catch (Throwable $e) {
        error_log('bumperchat_user_had_trial: lookup failed');
        return false;
    }
}

/**
 * Where a login goes for an account of $origin, given the Bumperchat page it asked for ($asked,
 * a safe next or ''). Returns:
 *   ''      Bumperchat account: the normal Bumperchat routing (chats, claim, pay)
 *   'list'  3wordID account, nothing asked: the 3wordID list (3wid_list.php)
 *   'claim' 3wordID account that asked to claim a plate: the claim flow
 *   a page  3wordID account that asked for another Bumperchat page (plate chat, leave a message)
 */
function bumperchat_login_target_by_origin(string $origin, string $asked): string
{
    if ($origin !== '3wordid') {
        return '';
    }
    $page = (string) strtok($asked, '?');
    if ($asked === '' || in_array($page, ['list_messages.php', 'chat.php', 'index.php', 'login.php'], true)) {
        return 'list';
    }
    if (preg_match('/^(claim|claim_register|claim_plate)\.php$/', $page)) {
        return 'claim';
    }
    return $asked;
}

/** The 3wordID list page, relative to the running script (web root, /bumperchat/ or /login/). */
function bumperchat_main_list_url(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/x.php'))), '/');
    return preg_match('#/(bumperchat|login)$#', $dir) ? '../3wid_list.php' : '3wid_list.php';
}

/** Leave Bumperchat completely: no Bumperchat login flag and no Bumperchat context. */
function bumperchat_leave_for_main_site(): void
{
    unset($_SESSION['bumperchat']);
    bumperchat_ctx_forget();
}

/**
 * For the main-site pages a Bumperchat account must not land on (list, add, edit, settings):
 * send a Bumperchat account to the Bumperchat chat view (or to plate registration when it has
 * no plate yet). A 3wordID account always stays on the main site, also after a Bumperchat
 * login. Call after the login check.
 */
function bumperchat_route_chat_only(array $user, string $target = 'bumperchat/list_messages.php'): void
{
    if (bumperchat_account_origin($user) === 'bumperchat') {
        bumperchat_mark_session(bumperchat_session_words());
        if ($target === 'bumperchat/list_messages.php' && !bumperchat_user_has_plate($user)
            && !bumperchat_signup_is_bumperchat($user)) {
            bumperchat_set_notice('bc.first_register_plate');
            $target = 'bumperchat/claim.php';
        }
        header('Location: ' . $target);
        exit;
    }
    // A 3wordID account on a main-site page: not in Bumperchat context any more
    bumperchat_leave_for_main_site();
}

/** Remember the chosen plate country for this session (kept in sync across Bumperchat pages). */
function bumperchat_remember_country(string $code): void
{
    $code = strtoupper(trim($code));
    if ($code !== '' && bumperchat_country($code) && isset($_SESSION) && is_array($_SESSION)) {
        $_SESSION['bc_country'] = $code;
    }
}

/** Remembered country (session), else the detected default (geo / Accept-Language / NL). */
function bumperchat_remembered_country(): string
{
    $code = strtoupper((string) ($_SESSION['bc_country'] ?? ''));
    if ($code !== '' && bumperchat_country($code)) {
        return $code;
    }
    return bumperchat_default_country();
}

/**
 * Where "Continue with Google" goes: bumperchat/google.php stores a safe return path in the
 * session and sends the visitor to the existing Google login (login/welcome.php callback).
 */
function bumperchat_google_start_url(string $next = ''): string
{
    $next = bumperchat_safe_next($next, '');
    return 'google.php' . ($next !== '' ? '?next=' . rawurlencode($next) : '');
}

function bumperchat_session_words(): string
{
    return (string) ($_SESSION['bumperchat']['words'] ?? '');
}

/** Small car mark used in the Bumperchat header. */
function bumperchat_car_icon(int $size = 20): string
{
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . '<path d="M5 17H3v-5l2-5h14l2 5v5h-2"></path><path d="M3 12h18"></path><circle cx="7.5" cy="17" r="2"></circle><circle cx="16.5" cy="17" r="2"></circle><path d="M9.5 17h5"></path></svg>';
}

/** Globe mark of the country picker button (chat view). */
function bumperchat_globe_icon(int $size = 18): string
{
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . '<circle cx="12" cy="12" r="10"></circle><path d="M2 12h20"></path><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path></svg>';
}

/** Small round help icon (help.php) for the header. */
function bumperchat_help_icon(int $size = 18): string
{
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . '<circle cx="12" cy="12" r="10"></circle><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 2.5-3 4.5"></path><path d="M12 17.5h.01"></path></svg>';
}

/** Settings gear in the My chats top bar (list_messages.php): opens account.php. */
function bumperchat_settings_button(): string
{
    $label = htmlspecialchars(t_plain('bc.settings'), ENT_QUOTES, 'UTF-8');
    return '<a class="tb-btn" href="account.php" title="' . $label . '" aria-label="' . $label . '">'
        . '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . '<circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg></a>';
}

/** Header of every Bumperchat page. $user: logged-in user or null. */
function bumperchat_header($user): string
{
    bumperchat_ctx_remember();
    $out = '<header class="site-header bc-header">'
        . '<a class="brand bc-brand" href="index.php"><span class="brand-mark bc-mark">' . bumperchat_car_icon(18) . '</span>'
        . '<span>Bumperchat<span class="bc-by">' . t('bc.by_3wordid') . '</span></span></a>'
        . '<div class="header-actions">'
        . '<a class="bc-help-ico" href="help.php" title="' . htmlspecialchars(t_plain('bc.help_link'), ENT_QUOTES, 'UTF-8') . '" aria-label="' . htmlspecialchars(t_plain('bc.help_link'), ENT_QUOTES, 'UTF-8') . '">' . bumperchat_help_icon() . '</a>'
        . lang_switcher();
    if ($user) {
        $out .= '<a class="btn btn-ghost bc-hide-sm" href="list_messages.php">' . t('bc.my_chats') . '</a>'
            . '<a class="btn btn-ghost bc-hide-sm" href="account.php">' . t('bc.account') . '</a>'
            . '<a class="btn btn-primary" href="logout.php">' . t('bc.logout') . '</a>';
    }
    // Visitors: no login button in the top-right corner. The login entry is the "Log in"
    // button in the search card on bumperchat/index.php.
    return $out . '</div></header>';
}

/**
 * Last successfully used Bumperchat sign-in identifier (email, 3WordID or
 * plate). Stored only when the visitor ticks "remember this sign-in name".
 * Never a password or other secret. Path is scoped to Bumperchat.
 */
function bumperchat_ident_cookie_name(): string
{
    return 'BCIDENT';
}

function bumperchat_ident_cookie_path(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/bumperchat/index.php'));
    if (preg_match('#^(.*?)/bumperchat(?:/[^/]*)?$#', $script, $m)) {
        return ($m[1] === '' ? '' : $m[1]) . '/bumperchat';
    }
    $dir = dirname($script);
    if ($dir === '/' || $dir === '.' || $dir === '\\') {
        return '/';
    }
    return $dir;
}

function bumperchat_ident_clean(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || strpbrk($raw, "\r\n") !== false) {
        return '';
    }
    $raw = preg_replace('/[\x00-\x1F\x7F]+/', '', $raw) ?? '';
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (strlen($raw) > 255) {
        $raw = function_exists('mb_substr') ? mb_substr($raw, 0, 255) : substr($raw, 0, 255);
    }
    return $raw;
}

function bumperchat_ident_cookie_options(int $expires): array
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    return [
        'expires'  => $expires,
        'path'     => bumperchat_ident_cookie_path(),
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function bumperchat_ident_cookie_read(): string
{
    return bumperchat_ident_clean((string) ($_COOKIE[bumperchat_ident_cookie_name()] ?? ''));
}

function bumperchat_ident_cookie_save(string $identifier): void
{
    $value = bumperchat_ident_clean($identifier);
    if ($value === '' || PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    $name = bumperchat_ident_cookie_name();
    setcookie($name, $value, bumperchat_ident_cookie_options(time() + (365 * 86400)));
    $_COOKIE[$name] = $value;
}

function bumperchat_ident_cookie_clear(): void
{
    $name = bumperchat_ident_cookie_name();
    unset($_COOKIE[$name]);
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie($name, '', bumperchat_ident_cookie_options(time() - 3600));
}

/** True when the visitor asked to drop the saved sign-in name (CSRF required). */
function bumperchat_ident_forget_requested(): bool
{
    $token = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($_POST['forget_identifier'])) {
        $token = (string) ($_POST['csrf_token'] ?? '');
    } elseif (isset($_GET['forget_identifier'])) {
        $token = (string) ($_GET['csrf_token'] ?? '');
    } else {
        return false;
    }
    $session = (string) ($_SESSION['csrf_token'] ?? '');
    return $session !== '' && $token !== '' && hash_equals($session, $token);
}

/**
 * If the visitor asked to forget the saved identifier, clear it and reload
 * the current Bumperchat page (without the query string).
 */
function bumperchat_ident_handle_forget(): void
{
    if (!bumperchat_ident_forget_requested()) {
        return;
    }
    bumperchat_ident_cookie_clear();
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    $self = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    if (!preg_match('/^[a-z0-9_]+\.php$/', $self)) {
        $self = 'index.php';
    }
    header('Location: ' . $self, true, 303);
    exit;
}

/** "Not you?" link that clears BCIDENT and returns to this page. */
function bumperchat_ident_forget_href(string $page = ''): string
{
    if ($page === '') {
        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    }
    if (!preg_match('/^[a-z0-9_]+\.php$/', $page)) {
        $page = 'index.php';
    }
    $token = (string) ($_SESSION['csrf_token'] ?? '');
    return $page . '?forget_identifier=1&csrf_token=' . rawurlencode($token);
}

/** Account label next to the homepage search box: name, plate, or both. */
function bumperchat_home_signed_in_text($user): string
{
    $name = '';
    if (function_exists('account_holder_name')) {
        $name = trim((string) account_holder_name($user));
    } elseif (is_array($user)) {
        $name = trim((string) ($user['full_name'] ?? ''));
        if ($name === '') {
            $name = trim(trim((string) ($user['first_name'] ?? '')) . ' ' . trim((string) ($user['last_name'] ?? '')));
        }
    }
    $plate = '';
    if (is_array($user) && (int) ($user['id'] ?? 0) > 0 && function_exists('db_3wordid_list')) {
        try {
            $rows = db_3wordid_list((int) $user['id']);
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    if (!bumperchat_is_plate_row($r)) {
                        continue;
                    }
                    $words = trim((string) ($r['threeword'] ?? ''));
                    if ($words !== '') {
                        $plate = strtoupper($words);
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $plate = '';
        }
    }
    if ($name !== '' && $plate !== '') {
        return $name . ' · ' . $plate;
    }
    return $name !== '' ? $name : $plate;
}

/** Footer links of every Bumperchat page: terms and help. Both stay in Bumperchat context (no link to the main homepage). */
function bumperchat_footer_links(): string
{
    return '<a href="../terms.php?from=bumperchat#bumperchat">' . t('nav.terms') . '</a> · <a href="help.php">' . t('bc.help_link') . '</a>';
}

/** Google "G" mark for the login button (inline SVG, no external request). */
function bumperchat_google_icon(int $size = 18): string
{
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 48 48" aria-hidden="true" focusable="false">'
        . '<path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.1C12.4 13.6 17.7 9.5 24 9.5z"/>'
        . '<path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.3 5.5-4.8 7.2l7.5 5.8c4.4-4.1 7.1-10.1 7.1-17.5z"/>'
        . '<path fill="#FBBC05" d="M10.5 28.7a14.5 14.5 0 0 1 0-9.4l-7.9-6.1a24 24 0 0 0 0 21.6l7.9-6.1z"/>'
        . '<path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.5-5.8c-2.1 1.4-4.8 2.3-8.4 2.3-6.3 0-11.6-4.1-13.5-9.8l-7.9 6.1C6.5 42.6 14.6 48 24 48z"/></svg>';
}

/** Optional mobile number + SMS consent fields for the claim form. */
function bumperchat_notify_fields(string $phone_value = '', bool $consent = false): string
{
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $checked = $consent ? ' checked' : '';
    return '<label class="bc-label" for="notify_phone">' . t('bc.phone_label') . '</label>'
        . '<input id="notify_phone" name="notify_phone" class="bc-input" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="' . $e(t('bc.phone_ph')) . '" value="' . $e($phone_value) . '">'
        . '<p class="bc-meta">' . t('bc.phone_hint') . '</p>'
        . '<label class="bc-check-row">'
        . '<input type="checkbox" name="notify_sms_consent" value="1"' . $checked . '>'
        . '<span>' . t_raw('bc.sms_consent') . '</span></label>';
}

/** Upper-case letter/digit groups of a typed plate (spaces, dashes and dots separate). */
function bumperchat_plate_groups(string $plate): array
{
    $parts = preg_split('/[^A-Z0-9]+/', strtoupper($plate), -1, PREG_SPLIT_NO_EMPTY);
    return is_array($parts) ? $parts : [];
}

/** Split a compact plate where letters and digits change: "AB123C" -> ["AB","123","C"]. */
function bumperchat_plate_runs(string $s): array
{
    preg_match_all('/[A-Z]+|[0-9]+/', $s, $m);
    return $m[0] ?? [];
}

function bumperchat_fixed_split(string $compact, array $lengths): ?array
{
    $total = 0;
    foreach ($lengths as $n) {
        $total += (int) $n;
    }
    if (strlen($compact) !== $total) {
        return null;
    }
    $out = [];
    $at = 0;
    foreach ($lengths as $n) {
        $n = (int) $n;
        $out[] = substr($compact, $at, $n);
        $at += $n;
    }
    return $out;
}

/**
 * Country or region word shown as a fixed chip (never typed). Lower case,
 * matching the first word of plateToWords. Empty for three-mode countries (NL, …)
 * and for mixed-mode plates that already have three groups.
 */
function bumperchat_plate_prefix(array $entry, string $plate = '', string $region = ''): string
{
    $mode = (string) ($entry['mode'] ?? '');
    $strip = strtolower((string) ($entry['strip'] ?? ''));
    $reg = strtoupper(trim($region));
    $plate = bumperchat_strip_duplicate_prefix($entry, $plate, $region);
    $g = bumperchat_plate_groups($plate);

    if ($mode === 'prefix') {
        if (!empty($entry['three_ok']) && count($g) === 3) {
            return '';
        }
        return $strip;
    }
    if ($mode === 'mixed') {
        if (count($g) === 3) {
            return '';
        }
        $r = bumperchat_plate_runs(strtoupper(implode('', $g)));
        if (count($r) === 3) {
            return '';
        }
        if (count($g) === 2 || count($r) === 2) {
            return $strip;
        }
        return '';
    }
    if ($mode === 'region') {
        if ($reg === '' || empty($entry['regions']) || !isset($entry['regions'][$reg])) {
            return '';
        }
        if (count($g) === 1) {
            return $strip;
        }
        return strtolower($reg);
    }
    return '';
}

/**
 * Visible prefix in the plate field: the word in uppercase plus the
 * country's separator (dash or space). US/CA always use a dash, as in TX-ABC-1234.
 */
function bumperchat_plate_prefix_label(array $entry, string $plate = '', string $region = ''): string
{
    $prefix = bumperchat_plate_prefix($entry, $plate, $region);
    if ($prefix === '') {
        return '';
    }
    $sep = (($entry['mode'] ?? '') === 'region') ? '-' : bumperchat_plate_separator($entry);
    return strtoupper($prefix) . $sep;
}

/** Strip and region tokens a user might type in front of the real plate. */
function bumperchat_prefix_tokens(array $entry, string $region = ''): array
{
    $tokens = [];
    $mode = (string) ($entry['mode'] ?? '');
    if ($mode === 'three' || $mode === '') {
        return $tokens;
    }
    $strip = strtolower((string) ($entry['strip'] ?? ''));
    if ($strip !== '') {
        $tokens[] = $strip;
    }
    if ($mode === 'region') {
        $reg = strtolower(trim($region));
        if ($reg !== '' && $reg !== $strip) {
            $tokens[] = $reg;
        }
    }
    return $tokens;
}

/** Whether $plate is a complete plate for this country, without peeling a prefix. */
function bumperchat_remainder_is_complete(array $entry, string $plate, string $region = ''): bool
{
    if (bumperchat_plate_to_words_raw($entry, $plate, $region) === '') {
        return false;
    }
    $mode = (string) ($entry['mode'] ?? '');
    $g = bumperchat_plate_groups($plate);
    $r = bumperchat_plate_runs(strtoupper(implode('', $g)));
    if ($mode === 'prefix' || $mode === 'mixed') {
        if (count($g) === 2 || count($r) === 2) {
            return true;
        }
        if (( $mode === 'mixed' || !empty($entry['three_ok']) ) && (count($g) === 3 || count($r) === 3)) {
            return true;
        }
        return false;
    }
    if ($mode === 'region') {
        return count($g) === 1 || count($g) === 2;
    }
    return false;
}

/**
 * If the user typed the country/region prefix in front of the plate
 * (FIN ABC-123, ON ABCD 123), drop that leading duplicate. Does not peel
 * a leading group that is itself the plate (FIN-123 stays FIN-123).
 */
function bumperchat_strip_duplicate_prefix(array $entry, string $raw, string $region = ''): string
{
    $tokens = bumperchat_prefix_tokens($entry, $region);
    if (!$tokens || trim($raw) === '') {
        return $raw;
    }

    $groups = bumperchat_plate_groups($raw);
    $i = 0;
    while ($i < count($groups) && in_array(strtolower($groups[$i]), $tokens, true)) {
        $i++;
    }
    if ($i > 0 && $i < count($groups)) {
        $rest = implode(' ', array_slice($groups, $i));
        if (bumperchat_remainder_is_complete($entry, $rest, $region)) {
            return $rest;
        }
    }

    // One blob, no separators: peel a 2+ letter country strip (FINABC123 → ABC123).
    // Not used for 1-letter strips (S, E, M, …) or region codes, which can be
    // the start of a real letter group.
    if (count($groups) === 1) {
        $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $raw));
        $strip = strtoupper((string) ($entry['strip'] ?? ''));
        $mode = (string) ($entry['mode'] ?? '');
        if ($strip !== '' && strlen($strip) >= 2 && ($mode === 'prefix' || $mode === 'mixed')
            && strncmp($compact, $strip, strlen($strip)) === 0 && strlen($compact) > strlen($strip)) {
            $rest = substr($compact, strlen($strip));
            if (bumperchat_remainder_is_complete($entry, $rest, $region)) {
                return $rest;
            }
        }
    }

    return $raw;
}

/**
 * Same rules as js/bumperchat.js plateToWords(): one country entry from
 * plate_formats.json, the typed plate, and (for US/CA) the region code.
 * Returns the three words (lower case, spaces) or '' when the plate does not fit.
 */
function bumperchat_plate_to_words(array $entry, string $plate, string $region = ''): string
{
    $plate = bumperchat_strip_duplicate_prefix($entry, $plate, $region);
    return bumperchat_plate_to_words_raw($entry, $plate, $region);
}

/** plateToWords without peeling a typed prefix; used by the peeler itself. */
function bumperchat_plate_to_words_raw(array $entry, string $plate, string $region = ''): string
{
    $g = bumperchat_plate_groups($plate);
    $compact = implode('', $g);
    $strip = strtolower((string) ($entry['strip'] ?? ''));
    $out = null;
    if ($compact === '' || strlen($compact) > 20) {
        return '';
    }
    $official = bumperchat_unique_fit_any_pattern($entry, $compact, false);
    $mixed_official = bumperchat_patterns_have_mixed(is_array($entry['group_patterns'] ?? null) ? $entry['group_patterns'] : []);

    $mode = (string) ($entry['mode'] ?? '');
    if ($mode === 'three') {
        if (count($g) === 3) {
            $out = $g;
        } elseif ($official && count($official) === 3) {
            $out = $official;
        } elseif (!empty($entry['fixed']) && is_array($entry['fixed'])) {
            $out = bumperchat_fixed_split($compact, $entry['fixed']);
        }
        if (!$out && !$mixed_official) {
            $r = bumperchat_plate_runs($compact);
            if (count($r) === 3) {
                $out = $r;
            }
        }
    } elseif ($mode === 'mixed') {
        if (count($g) === 3) {
            $out = $g;
        } elseif ($official && count($official) === 3) {
            $out = $official;
        } elseif ($official && count($official) === 2) {
            $out = array_merge([$strip], $official);
        } elseif (!$mixed_official) {
            $r2 = bumperchat_plate_runs($compact);
            if (count($r2) === 3) {
                $out = $r2;
            } elseif (count($r2) === 2) {
                $out = array_merge([$strip], $r2);
            } elseif (count($g) === 2) {
                $out = array_merge([$strip], $g);
            }
        } elseif (count($g) === 2 && (($official && count($official) === 2) || bumperchat_groups_match_official($entry, $g))) {
            $out = array_merge([$strip], $g);
        }
    } elseif ($mode === 'prefix') {
        $has_patterns = !empty($entry['group_patterns']) && is_array($entry['group_patterns']);
        $r3 = $has_patterns ? [] : bumperchat_plate_runs($compact);
        if (count($g) === 3 && !empty($entry['three_ok'])) {
            $out = $g;
        } elseif ($official && count($official) === 2) {
            $out = array_merge([$strip], $official);
        } elseif ($official && count($official) === 3 && !empty($entry['three_ok'])) {
            $out = $official;
        } elseif (count($g) === 2 && bumperchat_groups_match_official($entry, $g)) {
            $out = array_merge([$strip], $g);
        } elseif (count($r3) === 2) {
            $out = array_merge([$strip], $r3);
        } elseif (!$has_patterns && count($g) === 2) {
            $out = array_merge([$strip], $g);
        } elseif (count($g) === 1 && strlen($compact) >= 3 && preg_match('/^[0-9]+$/', $compact)) {
            $out = [$strip, substr($compact, 0, 2), substr($compact, 2)];
        }
    } elseif ($mode === 'region') {
        $reg = strtoupper($region);
        if (empty($entry['regions']) || !is_array($entry['regions']) || !isset($entry['regions'][$reg])) {
            return '';
        }
        if (count($g) === 2) {
            $out = array_merge([$reg], $g);
        } elseif (count($g) === 1) {
            $out = [$strip, $reg, $g[0]];
        }
    }

    if (!$out || count($out) !== 3) {
        return '';
    }
    return strtolower(implode(' ', $out));
}

/** One country from plate_formats.json, or null. */
function bumperchat_country(string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return null;
    }
    foreach (bumperchat_formats()['countries'] as $c) {
        if (isset($c['code']) && strtoupper((string) $c['code']) === $code) {
            return $c;
        }
    }
    return null;
}

function bumperchat_csrf_ok(): bool
{
    $a = (string) ($_SESSION['csrf_token'] ?? '');
    $b = (string) ($_POST['csrf_token'] ?? '');
    return $a !== '' && hash_equals($a, $b);
}

function bumperchat_csrf_field(): string
{
    $t = htmlspecialchars((string) ($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $t . '">';
}

/** Subtle "Dispute ownership" link to dispute.php?words=… */
function bumperchat_dispute_link(string $words): string
{
    $words = bumperchat_normalize_words($words);
    if ($words === '') {
        return '';
    }
    return '<p class="bc-dispute"><a href="dispute.php?words=' . rawurlencode($words) . '">'
        . t('bc.dispute_link') . '</a></p>';
}

/**
 * Next steps when a plate is already claimed.
 * Send-message goes to the existing 3wid_forward.php route used by the
 * Bumperchat homepage and chat page for a claimed plate.
 * $opts: logged_in (bool), retry (bool, default true).
 */
function bumperchat_taken_actions(string $words, array $opts = []): string
{
    $words = bumperchat_normalize_words($words);
    if ($words === '') {
        return '';
    }
    $logged_in = !empty($opts['logged_in']);
    $retry = array_key_exists('retry', $opts) ? !empty($opts['retry']) : true;
    $out = '<div class="bc-taken-actions">';
    $out .= '<a class="btn btn-primary" href="../3wid_forward.php?from=bumperchat&amp;threewords=' . rawurlencode($words) . '">'
        . t('bc.send_to_plate') . '</a>';
    if (!$logged_in) {
        $next = 'claim.php?words=' . rawurlencode($words);
        $out .= '<a class="btn btn-ghost" href="login.php?next=' . rawurlencode($next) . '">'
            . t('bc.taken_login') . '</a>';
    }
    if ($retry) {
        $out .= '<a class="btn btn-ghost" href="claim.php?new=1">' . t('bc.try_another') . '</a>';
    }
    $out .= '</div>' . bumperchat_dispute_link($words);
    return $out;
}

/** Claim-flow state kept in the session (country, region, plate, words). */
function bumperchat_claim_state(): array
{
    $s = $_SESSION['bc_claim'] ?? [];
    return is_array($s) ? $s : [];
}

function bumperchat_claim_state_set(array $patch): array
{
    $s = array_merge(bumperchat_claim_state(), $patch);
    $_SESSION['bc_claim'] = $s;
    return $s;
}

function bumperchat_claim_state_clear(): void
{
    unset($_SESSION['bc_claim']);
}

/**
 * Safe relative Bumperchat path for the login ?next= parameter.
 * Rejects absolute URLs and paths outside this folder (open-redirect).
 */
function bumperchat_safe_next(?string $next, string $fallback = 'list_messages.php'): string
{
    $next = (string) $next;
    if ($next === '') {
        return $fallback;
    }
    if (!preg_match('/^(claim|claim_plate|claim_register|chat|list_messages|compose|plate_help|pay|pay_return|index|login|pending_send|plate_chat|dispute|help|google_details|account|forgot|reset)\.php(?:\?[A-Za-z0-9_\-=.+&%]*)?$/', $next)) {
        return $fallback;
    }
    return $next;
}

/** Current Bumperchat script name, for the top-right login return URL. */
function bumperchat_current_return(): string
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($script, ['pending_send.php', 'claim.php', 'dispute.php'], true)) {
        $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($qs !== '') {
            $script .= '?' . $qs;
        }
    }
    return bumperchat_safe_next($script, 'index.php');
}

/**
 * Switch a Bumperchat account on: record the privacy consent that list_messages.php and the
 * pending-message pages require (3wid_privacy_consent.php). Plate registration and a
 * Bumperchat sign-in call this, so a new plate account is never stuck on the consent page.
 */
function bumperchat_activate_user($conn, int $user_id): void
{
    if ($user_id < 1 || !$conn) {
        return;
    }
    try {
        $stmt = $conn->prepare('UPDATE google_users SET privacy_consent = 1 WHERE id = ? AND (privacy_consent IS NULL OR privacy_consent <> 1)');
        if ($stmt) {
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('bumperchat_activate_user: failed');
    }
}

/**
 * External sign-in providers a Bumperchat account can use. Google is built in; add
 * 'apple' or 'facebook' here (and a start URL) when those logins are added.
 * Returns provider => ['label' => lang key, 'url' => start URL, 'icon' => inline SVG].
 */
function bumperchat_external_login_providers(string $next = ''): array
{
    return [
        'google' => [
            'label' => 'bc.google_btn',
            'url'   => bumperchat_google_start_url($next),
            'icon'  => bumperchat_google_icon(),
        ],
    ];
}

/**
 * How an account signs in on the Bumperchat login page:
 *   'password'           -> show the password field
 *   'google' (or later 'apple' / 'facebook') -> show that provider's button
 *
 * A stored password always wins (a Google user who set a password through the reset
 * link can use either, and the password field works). Without a password, the stored
 * google_users.auth_provider is used when it names a known external provider; otherwise
 * the account is a Google account (Google accounts are created without a password).
 */
function bumperchat_account_login_method(?array $user): string
{
    if (!is_array($user)) {
        return 'password';
    }
    if (!empty($user['password_hash'])) {
        return 'password';
    }
    $stored = strtolower(trim((string) ($user['auth_provider'] ?? '')));
    $external = bumperchat_external_login_providers();
    if ($stored !== '' && $stored !== 'password' && isset($external[$stored])) {
        return $stored;
    }
    return 'google';
}

/**
 * Login method for a typed identifier (email, 3WordID or licence plate), using the same
 * lookups as email_auth_login(). Unknown, ambiguous (plate collision) or deactivated
 * accounts return 'password', so the next step looks like a normal password step and
 * a failed password gives the generic error.
 */
function bumperchat_identifier_login_method($conn, string $identifier, string $country = ''): string
{
    if (!function_exists('email_auth_is_email')) {
        $file = __DIR__ . '/email_auth.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
    if (!function_exists('email_auth_is_email') || !$conn) {
        return 'password';
    }
    $identifier = trim($identifier);
    if ($identifier === '') {
        return 'password';
    }
    $ids = [];
    if (email_auth_is_email($identifier)) {
        $found = email_auth_find_email_user_id($conn, strtolower($identifier));
        if ($found > 0) {
            $ids[] = $found;
        }
    } else {
        $ids = email_auth_user_ids_for_words($conn, email_auth_identifier_words($identifier, $country));
    }
    $user_id = email_auth_unique_user_id($ids);
    if ($user_id < 1) {
        return 'password';
    }
    try {
        $stmt = $conn->prepare('SELECT * FROM google_users WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return 'password';
        }
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('bumperchat_identifier_login_method: lookup failed');
        return 'password';
    }
    if (!is_array($row) || (int) ($row['user_type'] ?? 0) === 9) {
        return 'password';
    }
    return bumperchat_account_login_method($row);
}

/**
 * After a Bumperchat login: if the claim flow already has validated words,
 * claim the plate (logged-in users skip registration) and go to chat or pay.
 * Otherwise go to $next (a safe relative path).
 */
function bumperchat_after_login_redirect(array $user, string $next = 'list_messages.php', bool $just_created = false, ?string $requested_next = null): void
{
    // Visitor plate chat: a message kept for "Register for a reply" is delivered now, and the
    // visitor lands in that plate's chat.
    // (A draft kept for "Create account" is not delivered here: it goes out right after the
    // plate is claimed below, from the account that owns that plate.)
    $outbox_url = bumperchat_outbox_create_pending() ? '' : bumperchat_outbox_deliver_after_login($user);
    if ($outbox_url !== '') {
        bumperchat_mark_session('');
        header('Location: ' . bumperchat_href($outbox_url));
        exit;
    }
    // A 3wordID account (first registered on 3wordID.com) lands on the 3wordID list, also after
    // a Bumperchat login. Only a page it asked for itself (claim a plate, a plate chat, leave a
    // message) is honoured. $requested_next is the next the visitor really asked for (login.php
    // passes it; a next made up from leftover claim state is not a request). An account created
    // by this very login (Google through Bumperchat) is a Bumperchat account.
    $origin = $just_created ? 'bumperchat' : bumperchat_account_origin($user);
    $asked = bumperchat_safe_next($requested_next ?? $next, '');
    $go = bumperchat_login_target_by_origin($origin, $asked);
    if ($go === 'list') {
        // "Create account" draft from a plate chat, logged in with this account's own plate: send it once
        $own_words = bumperchat_normalize_words((string) (bumperchat_claim_state()['words'] ?? ''));
        if ($own_words !== '' && bumperchat_outbox_create_pending() && function_exists('db_3wordid_get_threeword')) {
            $own = db_3wordid_get_threeword($own_words);
            if (is_array($own) && (int) ($own['user_id'] ?? 0) === (int) ($user['id'] ?? 0)) {
                bumperchat_outbox_deliver_after_create($user, $own_words);
            }
        }
        bumperchat_claim_state_clear();
        bumperchat_leave_for_main_site();
        header('Location: ' . bumperchat_main_list_url());
        exit;
    }
    if ($go !== '' && $go !== 'claim') {
        bumperchat_claim_state_clear();
        bumperchat_mark_session('');
        header('Location: ' . bumperchat_href($go));
        exit;
    }
    if ($go === 'claim') {
        // An explicit claim ("This is my license plate!"): the claim flow below.
        $next = $asked;
    }
    $state = bumperchat_claim_state();
    $words = bumperchat_normalize_words((string) ($state['words'] ?? ''));
    bumperchat_mark_session($words);
    // Every Bumperchat sign-in (password or Google) switches the account on.
    $bc_conn = function_exists('get_db_conn') ? get_db_conn() : null;
    bumperchat_activate_user($bc_conn, (int) ($user['id'] ?? 0));
    $dest = bumperchat_login_destination($user, $next, $just_created);
    if ($words !== '') {
        $own = function_exists('db_3wordid_get_threeword') ? db_3wordid_get_threeword($words) : null;
        if (is_array($own) && (int) ($own['user_id'] ?? 0) === (int) ($user['id'] ?? 0)) {
            if (function_exists('plate_billing_requires_payment') && plate_billing_requires_payment($own)) {
                header('Location: ' . bumperchat_href('pay.php?words=' . rawurlencode($words)));
                exit;
            }
            bumperchat_claim_state_clear();
            $back = bumperchat_outbox_deliver_after_create($user, $words);
            header('Location: ' . bumperchat_href($back !== '' ? $back : 'list_messages.php'));
            exit;
        }
        $taken = is_array($own) || (function_exists('db_3wordid_exists') && db_3wordid_exists($words));
        if (!$taken) {
            bumperchat_try_claim_and_redirect($user, $words, $state['notify_post'] ?? []);
        }
        // Already claimed by someone else: fall through to plate registration.
    }
    if ($dest === 'claim.php' && !bumperchat_user_has_plate($user)) {
        // An account created on Bumperchat through "Create account" (no plate yet) lands on
        // the Bumperchat chats, not on plate registration. A claim it asked for stays claim.
        $explicit_claim = preg_match('/^(claim|claim_register|claim_plate)\.php/', (string) $next) === 1;
        if (!$explicit_claim && $words === '' && bumperchat_signup_is_bumperchat($user)) {
            bumperchat_claim_state_clear();
            header('Location: ' . bumperchat_href('list_messages.php'));
            exit;
        }
        bumperchat_set_notice('bc.first_register_plate');
    }
    header('Location: ' . bumperchat_href(bumperchat_safe_next($dest, 'claim.php')));
    exit;
}

/**
 * After a successful register or an explicit claim, create the plate when it is free.
 * Redirects to chat (trial/paid/unbilled) or the pay page (already used the free month).
 * $post is the claim form POST (phone + SMS consent); empty means no number.
 */
function bumperchat_try_claim_and_redirect(array $user, string $words, array $post = []): void
{
    if ($words === '' || (function_exists('db_3wordid_exists') && db_3wordid_exists($words))) {
        header('Location: ' . bumperchat_href('list_messages.php'));
        exit;
    }
    $notify = ['ok' => true, 'phone' => null, 'consent' => false, 'error' => ''];
    if (function_exists('notify_read_claim_post') && $post) {
        $notify = notify_read_claim_post($post);
    }
    if (!$notify['ok']) {
        $GLOBALS['error'] = $notify['error'];
        $GLOBALS['user'] = $user;
        return;
    }
    if (!function_exists('bumperchat_claim_plate')) {
        $GLOBALS['error'] = 'bc.err_claim_failed';
        $GLOBALS['user'] = $user;
        return;
    }
    $result = bumperchat_claim_plate($user, $words, $notify);
    if (!$result['ok']) {
        $GLOBALS['error'] = $result['error'];
        $GLOBALS['user'] = $user;
        return;
    }
    bumperchat_mark_session($words);
    bumperchat_claim_state_clear();
    // "Create account" from a plate chat: the draft goes out now, from the new plate
    $back = bumperchat_outbox_deliver_after_create($user, $words);
    if (($result['state'] ?? '') === 'expired') {
        header('Location: ' . bumperchat_href('pay.php?words=' . rawurlencode($words)));
        exit;
    }
    header('Location: ' . bumperchat_href($back !== '' ? $back : 'list_messages.php'));
    exit;
}

/** Visual 1–2–3 progress for the claim flow. $current is 1, 2 or 3. */
function bumperchat_flow_steps(int $current): string
{
    $items = [
        1 => ['claim.php', 'bc.flow_1'],
        2 => ['claim_plate.php', 'bc.flow_2'],
        3 => ['claim_register.php', 'bc.flow_3'],
    ];
    $out = '<ol class="bc-flow" aria-label="' . htmlspecialchars(t('bc.flow_label'), ENT_QUOTES, 'UTF-8') . '">';
    foreach ($items as $n => [$href, $key]) {
        $class = 'bc-flow-step';
        if ($n === $current) {
            $class .= ' is-current';
        } elseif ($n < $current) {
            $class .= ' is-done';
        }
        $label = $n . '. ' . t($key);
        if ($n < $current) {
            $out .= '<li class="' . $class . '"><a href="' . $href . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></li>';
        } else {
            $out .= '<li class="' . $class . '"><span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span></li>';
        }
    }
    return $out . '</ol>';
}

/**
 * HTML for one country's formatting rule, examples and optional note.
 * Used on the country step (all countries, one revealed) and as a recap later.
 */
function bumperchat_country_rules_html(array $c): string
{
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $name = bumperchat_text($c['name'] ?? '');
    $html = '<div class="bc-country-head">'
        . '<span class="bc-strip">' . $e($c['strip'] ?? '') . '</span>'
        . '<strong>' . $e($name) . '</strong>'
        . '<code class="bc-format">' . $e($c['format'] ?? '') . '</code>';
    if (!empty($c['uncertain'])) {
        $html .= '<span class="bc-pill" title="' . $e(t('bc.uncertain_title')) . '">' . $e(t('bc.uncertain')) . '</span>';
    }
    $html .= '</div>';
    $html .= '<p class="bc-format-rule">' . $e(bumperchat_text($c['rule'] ?? '')) . '</p>';
    $html .= '<p class="bc-format-ex">';
    foreach ($c['examples'] ?? [] as $ex) {
        $parts = explode('|', (string) ($ex['plate'] ?? ''), 2);
        $shown = count($parts) === 2 ? $parts[0] . ' · ' . $parts[1] : ($ex['plate'] ?? '');
        $html .= '<span class="bc-ex"><span class="bc-ex-plate">' . $e($shown) . '</span> → <code>' . $e($ex['words'] ?? '') . '</code></span>';
    }
    $html .= '</p>';
    if (!empty($c['note'])) {
        $html .= '<p class="bc-format-note">' . $e(bumperchat_text($c['note'])) . '</p>';
    }
    return $html;
}

/** Primary separator in a country's format string (dash or space). */
function bumperchat_plate_separator(array $entry): string
{
    $format = preg_replace('/\[[^\]]*\]/', '', (string) ($entry['format'] ?? ''));
    return (is_string($format) && strpos($format, '-') !== false) ? '-' : ' ';
}

/**
 * Official group patterns from plate_formats.json. Same helpers as
 * js/bumperchat.js. Used only by the Bumperchat chain.
 * @return list<array{cls:?string,lit:?string,min:int,max:int}>|null
 */
function bumperchat_compile_group_pattern(string $src): ?array
{
    $slots = [];
    $i = 0;
    $len = strlen($src);
    while ($i < $len) {
        $cls = null;
        $lit = null;
        if ($src[$i] === '[') {
            $close = strpos($src, ']', $i);
            if ($close === false) {
                return null;
            }
            $body = substr($src, $i + 1, $close - $i - 1);
            if ($body === 'A-Z') {
                $cls = 'A-Z';
            } elseif ($body === '0-9') {
                $cls = '0-9';
            } elseif ($body === 'A-Z0-9' || $body === '0-9A-Z') {
                $cls = 'A-Z0-9';
            } elseif ($body === 'EH' || $body === 'HE') {
                $cls = 'EH';
            } else {
                return null;
            }
            $i = $close + 1;
        } elseif (preg_match('/[A-Z0-9]/', $src[$i])) {
            $lit = $src[$i];
            $i++;
        } else {
            return null;
        }
        $min = 1;
        $max = 1;
        if ($i < $len && $src[$i] === '{') {
            $end = strpos($src, '}', $i);
            if ($end === false) {
                return null;
            }
            $spec = explode(',', substr($src, $i + 1, $end - $i - 1));
            $min = (int) $spec[0];
            $max = isset($spec[1]) ? (int) $spec[1] : $min;
            if ($min < 1 || $max < $min) {
                return null;
            }
            $i = $end + 1;
        } elseif ($i < $len && $src[$i] === '?') {
            $min = 0;
            $max = 1;
            $i++;
        }
        $slots[] = ['cls' => $cls, 'lit' => $lit, 'min' => $min, 'max' => $max];
    }
    return $slots ?: null;
}

function bumperchat_slot_char_ok(array $slot, string $ch): bool
{
    if ($slot['lit'] !== null) {
        return $ch === $slot['lit'];
    }
    $cls = (string) ($slot['cls'] ?? '');
    if ($cls === 'A-Z') {
        return (bool) preg_match('/[A-Z]/', $ch);
    }
    if ($cls === '0-9') {
        return (bool) preg_match('/[0-9]/', $ch);
    }
    if ($cls === 'A-Z0-9') {
        return (bool) preg_match('/[A-Z0-9]/', $ch);
    }
    if ($cls === 'EH') {
        return (bool) preg_match('/[EH]/', $ch);
    }
    return false;
}

function bumperchat_slots_minmax(array $slots): array
{
    $min = 0;
    $max = 0;
    foreach ($slots as $slot) {
        $min += (int) $slot['min'];
        $max += (int) $slot['max'];
    }
    return ['min' => $min, 'max' => $max];
}

function bumperchat_slots_consume(array $slots, string $text, int $si, int $ti, bool $allow_partial): bool
{
    $nslots = count($slots);
    $len = strlen($text);
    if ($si === $nslots) {
        return $ti === $len || ($allow_partial && $ti <= $len);
    }
    if ($ti > $len) {
        return false;
    }
    $slot = $slots[$si];
    $max_take = min((int) $slot['max'], $len - $ti);
    for ($n = $max_take; $n >= (int) $slot['min']; $n--) {
        $ok = true;
        for ($k = 0; $k < $n; $k++) {
            if (!bumperchat_slot_char_ok($slot, $text[$ti + $k])) {
                $ok = false;
                break;
            }
        }
        if ($ok && bumperchat_slots_consume($slots, $text, $si + 1, $ti + $n, $allow_partial)) {
            return true;
        }
    }
    if ($allow_partial && $ti === $len && (int) $slot['min'] === 0) {
        return bumperchat_slots_consume($slots, $text, $si + 1, $ti, $allow_partial);
    }
    if ($allow_partial && $si === $nslots - 1 && $ti < $len) {
        $rest = $len - $ti;
        if ($rest < (int) $slot['min'] && $rest <= (int) $slot['max']) {
            $ok = true;
            for ($k = 0; $k < $rest; $k++) {
                if (!bumperchat_slot_char_ok($slot, $text[$ti + $k])) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }
    }
    if ($allow_partial && $si < $nslots && $ti === $len) {
        return true;
    }
    return false;
}

function bumperchat_group_full_match(string $pattern, string $text): bool
{
    $slots = bumperchat_compile_group_pattern($pattern);
    return $slots && $text !== '' && bumperchat_slots_consume($slots, $text, 0, 0, false);
}

function bumperchat_group_prefix_match(string $pattern, string $text): bool
{
    $slots = bumperchat_compile_group_pattern($pattern);
    if (!$slots) {
        return false;
    }
    if ($text === '') {
        return true;
    }
    return bumperchat_slots_consume($slots, $text, 0, 0, true);
}

/** True when typed groups are one complete official pattern (not a prefix). */
function bumperchat_groups_match_official(array $entry, array $groups): bool
{
    $list = $entry['group_patterns'] ?? [];
    if (!$groups || !is_array($list)) {
        return false;
    }
    foreach ($list as $pats) {
        if (!is_array($pats) || count($pats) !== count($groups)) {
            continue;
        }
        $ok = true;
        foreach ($pats as $i => $pat) {
            if (!bumperchat_group_full_match((string) $pat, (string) $groups[$i])) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            return true;
        }
    }
    return false;
}

function bumperchat_group_is_mixed(string $pattern): bool
{
    $has_digit = (bool) preg_match('/\[0-9\]/', $pattern);
    $has_letter = (bool) preg_match('/\[A-Z\]/', $pattern);
    $has_alnum = (bool) preg_match('/\[0-9A-Z\]|\[A-Z0-9\]/', $pattern);
    $has_eh = (bool) preg_match('/\[EH\]|\[HE\]/', $pattern);
    return $has_alnum || ($has_digit && $has_letter) || ($has_digit && $has_eh);
}

function bumperchat_patterns_have_mixed(array $patterns): bool
{
    foreach ($patterns as $groups) {
        if (!is_array($groups)) {
            continue;
        }
        foreach ($groups as $g) {
            if (bumperchat_group_is_mixed((string) $g)) {
                return true;
            }
        }
    }
    return false;
}

/** @param list<string> $group_patterns @return list<list<string>> */
function bumperchat_collect_pattern_fits(array $group_patterns, string $text, bool $allow_partial): array
{
    $fits = [];
    if ($text === '') {
        return $allow_partial ? [[]] : [];
    }
    $walker = function (int $gi, int $pos, array $acc) use (&$walker, $group_patterns, $text, $allow_partial, &$fits): void {
        if ($gi === count($group_patterns)) {
            if ($pos === strlen($text)) {
                $fits[] = $acc;
            }
            return;
        }
        if ($pos === strlen($text)) {
            if ($allow_partial) {
                $fits[] = $acc;
            }
            return;
        }
        $slots = bumperchat_compile_group_pattern((string) $group_patterns[$gi]);
        if (!$slots) {
            return;
        }
        $mm = bumperchat_slots_minmax($slots);
        $left = strlen($text) - $pos;
        $is_last = $gi === count($group_patterns) - 1;
        $max_len = min($mm['max'], $left);
        $min_len = $allow_partial ? 1 : $mm['min'];
        if ($min_len > $max_len && $allow_partial && $left > 0) {
            $min_len = 1;
        }
        for ($n = $max_len; $n >= $min_len; $n--) {
            $piece = substr($text, $pos, $n);
            $more = ($pos + $n) < strlen($text);
            $ok_full = bumperchat_slots_consume($slots, $piece, 0, 0, false);
            $ok_part = $allow_partial && !$more && bumperchat_slots_consume($slots, $piece, 0, 0, true);
            if ($more && !$ok_full) {
                continue;
            }
            if (!$more && !$ok_full && !$ok_part) {
                continue;
            }
            if ($more && $is_last) {
                continue;
            }
            $walker($gi + 1, $pos + $n, array_merge($acc, [$piece]));
        }
    };
    $walker(0, 0, []);
    return $fits;
}

/**
 * Official grouping when every matching pattern agrees on the same
 * group boundaries. Null when the plate is ambiguous or does not fit.
 * @return list<string>|null
 */
function bumperchat_unique_fit_any_pattern(array $entry, string $text, bool $allow_partial): ?array
{
    $list = $entry['group_patterns'] ?? [];
    if (!is_array($list)) {
        return null;
    }
    $all = [];
    foreach ($list as $groups) {
        if (!is_array($groups)) {
            continue;
        }
        foreach (bumperchat_collect_pattern_fits($groups, $text, $allow_partial) as $got) {
            $all[] = $got;
        }
    }
    if (!$all) {
        return null;
    }
    $key = implode("\0", $all[0]);
    foreach ($all as $got) {
        if (implode("\0", $got) !== $key) {
            return null;
        }
    }
    return $all[0];
}

function bumperchat_country_format_known(array $entry): bool
{
    return ($entry['format'] ?? '') !== ''
        || !empty($entry['fixed'])
        || (($entry['mode'] ?? '') === 'region')
        || !empty($entry['group_patterns']);
}

function bumperchat_join_formatted(array $parts, string $sep, bool $trailing): string
{
    $parts = array_values(array_filter($parts, static function ($g) {
        return $g !== '';
    }));
    $out = implode($sep, $parts);
    if ($trailing && $out !== '') {
        $out .= $sep;
    }
    return $out;
}

/**
 * Format a typed plate for the Bumperchat chain only (index, claim,
 * onboarding). Not used on the main 3WordID site or the create form.
 * When a country format is known, follow that format (including official
 * mixed letter/digit groups, also while typing). The generic letter/digit
 * split is only used when no country format is known, or when every official
 * group is a homogeneous run of letters or of digits. Same as formatPlate()
 * in js/bumperchat.js.
 */
function bumperchat_format_plate(array $entry, string $raw, string $region = ''): string
{
    $raw = bumperchat_strip_duplicate_prefix($entry, $raw, $region);
    $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $raw));
    if ($compact === '') {
        return '';
    }
    $sep = bumperchat_plate_separator($entry);
    $typed = strtoupper($raw);
    $trailing = (bool) preg_match('/[-.\\s]$/', $typed);
    $typed_groups = bumperchat_plate_groups($raw);
    $known = bumperchat_country_format_known($entry);
    $patterns = is_array($entry['group_patterns'] ?? null) ? $entry['group_patterns'] : [];
    $mode = (string) ($entry['mode'] ?? '');

    if ($mode === 'region') {
        return bumperchat_join_formatted($typed_groups, $sep, $trailing);
    }

    // If the user already typed exactly three groups, those are the three
    // words. Do not split mixed groups such as 2562AE 187 0 or DE 123E.
    if (count($typed_groups) === 3) {
        return bumperchat_join_formatted($typed_groups, $sep, $trailing);
    }

    if ($patterns) {
        if (count($typed_groups) <= 1) {
            $fitted = bumperchat_unique_fit_any_pattern($entry, $compact, true);
            if ($fitted) {
                return bumperchat_join_formatted($fitted, $sep, $trailing);
            }
        } else {
            $kept = [];
            foreach ($typed_groups as $g) {
                $keep_whole = false;
                foreach ($patterns as $groups) {
                    if (!is_array($groups)) {
                        continue;
                    }
                    foreach ($groups as $pat) {
                        $pat = (string) $pat;
                        if (bumperchat_group_full_match($pat, $g) || (bumperchat_group_is_mixed($pat) && bumperchat_group_prefix_match($pat, $g))) {
                            $keep_whole = true;
                            break 2;
                        }
                    }
                }
                if ($keep_whole) {
                    $kept[] = $g;
                } else {
                    $pieces = bumperchat_plate_runs($g);
                    $kept = array_merge($kept, $pieces ?: [$g]);
                }
            }
            if ($kept) {
                return bumperchat_join_formatted($kept, $sep, $trailing);
            }
        }
    }

    if (!empty($entry['fixed']) && is_array($entry['fixed']) && count($typed_groups) <= 1) {
        $parts = [];
        $at = 0;
        $len = strlen($compact);
        foreach ($entry['fixed'] as $n) {
            $n = (int) $n;
            if ($n < 1 || $at >= $len) {
                break;
            }
            $parts[] = substr($compact, $at, $n);
            $at += $n;
        }
        if ($at < $len) {
            $parts[] = substr($compact, $at);
        }
        return bumperchat_join_formatted($parts, $sep, $trailing);
    }

    if (!$known || !bumperchat_patterns_have_mixed($patterns)) {
        $parts = [];
        foreach ($typed_groups as $g) {
            foreach (bumperchat_plate_runs($g) as $r) {
                $parts[] = $r;
            }
        }
        return bumperchat_join_formatted($parts, $sep, $trailing);
    }
    return bumperchat_join_formatted($typed_groups, $sep, $trailing);
}

/** First example plate of a country, without a "STATE|" prefix. */
function bumperchat_plate_example(array $entry): string
{
    $ex = (string) ($entry['examples'][0]['plate'] ?? $entry['format'] ?? '');
    $parts = explode('|', $ex, 2);
    return count($parts) === 2 ? $parts[1] : $ex;
}

/** Visual style for the plate input: nl (yellow), na (US/Canada white), eu (white + blue band). */
function bumperchat_plate_style(string $code): string
{
    $code = strtoupper($code);
    if ($code === 'NL') {
        return 'nl';
    }
    if ($code === 'US' || $code === 'CA') {
        return 'na';
    }
    return 'eu';
}

/**
 * Country codes whose rules accept this plate (and region, for US/CA).
 * Used to auto-detect or suggest a country when the pattern is distinctive.
 */
function bumperchat_infer_countries(string $plate, string $region = ''): array
{
    $hits = [];
    if (trim($plate) === '') {
        return $hits;
    }
    foreach (bumperchat_formats()['countries'] as $c) {
        $code = (string) ($c['code'] ?? '');
        if ($code === '') {
            continue;
        }
        $reg = $region;
        if (($c['mode'] ?? '') === 'region' && $reg === '') {
            continue;
        }
        if (bumperchat_plate_to_words($c, $plate, $reg) !== '') {
            $hits[] = $code;
        }
    }
    return $hits;
}

/**
 * Countries whose official group_patterns uniquely fit this plate.
 * Loose mode-three rules (any three typed groups) are ignored here, so a
 * Dutch 99-XXX-9 plate is not also treated as French or German.
 * @return list<string>
 */
function bumperchat_infer_official_countries(string $plate, string $region = ''): array
{
    $hits = [];
    $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));
    if ($compact === '') {
        return $hits;
    }
    foreach (bumperchat_formats()['countries'] as $c) {
        if (empty($c['group_patterns']) || !is_array($c['group_patterns'])) {
            continue;
        }
        if (($c['mode'] ?? '') === 'region' && $region === '') {
            continue;
        }
        $fit = bumperchat_unique_fit_any_pattern($c, $compact, false);
        if (!$fit || bumperchat_plate_to_words($c, $plate, $region) === '') {
            continue;
        }
        $typed = bumperchat_plate_groups($plate);
        if (count($typed) > 1 && ($fit !== $typed)) {
            continue;
        }
        $hits[] = (string) ($c['code'] ?? '');
    }
    return array_values(array_filter($hits));
}

/** The only matching country code, or '' when none or more than one match.
 * Official group_patterns win when exactly one country matches them. */
function bumperchat_infer_country(string $plate, string $region = ''): string
{
    $official = bumperchat_infer_official_countries($plate, $region);
    if (count($official) === 1) {
        return $official[0];
    }
    if (count($official) > 1) {
        return '';
    }
    $hits = bumperchat_infer_countries($plate, $region);
    return count($hits) === 1 ? $hits[0] : '';
}

/**
 * Use $preferred when that country already accepts the plate; otherwise the
 * unique inferred country (official patterns first). Empty when still unknown.
 */
function bumperchat_pick_country_for_plate(string $plate, string $region = '', string $preferred = ''): string
{
    if ($plate === '') {
        return $preferred;
    }
    if ($preferred !== '') {
        $c = bumperchat_country($preferred);
        $needs_region = $c && !empty($c['regions']) && $region === '';
        if ($c && !$needs_region && bumperchat_plate_to_words($c, $plate, $region) !== '') {
            return $preferred;
        }
    }
    return bumperchat_infer_country($plate, $region);
}

/**
 * What a user typed as the recipient in the Bumperchat chat view -> the plate's three words.
 * Three words as typed stay as they are (normalised). Anything else ("AB-123-C", "ab123c") is
 * read as a licence plate with the official format of $country (default: the remembered
 * country), or of the one country it fits. '' when it is not a valid plate in any country.
 * Same formatter / validator as the claim flow.
 */
function bumperchat_plate_input_to_words(string $input, string $country = ''): string
{
    $input = trim($input);
    if ($input === '') {
        return '';
    }
    $words = bumperchat_normalize_words($input);
    if ($words !== '') {
        return $words;
    }
    $code = strtoupper($country);
    if ($code === '' || !bumperchat_country($code)) {
        $code = function_exists('bumperchat_remembered_country') ? bumperchat_remembered_country() : bumperchat_default_country();
    }
    $pick = bumperchat_pick_country_for_plate($input, '', $code);
    $entry = $pick !== '' ? bumperchat_country($pick) : null;
    if (!$entry || !empty($entry['regions'])) {
        return '';
    }
    $plate = bumperchat_format_plate($entry, $input, '');
    return bumperchat_plate_to_words($entry, $plate, '');
}

/**
 * From a 3WordID ("e 1234 bcd", "tx abc 1234", "ab 123 c"), recover a country,
 * optional US/CA region, and a formatted plate. When the first word is not a
 * known country or region prefix, country is left empty and the three words
 * are returned as the plate for the caller to format with a default country.
 *
 * @return array{country:string,region:string,plate:string,words:string}
 */

/** First words of non-region country examples, so "ab 123 c" is not treated as Alberta. */
function bumperchat_common_first_words(): array
{
    static $set = null;
    if ($set !== null) {
        return $set;
    }
    $set = [];
    foreach (bumperchat_formats()['countries'] as $c) {
        if (($c['mode'] ?? '') === 'region') {
            continue;
        }
        foreach ($c['examples'] ?? [] as $ex) {
            $w = bumperchat_normalize_words((string) ($ex['words'] ?? ''));
            if ($w === '') {
                continue;
            }
            $set[explode(' ', $w)[0]] = true;
        }
    }
    return $set;
}

function bumperchat_prefill_from_words(string $words): array
{
    $empty = ['country' => '', 'region' => '', 'plate' => '', 'words' => ''];
    $words = bumperchat_normalize_words($words);
    if ($words === '') {
        return $empty;
    }
    $parts = explode(' ', $words);
    $first = $parts[0];

    // US/CA region codes (TX, QC, ...) as the first word. Skip when that word
    // is also a common first group of an EU plate ("ab 123 c" is Dutch, not Alberta).
    $common_first = bumperchat_common_first_words();
    foreach (['US', 'CA'] as $code) {
        $c = bumperchat_country($code);
        if (!$c || empty($c['regions']) || !is_array($c['regions'])) {
            continue;
        }
        foreach ($c['regions'] as $reg => $_label) {
            if (strtoupper($first) !== strtoupper((string) $reg)) {
                continue;
            }
            if (isset($common_first[$first])) {
                break 2;
            }
            $rest = implode(' ', array_slice($parts, 1));
            $reg_up = strtoupper((string) $reg);
            return [
                'country' => $code,
                'region'  => $reg_up,
                'plate'   => bumperchat_format_plate($c, $rest, $reg_up),
                'words'   => $words,
            ];
        }
    }

    $matched = [];
    foreach (bumperchat_formats()['countries'] as $c) {
        $strip = strtolower((string) ($c['strip'] ?? ''));
        if ($strip !== '' && $strip === $first) {
            $matched[] = $c;
        }
    }
    if (count($matched) === 1) {
        $c = $matched[0];
        $mode = (string) ($c['mode'] ?? '');
        $rest = array_slice($parts, 1);
        $region = '';
        if ($mode === 'region' && $rest) {
            $maybe = strtoupper((string) $rest[0]);
            if (isset($c['regions'][$maybe])) {
                $region = $maybe;
                $rest = array_slice($rest, 1);
            }
        }
        return [
            'country' => (string) $c['code'],
            'region'  => $region,
            'plate'   => bumperchat_format_plate($c, implode(' ', $rest), $region),
            'words'   => $words,
        ];
    }

    return [
        'country' => '',
        'region'  => '',
        'plate'   => strtoupper(implode(' ', $parts)),
        'words'   => $words,
    ];
}

/**
 * Country code from server headers that already hold a lookup done at the
 * edge or in Apache (Cloudflare, mod_geoip, MaxMind). Never logs the value.
 */
function bumperchat_country_from_geo_headers(array $server): string
{
    $keys = [
        'HTTP_CF_IPCOUNTRY',
        'HTTP_GEOIP_COUNTRY_CODE',
        'GEOIP_COUNTRY_CODE',
        'HTTP_MM_COUNTRY_CODE',
        'MM_COUNTRY_CODE',
        'GEOIP2_COUNTRY_CODE',
        'HTTP_GEOIP2_COUNTRY_CODE',
    ];
    foreach ($keys as $key) {
        $raw = strtoupper(trim((string) ($server[$key] ?? '')));
        // Cloudflare: XX = unknown, T1 = Tor. Ignore placeholders.
        if ($raw === '' || $raw === 'XX' || $raw === 'T1' || $raw === 'A1' || $raw === 'A2') {
            continue;
        }
        if (preg_match('/^[A-Z]{2}$/', $raw)) {
            return $raw;
        }
    }
    return '';
}

/**
 * Country from Accept-Language: a region subtag (nl-NL, en-US) first, then a
 * language code that is also a country in the plate list (de → DE).
 */
function bumperchat_country_from_accept_language(?string $header): string
{
    if ($header === null || $header === '') {
        return '';
    }
    $ranked = [];
    foreach (explode(',', $header) as $part) {
        $bits = explode(';', trim($part));
        $tag = strtolower(trim((string) ($bits[0] ?? '')));
        if ($tag === '' || $tag === '*') {
            continue;
        }
        $q = 1.0;
        foreach (array_slice($bits, 1) as $param) {
            $param = trim((string) $param);
            if (stripos($param, 'q=') === 0) {
                $q = (float) substr($param, 2);
            }
        }
        $sub = preg_split('/[-_]/', $tag);
        $lang = strtoupper((string) ($sub[0] ?? ''));
        $region = '';
        foreach (array_slice($sub, 1) as $piece) {
            if (preg_match('/^[a-z]{2}$/', $piece)) {
                $region = strtoupper($piece);
            }
        }
        $ranked[] = ['region' => $region, 'lang' => $lang, 'q' => $q];
    }
    usort($ranked, function ($a, $b) { return $b['q'] <=> $a['q']; });
    foreach ($ranked as $row) {
        if ($row['region'] !== '' && bumperchat_country($row['region'])) {
            return $row['region'];
        }
    }
    foreach ($ranked as $row) {
        if ($row['lang'] !== '' && bumperchat_country($row['lang'])) {
            return $row['lang'];
        }
    }
    return '';
}

/**
 * Local IP-to-country lookup only: configured .mmdb (GEOIP_COUNTRY_DB) or the
 * legacy PHP geoip extension. The IP is not sent anywhere and is not logged.
 */
function bumperchat_country_from_ip_lookup(): string
{
    $ip = function_exists('geoip_client_ip')
        ? geoip_client_ip()
        : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return '';
    }
    if (function_exists('geoip_country')) {
        $code = geoip_country($ip);
        if (is_string($code) && $code !== '') {
            return $code;
        }
    }
    if (function_exists('geoip_country_code_by_name')) {
        $code = @geoip_country_code_by_name($ip);
        if (is_string($code) && preg_match('/^[A-Za-z]{2}$/', $code)) {
            return strtoupper($code);
        }
    }
    return '';
}

/**
 * Default country for the Bumperchat converter and claim form.
 * Privacy-first, server-side only: no browser geo API, no third-party call,
 * nothing stored or logged. Order:
 *   1. CF-IPCountry / GEOIP_COUNTRY_CODE / MM_COUNTRY_CODE (and aliases)
 *   2. Local MaxMind/DB-IP .mmdb or PHP geoip extension
 *   3. Accept-Language region (or language that matches a country)
 *   4. NL
 * The code is used only when it exists in plate_formats.json.
 *
 * $server / $accept_language / $lookup_ip are injectable for tests.
 */
function bumperchat_default_country(?array $server = null, $accept_language = false, bool $lookup_ip = true): string
{
    $server = $server ?? $_SERVER;
    $code = bumperchat_country_from_geo_headers($server);
    if ($code !== '' && bumperchat_country($code)) {
        return $code;
    }
    if ($lookup_ip) {
        $code = bumperchat_country_from_ip_lookup();
        if ($code !== '' && bumperchat_country($code)) {
            return $code;
        }
    }
    if ($accept_language === false) {
        $accept_language = (string) ($server['HTTP_ACCEPT_LANGUAGE'] ?? '');
    }
    $code = bumperchat_country_from_accept_language(is_string($accept_language) ? $accept_language : '');
    if ($code !== '' && bumperchat_country($code)) {
        return $code;
    }
    return bumperchat_country('NL') ? 'NL' : '';
}

/**
 * Small original SVG of 12 gold stars (not a copyrighted EU-flag image),
 * used in the blue band of the licence-plate input.
 */
function bumperchat_eu_stars_svg(): string
{
    $pts = '';
    for ($i = 0; $i < 12; $i++) {
        $a = deg2rad(-90 + $i * 30);
        $x = 10 + 6.2 * cos($a);
        $y = 9 + 6.2 * sin($a);
        $pts .= '<circle cx="' . round($x, 2) . '" cy="' . round($y, 2) . '" r="1.05" fill="#FFCC00"/>';
    }
    return '<svg class="bc-plate-stars" width="22" height="22" viewBox="0 0 20 20" aria-hidden="true" focusable="false">' . $pts . '</svg>';
}

/**
 * Licence-plate face: EU blue band + input (or a read-only value).
 * $opts: value, region, id, name, placeholder, readonly, example.
 */
function bumperchat_plate_face_html(array $country, array $opts = []): string
{
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $code = (string) ($country['code'] ?? '');
    $style = bumperchat_plate_style($code);
    $strip = (string) ($country['strip'] ?? $code);
    $region = (string) ($opts['region'] ?? '');
    $value = (string) ($opts['value'] ?? '');
    if ($value !== '') {
        $value = bumperchat_format_plate($country, $value, $region);
    }
    $prefix = bumperchat_plate_prefix($country, $value, $region);
    $label = bumperchat_plate_prefix_label($country, $value, $region);
    $id = (string) ($opts['id'] ?? 'bcPlate');
    $name = (string) ($opts['name'] ?? 'plate');
    $ph = (string) ($opts['placeholder'] ?? bumperchat_plate_example($country));
    $readonly = !empty($opts['readonly']);
    $cls = 'bc-plate-shell is-' . $style;
    if ($readonly) {
        $cls .= ' is-readonly';
    }
    if ($label !== '') {
        $cls .= ' is-prefixed';
    }
    $html = '<div class="' . $cls . '" id="bcPlateShell" data-style="' . $e($style) . '" data-code="' . $e($code) . '">';
    $html .= '<span class="bc-plate-band" id="bcPlateBand" aria-hidden="true">'
        . bumperchat_eu_stars_svg()
        . '<span class="bc-plate-cc" id="bcPlateCc">' . $e($strip) . '</span></span>';
    $html .= '<span class="bc-plate-legend" id="bcPlateLegend">' . $e($region) . '</span>';
    $html .= '<span class="bc-plate-type">';
    $html .= '<span class="bc-plate-prefix" id="bcPlatePrefix" aria-hidden="true"'
        . ($label === '' ? ' hidden' : '') . '>' . $e($label) . '</span>';
    $hint = $prefix !== '' ? t('bc.plate_prefix_hint', ['prefix' => $prefix]) : '';
    $html .= '<span class="bc-sr-only" id="bcPlatePrefixHint">' . $hint . '</span>';
    $described = $prefix !== '' ? ' aria-describedby="bcPlatePrefixHint"' : '';
    if ($readonly) {
        $html .= '<span class="bc-plate-value" id="' . $e($id) . '">' . $e($value) . '</span>';
    } else {
        $html .= '<input id="' . $e($id) . '" name="' . $e($name) . '" class="bc-plate-field" type="text" maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text" aria-label="' . $e(t('bc.plate')) . '"' . $described . ' placeholder="' . $e($ph) . '" value="' . $e($value) . '">';
    }
    $html .= '</span></div>';
    return $html;
}

// ---------------------------------------------------------------------------
// Visitor plate chat (bumperchat/plate_chat.php): type a plate on the start page, land in
// the chat for that plate, type a message, send. A visitor who is not logged in chooses on
// send: send anonymously, or register for a reply (short registration, password + email).
// ---------------------------------------------------------------------------

/**
 * What was typed in the start-page search box -> the plate's three words, country and a
 * display plate. Three words as typed stay as they are; "V-74-DSX" / "v74dsx" are read as a
 * plate with the existing formatter. ['ok' => false] when it is neither.
 *
 * @return array{ok:bool,words:string,country:string,region:string,plate:string,display:string}
 */
function bumperchat_chat_target(string $input, string $country = ''): array
{
    $out = ['ok' => false, 'words' => '', 'country' => '', 'region' => '', 'plate' => '', 'display' => ''];
    $input = trim(preg_replace('/\s+/u', ' ', $input) ?? '');
    if ($input === '' || strlen($input) > 80) {
        return $out;
    }
    $words = bumperchat_plate_input_to_words($input, $country);
    if ($words === '') {
        return $out;
    }
    $pre = bumperchat_prefill_from_words($words);
    $code = strtoupper((string) ($pre['country'] ?? ''));
    $region = strtoupper((string) ($pre['region'] ?? ''));
    $plate = (string) ($pre['plate'] ?? '');
    if ($code === '') {
        $code = bumperchat_pick_country_for_plate($plate !== '' ? $plate : $input, $region, strtoupper($country));
        $c = $code !== '' ? bumperchat_country($code) : null;
        if ($c && !empty($c['regions'])) {
            $code = '';
        }
    }
    $entry = $code !== '' ? bumperchat_country($code) : null;
    if ($entry && $plate !== '') {
        $plate = bumperchat_format_plate($entry, $plate, $region);
    }
    $display = $plate !== '' ? strtoupper($plate) : strtoupper($words);
    return [
        'ok' => true,
        'words' => $words,
        'country' => $entry ? $code : '',
        'region' => $region,
        'plate' => $plate,
        'display' => $display,
    ];
}

/**
 * Display only: a plate shown as three groups with spaces ("AB 123 CD") gets the dashes of the
 * plate's country when that country writes its plate with dashes (NL, FR, BE, PT, ...), also
 * when the country is not known for sure: then the visitor's country (IP / remembered) decides.
 * Countries that write spaces (IT, DE, ES, ...), British-style plates (AB12 CDE), plates whose
 * own country is known, plates with a country prefix and letter-only 3WordIDs ("red green blue")
 * keep their current display.
 * The three-part key ($target['words']) is never changed.
 */
function bumperchat_plate_display_dashes(array $target): string
{
    $display = (string) ($target['display'] ?? '');
    if ($display === '' || (string) ($target['country'] ?? '') !== '' || strpos($display, '-') !== false) {
        return $display;
    }
    $groups = bumperchat_plate_groups($display);
    if (count($groups) !== 3 || !preg_match('/[0-9]/', $display)
        || strtolower(implode(' ', $groups)) !== (string) ($target['words'] ?? '')) {
        return $display; // a country / region prefix is part of the words: leave as it is
    }
    if (preg_match('/^[A-Z]{2}$/', $groups[0]) && preg_match('/^[0-9]{2}$/', $groups[1]) && preg_match('/^[A-Z]{3}$/', $groups[2])) {
        return $display; // British-style plate (AB12 CDE): written with a space
    }
    $home = bumperchat_country(bumperchat_remembered_country());
    if (!$home || !empty($home['regions']) || bumperchat_plate_separator($home) !== '-') {
        return $display;
    }
    return implode('-', $groups);
}

/** Display label of a stored plate / 3WordID ("vlj 86 p" -> "VLJ-86-P"); unchanged when it is not a plate. */
function bumperchat_plate_label(string $words): string
{
    $t = bumperchat_chat_target($words);
    if (empty($t['ok']) || (string) $t['display'] === '' || !preg_match('/[0-9]/', $words)) {
        return $words; // not a plate (e.g. a letter-only 3WordID of someone who wrote to you)
    }
    return bumperchat_plate_display_dashes($t);
}

/** Link to the visitor plate chat for these words. */
function bumperchat_plate_chat_url(string $words): string
{
    return 'plate_chat.php?words=' . rawurlencode($words);
}

/** The sender's own 3WordID to send from (first one), or 0 when the account has none. */
function bumperchat_sender_wid($user): array
{
    if (!is_array($user) || (int) ($user['id'] ?? 0) < 1 || !function_exists('db_3wid_get_3wids')) {
        return ['id' => 0, 'words' => ''];
    }
    $rows = db_3wid_get_3wids((int) $user['id']);
    if (!is_array($rows)) {
        return ['id' => 0, 'words' => ''];
    }
    foreach ($rows as $r) {
        if ((int) ($r['id'] ?? 0) > 0) {
            return ['id' => (int) $r['id'], 'words' => (string) ($r['threeword'] ?? '')];
        }
    }
    return ['id' => 0, 'words' => ''];
}

/**
 * Store one message to a plate from the visitor plate chat.
 *   - sender logged in with a 3WordID: sent as that 3WordID (replyable)
 *   - otherwise: anonymous, stored as the visitor placeholder (CHAT_VISITOR_*), no reply possible
 *   - plate registered: normal chat message (3wordid_messages)
 *   - plate not registered: pending_messages, delivered when the plate is claimed (120 days)
 * Rate limits: existing member / visitor checks; the visitor check counts in the session here
 * (no IP or hashed IP is stored). Anonymous senders share the visitor placeholder, so the
 * per-sender "3 waiting messages" cap of pending_messages is not applied to them; the
 * per-plate daily cap is.
 *
 * @return array{ok:bool,error:string,pending:bool}
 */
function bumperchat_plate_chat_send(array $target, string $message, $user): array
{
    require_once __DIR__ . '/chat.php';
    $message = trim($message);
    if ($message === '') {
        return ['ok' => false, 'error' => 'chat.err_empty', 'pending' => false];
    }
    if (function_exists('mb_strlen') ? mb_strlen($message) > 5000 : strlen($message) > 5000) {
        $message = function_exists('mb_substr') ? mb_substr($message, 0, 5000) : substr($message, 0, 5000);
    }
    $words = (string) ($target['words'] ?? '');
    if ($words === '') {
        return ['ok' => false, 'error' => 'bc.plate_invalid', 'pending' => false];
    }
    $sender = bumperchat_sender_wid($user);
    $anon = $sender['id'] < 1;
    $from_user = $anon ? (defined('CHAT_VISITOR_USER_ID') ? CHAT_VISITOR_USER_ID : 25) : (int) $user['id'];
    $from_wid = $anon ? (defined('CHAT_VISITOR_WID') ? CHAT_VISITOR_WID : 178) : $sender['id'];

    $claimed = db_3wordid_get_threeword($words);
    if (is_array($claimed) && !empty($claimed['id'])) {
        if ((int) ($claimed['enabled'] ?? 1) !== 1) {
            return ['ok' => false, 'error' => 'chat.err_inactive', 'pending' => false];
        }
        if (function_exists('chat_is_closed') && chat_is_closed($claimed) && ($anon || (int) ($claimed['user_id'] ?? 0) !== (int) ($user['id'] ?? 0))) {
            return ['ok' => false, 'error' => 'chat.err_closed_in', 'pending' => false];
        }
        if ($anon) {
            $err = bumperchat_visitor_session_rate_error();
        } else {
            $err = db_3wordid_message_rate_error((int) $claimed['id'], $from_wid);
        }
        if ($err !== '') {
            return ['ok' => false, 'error' => $err, 'pending' => false];
        }
        if (function_exists('pending_deliver_for_words')) {
            pending_deliver_for_words($words, (int) $claimed['id'], (int) $claimed['user_id']);
        }
        $title = function_exists('chat_title_from_message') ? chat_title_from_message($message) : substr($message, 0, 40);
        $ok = db_3wordid_messageform_insert($from_user, (int) $claimed['id'], $from_wid, (int) $claimed['user_id'], $title, $message, 1, '');
        if ($ok && $anon) {
            bumperchat_visitor_session_rate_note();
        }
        return ['ok' => (bool) $ok, 'error' => $ok ? '' : 'pending.err_schema', 'pending' => false];
    }

    // Not registered yet: keep it in pending_messages until the plate is claimed.
    if (!function_exists('pending_insert')) {
        return ['ok' => false, 'error' => 'pending.err_schema', 'pending' => true];
    }
    if ($anon) {
        $err = bumperchat_visitor_session_rate_error();
        if ($err !== '') {
            return ['ok' => false, 'error' => $err, 'pending' => true];
        }
    }
    $res = pending_insert([
        'sender_user_id' => $from_user,
        'from_wid_id' => $from_wid,
        'threeword' => $words,
        'country' => (string) ($target['country'] ?? ''),
        'region' => (string) ($target['region'] ?? ''),
        'plate' => (string) ($target['plate'] ?? ''),
        'message' => $message,
        'skip_sender_limit' => $anon,
    ]);
    if (!empty($res['ok']) && $anon) {
        bumperchat_visitor_session_rate_note();
    }
    return ['ok' => !empty($res['ok']), 'error' => !empty($res['ok']) ? '' : (string) ($res['error'] ?? 'pending.err_schema'), 'pending' => true];
}

/** Anonymous visitor limit, counted in the session only (MSG_LIMIT_VISITOR_PER_HOUR, default 10). */
function bumperchat_visitor_session_rate_error(): string
{
    $max = function_exists('msg_limit') ? msg_limit('MSG_LIMIT_VISITOR_PER_HOUR', 10) : 10;
    if ($max < 1) {
        return '';
    }
    $recent = array_filter((array) ($_SESSION['bc_visitor_times'] ?? []), function ($ts) {
        return (int) $ts > time() - 3600;
    });
    $_SESSION['bc_visitor_times'] = array_values($recent);
    return count($recent) >= $max ? 'chat.err_rate_visitor' : '';
}

function bumperchat_visitor_session_rate_note(): void
{
    $_SESSION['bc_visitor_times'][] = time();
}

/** Messages this browser sent from the visitor plate chat, per plate (shown as bubbles). */
function bumperchat_plate_chat_log(string $words, ?array $add = null): array
{
    $words = strtolower(trim($words));
    $all = is_array($_SESSION['bc_plate_chat'] ?? null) ? $_SESSION['bc_plate_chat'] : [];
    if ($add !== null) {
        $all[$words][] = $add;
        if (count($all[$words]) > 50) {
            $all[$words] = array_slice($all[$words], -50);
        }
        // Keep at most 20 plates in the session
        if (count($all) > 20) {
            $all = array_slice($all, -20, null, true);
        }
        $_SESSION['bc_plate_chat'] = $all;
    }
    return is_array($all[$words] ?? null) ? $all[$words] : [];
}

/**
 * The message a visitor typed before choosing "Register for a reply". Kept in the session
 * until it is delivered after registration / login (or sent anonymously instead).
 */
function bumperchat_outbox_set(array $target, string $message, bool $create = false): void
{
    $_SESSION['bc_outbox'] = [
        'create' => $create,
        'words' => (string) ($target['words'] ?? ''),
        'country' => (string) ($target['country'] ?? ''),
        'region' => (string) ($target['region'] ?? ''),
        'plate' => (string) ($target['plate'] ?? ''),
        'display' => (string) ($target['display'] ?? ''),
        'message' => trim($message),
        'at' => time(),
    ];
}

function bumperchat_outbox_get(): ?array
{
    $o = $_SESSION['bc_outbox'] ?? null;
    if (!is_array($o) || (string) ($o['words'] ?? '') === '' || (string) ($o['message'] ?? '') === '') {
        return null;
    }
    if (time() - (int) ($o['at'] ?? 0) > 7200) {
        unset($_SESSION['bc_outbox']);
        return null;
    }
    return $o;
}

function bumperchat_outbox_clear(): void
{
    unset($_SESSION['bc_outbox']);
}

/**
 * "Create account" in the visitor plate chat: the draft waits in the outbox (create = true)
 * while the visitor goes through the claim flow with their OWN plate (claim.php ->
 * claim_register.php, also across Google). The claim flow starts empty: a plate from an earlier
 * visit is not prefilled, and the plate being messaged is the recipient, never the own plate.
 */
function bumperchat_outbox_create_pending(): bool
{
    $o = bumperchat_outbox_get();
    return $o !== null && !empty($o['create']);
}

/** Start the create-account flow for the waiting draft: empty claim state, then claim.php. */
function bumperchat_outbox_start_create(): void
{
    if (isset($_SESSION['bc_outbox']) && is_array($_SESSION['bc_outbox'])) {
        $_SESSION['bc_outbox']['create'] = true;
    }
    bumperchat_claim_state_clear();
}

/**
 * The account has just been created (or has just claimed its own plate) in the create-account
 * flow: send the waiting draft from it, exactly once (the outbox is emptied before sending).
 * Returns '' to land on My chats, or the plate chat URL when the send failed (the draft and the
 * error are put back there). A draft addressed to the account's own plate is dropped.
 */
function bumperchat_outbox_deliver_after_create($user, string $own_words = ''): string
{
    if (!bumperchat_outbox_create_pending()) {
        return '';
    }
    $o = bumperchat_outbox_get();
    bumperchat_outbox_clear();
    if ($own_words !== '' && $own_words === (string) $o['words']) {
        return '';
    }
    $res = bumperchat_plate_chat_send($o, (string) $o['message'], $user);
    if (!empty($res['ok'])) {
        bumperchat_plate_chat_log((string) $o['words'], [
            'message' => (string) $o['message'],
            'time' => time(),
            'pending' => !empty($res['pending']),
            'anon' => false,
        ]);
        return '';
    }
    $_SESSION['bc_plate_chat_error'] = (string) $res['error'];
    $_SESSION['chat_draft'] = (string) $o['message'];
    return bumperchat_plate_chat_url((string) $o['words']);
}

/**
 * After a registration or login: deliver the waiting outbox message as this user (from the
 * user's own 3WordID when they have one) and return the plate chat URL to land on, or ''.
 */
function bumperchat_outbox_deliver_after_login($user): string
{
    $o = bumperchat_outbox_get();
    if ($o === null) {
        return '';
    }
    bumperchat_outbox_clear();
    $res = bumperchat_plate_chat_send($o, (string) $o['message'], $user);
    if (!empty($res['ok'])) {
        bumperchat_plate_chat_log((string) $o['words'], [
            'message' => (string) $o['message'],
            'time' => time(),
            'pending' => !empty($res['pending']),
            'anon' => bumperchat_sender_wid($user)['id'] < 1,
        ]);
    } else {
        $_SESSION['bc_plate_chat_error'] = (string) $res['error'];
        $_SESSION['chat_draft'] = (string) $o['message'];
    }
    return bumperchat_plate_chat_url((string) $o['words']);
}

// Every script inside /bumperchat/ is Bumperchat context. Done here (while headers can still be
// sent) rather than in bumperchat_header(), which runs inside the HTML.
if (PHP_SAPI !== 'cli' && strpos((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/bumperchat/') !== false) {
    bumperchat_ctx_remember();
}
