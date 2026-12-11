<?php
/**
 * Car chat and open / closed chats.
 *
 * Car chat: a "Link to chat" 3WordID whose three words are a Dutch licence plate
 * ("1 kbb 00" -> 1KBB00). It can only be turned on when the plate is in the RDW open data
 * register of Dutch vehicles AND the person turning it on is on a Dutch IP address
 * (php/geoip.php). The make and colour from RDW are stored at that moment and shown on the
 * 3WordID's chat page, so people can check they are writing to the right car. RDW is not
 * asked again on every view.
 *
 * Open / closed (column chat_open, for "Link to chat" and "Car chat"):
 *   open   (1)  any 3WordID (and any visitor) can message it, and it can message any 3WordID
 *   closed (0)  both ways only 3WordIDs of the same account: outsiders and visitors can't
 *               message in, and it can't message out to other accounts
 * Defaults: Car chat open, Link to chat closed (column default 0).
 *
 * Settings in login/config.php (all optional, see docs/CAR_CHAT.md):
 *   GEOIP_COUNTRY_DB         path of the country .mmdb file (required for car chat)
 *   GEOIP_TRUSTED_PROXIES    / GEOIP_CLIENT_IP_HEADER  only behind a proxy or Cloudflare
 *   RDW_APP_TOKEN            free RDW (Socrata) app token for higher request limits
 *   RDW_API_URL              default https://opendata.rdw.nl/resource/m9d7-ebf2.json
 *   RDW_TIMEOUT              seconds, default 6
 *
 * Until the SQL (sql/2026-10-30_car_chat.sql) has run, nothing changes: no car chat option,
 * and every chat stays open as before.
 */

require_once __DIR__ . '/geoip.php';

if (!defined('CAR_CACHE_FOUND_TTL')) { define('CAR_CACHE_FOUND_TTL', 900); }      // 15 minutes
if (!defined('CAR_CACHE_NOT_FOUND_TTL')) { define('CAR_CACHE_NOT_FOUND_TTL', 600); } // 10 minutes
// Homepage search plate check (car_plate_known): short RDW timeout so typing is not slowed,
// and after an RDW error no new RDW calls from that check for a minute
if (!defined('CAR_PLATE_CHECK_TIMEOUT')) { define('CAR_PLATE_CHECK_TIMEOUT', 2); }   // seconds
if (!defined('CAR_PLATE_DOWN_TTL')) { define('CAR_PLATE_DOWN_TTL', 60); }            // seconds

/** True when the car chat columns exist on 3wordid. Cached. */
function car_chat_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    $conn = get_db_conn();
    if (!$conn || $conn->connect_error) {
        return $ready;
    }
    try {
        $r = $conn->query('SELECT car_chat, car_plate, car_make, car_colour, car_checked_at, chat_open FROM 3wordid LIMIT 1');
        $ready = ($r !== false);
    } catch (Throwable $e) {
        $ready = false;
    }
    $conn->close();
    return $ready;
}

/** "1 kbb 00" / "AB-123-C" -> "1KBB00" / "AB123C"; '' when it can't be a Dutch plate. */
function car_plate_from_words(string $words): string
{
    $plate = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $words));
    // Dutch plates have 6 characters, always letters and digits mixed
    if (!preg_match('/^[A-Z0-9]{6}$/', $plate) || !preg_match('/[A-Z]/', $plate) || !preg_match('/[0-9]/', $plate)) {
        return '';
    }
    return $plate;
}

/** Make text from an RDW row: "KIA PICANTO" (brand not repeated when the model name has it). */
function car_make_from_rdw(array $r): string
{
    $merk = trim((string) ($r['merk'] ?? ''));
    $model = trim((string) ($r['handelsbenaming'] ?? ''));
    if ($model !== '' && $merk !== '' && stripos($model, $merk) === 0) {
        return $model;
    }
    return trim($merk . ' ' . $model);
}

function car_cache_file(string $plate): string
{
    $dir = rtrim(sys_get_temp_dir(), '/') . '/3wordid_rdw_cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir . '/' . hash('sha256', 'rdw:' . $plate) . '.json';
}

/**
 * Look a plate up in RDW open data (dataset m9d7-ebf2, "Gekentekende voertuigen").
 * Returns ['status' => 'found'|'not_found'|'error', 'make' => '', 'colour' => ''].
 * Found / not found are cached for a short while; errors (RDW down, timeout) are not.
 */
function car_rdw_lookup(string $plate, ?int $timeout = null): array
{
    $none = ['status' => 'error', 'make' => '', 'colour' => ''];
    if ($plate === '') {
        return ['status' => 'not_found', 'make' => '', 'colour' => ''];
    }
    $cache = car_cache_file($plate);
    if (is_file($cache)) {
        $c = json_decode((string) @file_get_contents($cache), true);
        $ttl = (($c['status'] ?? '') === 'found') ? CAR_CACHE_FOUND_TTL : CAR_CACHE_NOT_FOUND_TTL;
        if (is_array($c) && isset($c['status'], $c['t']) && (time() - (int) $c['t']) < $ttl) {
            return ['status' => (string) $c['status'], 'make' => (string) ($c['make'] ?? ''), 'colour' => (string) ($c['colour'] ?? '')];
        }
    }

    $base = defined('RDW_API_URL') ? (string) RDW_API_URL : 'https://opendata.rdw.nl/resource/m9d7-ebf2.json';
    $url = $base . (strpos($base, '?') === false ? '?' : '&') . http_build_query(['kenteken' => $plate]);
    if ($timeout === null) {
        $timeout = defined('RDW_TIMEOUT') ? max(1, (int) RDW_TIMEOUT) : 6;
    }
    $timeout = max(1, $timeout);
    $headers = ['Accept: application/json'];
    if (defined('RDW_APP_TOKEN') && (string) RDW_APP_TOKEN !== '') {
        $headers[] = 'X-App-Token: ' . RDW_APP_TOKEN;
    }

    $body = false;
    $code = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => '3WordID car chat',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'header' => implode("\r\n", $headers), 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
    }
    if ($body === false || $code !== 200) {
        error_log('car chat: RDW lookup failed (HTTP ' . $code . ')');
        return $none;
    }
    $rows = json_decode((string) $body, true);
    if (!is_array($rows)) {
        error_log('car chat: RDW answer is not JSON');
        return $none;
    }
    $result = ['status' => 'not_found', 'make' => '', 'colour' => ''];
    foreach ($rows as $r) {
        if (is_array($r) && strtoupper((string) ($r['kenteken'] ?? '')) === $plate) {
            $result = ['status' => 'found', 'make' => mb_substr(car_make_from_rdw($r), 0, 100), 'colour' => mb_substr(trim((string) ($r['eerste_kleur'] ?? '')), 0, 50)];
            break;
        }
    }
    @file_put_contents($cache, json_encode($result + ['t' => time()]), LOCK_EX);
    return $result;
}

/**
 * Homepage search: could these three words be a licence plate? Three words of 1 to 3 letters /
 * digits each, with at least one digit ("1 kbb 00", "gz 123 k"; not "3456 as x").
 * The same rule as in js/3wid_index_2.js.
 */
function car_plate_pattern(string $words): bool
{
    $parts = preg_split('/\s+/', trim($words));
    if (count($parts) !== 3 || !preg_match('/[0-9]/', $words)) {
        return false;
    }
    foreach ($parts as $p) {
        if (!preg_match('/^[A-Za-z0-9]{1,3}$/', $p)) {
            return false;
        }
    }
    return true;
}

/**
 * Homepage search (3wid_exists.php): are these words a Dutch licence plate in the RDW register?
 * Only yes / no leaves this function, never the make or colour. No Dutch IP needed (read-only).
 * true / false, or null when unknown (RDW down or too slow): then the search shows no car.
 * Found / not found come from the RDW cache of car_rdw_lookup(); after an RDW error this check
 * leaves RDW alone for CAR_PLATE_DOWN_TTL seconds (one marker file).
 */
function car_plate_known(string $words): ?bool
{
    if (!car_plate_pattern($words)) {
        return false;
    }
    $plate = car_plate_from_words($words);
    if ($plate === '') {
        return false; // not 6 characters of letters and digits: never a Dutch plate, no RDW call
    }
    $down = dirname(car_cache_file($plate)) . '/rdw_down';
    $cached = is_file(car_cache_file($plate));
    if (!$cached && is_file($down) && (time() - (int) @filemtime($down)) < CAR_PLATE_DOWN_TTL) {
        return null;
    }
    $rdw = car_rdw_lookup($plate, (int) CAR_PLATE_CHECK_TIMEOUT);
    if ($rdw['status'] === 'error') {
        @touch($down);
        return null;
    }
    return $rdw['status'] === 'found';
}

/**
 * Can car chat be turned on for these three words, from this request?
 * Returns ['error' => lang key] or ['error' => '', 'plate', 'make', 'colour'].
 * Fails closed: no country database configured = refused.
 */
function car_chat_enable_check(string $words): array
{
    $plate = car_plate_from_words($words);
    if ($plate === '') {
        return ['error' => 'car.err_plate'];
    }
    if (!geoip_ready()) {
        error_log('car chat: GEOIP_COUNTRY_DB is not set up, car chat refused');
        return ['error' => 'car.err_geo_setup'];
    }
    if (geoip_country(geoip_client_ip()) !== 'NL') {
        return ['error' => 'car.err_not_nl'];
    }
    $rdw = car_rdw_lookup($plate);
    if ($rdw['status'] === 'error') {
        return ['error' => 'car.err_rdw_down'];
    }
    if ($rdw['status'] !== 'found') {
        return ['error' => 'car.err_plate'];
    }
    return ['error' => '', 'plate' => $plate, 'make' => $rdw['make'], 'colour' => $rdw['colour']];
}

/** Save car chat on/off with the RDW details (cleared when off). Call only after the owner check. */
function db_car_chat_save(int $wid_id, bool $on, string $plate = '', string $make = '', string $colour = ''): bool
{
    if ($wid_id < 1 || !car_chat_ready()) {
        return false;
    }
    $conn = get_db_conn();
    if (!$conn || $conn->connect_error) {
        return false;
    }
    if ($on) {
        $stmt = $conn->prepare('UPDATE 3wordid SET car_chat = 1, car_plate = ?, car_make = ?, car_colour = ?, car_checked_at = NOW() WHERE id = ?');
        $stmt->bind_param('sssi', $plate, $make, $colour, $wid_id);
    } else {
        $stmt = $conn->prepare('UPDATE 3wordid SET car_chat = 0, car_plate = NULL, car_make = NULL, car_colour = NULL, car_checked_at = NULL WHERE id = ?');
        $stmt->bind_param('i', $wid_id);
    }
    $ok = $stmt->execute();
    $stmt->close();
    $conn->close();
    return (bool) $ok;
}

/** Save open (true) or closed (false). Call only after the owner check. */
function db_chat_open_set(int $wid_id, bool $open): bool
{
    if ($wid_id < 1 || !car_chat_ready()) {
        return false;
    }
    $conn = get_db_conn();
    if (!$conn || $conn->connect_error) {
        return false;
    }
    $v = $open ? 1 : 0;
    $stmt = $conn->prepare('UPDATE 3wordid SET chat_open = ? WHERE id = ?');
    $stmt->bind_param('ii', $v, $wid_id);
    $ok = $stmt->execute();
    $stmt->close();
    $conn->close();
    return (bool) $ok;
}

/** True for a car chat 3WordID row (from db_3wordid_get / db_3wordid_get_threeword). */
function car_chat_on($row): bool
{
    return is_array($row) && car_chat_ready() && (int) ($row['car_chat'] ?? 0) === 1 && (int) ($row['emailform'] ?? 0) === 1;
}

/** True when this 3WordID is a chat ("Link to chat" or "Car chat") that is closed. */
function chat_is_closed($row): bool
{
    return is_array($row) && car_chat_ready() && chat_row_is_closed($row);
}

/**
 * The closed rule on a row alone (no database check, so it can be tested): a chat 3WordID
 * (emailform = 1) whose chat_open column is not 1. NOTE: the column defaults to 0 (closed),
 * so every code path that creates a chat 3WordID for use with other people must set it to 1
 * (bumperchat_claim_plate does; before this fix it did not, which blocked plate accounts).
 */
function chat_row_is_closed($row): bool
{
    return is_array($row) && (int) ($row['emailform'] ?? 0) === 1
        && array_key_exists('chat_open', $row) && (int) $row['chat_open'] !== 1;
}

/**
 * Open / closed rule for one message. $from = sender 3WordID row, or null for an anonymous
 * visitor; $to = recipient 3WordID row. '' = allowed, else the lang key why not.
 * Closed is closed both ways: only 3WordIDs of the same account.
 */
function chat_access_error($from, $to): string
{
    if (!is_array($to)) {
        return '';
    }
    $same = is_array($from) && (int) ($from['user_id'] ?? 0) > 0 && (int) $from['user_id'] === (int) ($to['user_id'] ?? -1);
    if (chat_is_closed($to) && !$same) {
        return 'chat.err_closed_in';
    }
    if (is_array($from) && chat_is_closed($from) && !$same) {
        return 'chat.err_closed_out';
    }
    return '';
}

/** RDW colour (Dutch, e.g. "WIT") in the current language; unknown values as RDW wrote them. */
function car_colour_label(string $colour): string
{
    $k = 'car.colour_' . strtolower((string) preg_replace('/[^A-Za-z]/', '', $colour));
    $txt = t_plain($k);
    return ($txt === $k || $txt === '') ? $colour : $txt;
}

/** "Kia Picanto, white" style line for the chat page (plain text). */
function car_summary($row): string
{
    $make = trim((string) ($row['car_make'] ?? ''));
    $colour = trim((string) ($row['car_colour'] ?? ''));
    $parts = [];
    if ($make !== '') { $parts[] = $make; }
    if ($colour !== '') { $parts[] = car_colour_label($colour); }
    return implode(' · ', $parts);
}

/** Small car icon (inline SVG). */
function car_icon(int $size = 18): string
{
    return '<svg class="car-ico" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . '<path d="M5 17H3v-5l2-5h14l2 5v5h-2"/><path d="M3 12h18"/><circle cx="7.5" cy="17" r="2"/><circle cx="16.5" cy="17" r="2"/><path d="M9.5 17h5"/></svg>';
}

/**
 * Make and colour of a car chat 3WordID for the chat top bar, next to its words, for the
 * people messaging the car. '' when $row is no car chat, or when it belongs to one of the
 * accounts in $not_for (the viewer, or the account they chat as): the owner knows their car.
 * The RDW source is in the tooltip. $for (the words) adds id="tbCar" so page JS can hide it
 * when the recipient field changes (3wid_messageform.php).
 */
/**
 * Conversations list: make + colour of the other party (sender) next to its plate, only when
 * that 3WordID is a car chat and is not one of the viewer's own (never your own car).
 */
function car_list_badge($row, array $not_for = array()): string
{
    $badge = car_topbar_badge($row, $not_for);
    return $badge === '' ? '' : str_replace('<span class="tb-car"', '<span class="cr-car"', $badge);
}

function car_topbar_badge($row, array $not_for = array(), string $for = ''): string
{
    if (!car_chat_on($row) || car_types_hidden_for_viewer()) {
        return '';
    }
    $summary = car_summary($row);
    if ($summary === '') {
        return '';
    }
    $owner = (int) ($row['user_id'] ?? 0);
    foreach ($not_for as $uid) {
        if ((int) $uid > 0 && (int) $uid === $owner) {
            return '';
        }
    }
    $label = t('car.label');
    $title = $label . ' ' . chat_e($summary) . ' (' . t('car.from_rdw') . ')';
    $id = $for !== '' ? ' id="tbCar" data-for="' . chat_e(strtolower((string) preg_replace('/\s+/', ' ', trim($for)))) . '"' : '';
    return '<span class="tb-car"' . $id . ' title="' . $title . '">' . car_icon(14)
        . '<span class="tb-sr">' . $label . ' </span><span class="tb-car-text">' . chat_e($summary) . '</span></span>';
}

/* ------------------------------------------------------------------------------------------
 * "Hide car types" (Bumperchat settings, bumperchat/account.php): the logged-in user does not
 * see the make + colour badges of other cars. Stored in google_users.hide_car_types
 * (sql/2026-12-11_bumperchat_hide_car_types.sql). Until that column exists the choice is kept
 * in the session, so nothing breaks before the SQL has run. Default: shown.
 * ---------------------------------------------------------------------------------------- */

/** Whether $user (a google_users row) hides car types: the column, else the session copy. */
function car_types_hidden($user): bool
{
    if (!is_array($user)) {
        return false;
    }
    if (array_key_exists('hide_car_types', $user)) {
        return (int) $user['hide_car_types'] === 1;
    }
    $uid = (int) ($user['id'] ?? 0);
    $memo = isset($_SESSION) && is_array($_SESSION) ? ($_SESSION['bc_hide_car_types'] ?? null) : null;
    return $uid > 0 && is_array($memo) && (int) ($memo['user_id'] ?? 0) === $uid && !empty($memo['on']);
}

/** Save the choice: always in the session, in google_users.hide_car_types when that column exists. */
function car_types_hidden_save($conn, int $user_id, bool $on): bool
{
    if ($user_id < 1) {
        return false;
    }
    if (isset($_SESSION) && is_array($_SESSION)) {
        $_SESSION['bc_hide_car_types'] = ['user_id' => $user_id, 'on' => $on];
    }
    car_types_hidden_for_viewer(true);
    if (!$conn) {
        return false;
    }
    try {
        $stmt = @$conn->prepare('UPDATE google_users SET hide_car_types = ? WHERE id = ?');
        if (!$stmt) {
            return false; // column not there yet: the session copy is used
        }
        $v = $on ? 1 : 0;
        $stmt->bind_param('ii', $v, $user_id);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool) $ok;
    } catch (Throwable $e) {
        return false;
    }
}

/** Whether the logged-in viewer of this page hides car types (looked up once per request). */
function car_types_hidden_for_viewer(bool $reset = false): bool
{
    static $cache = [];
    if ($reset) {
        $cache = [];
        return false;
    }
    if (!isset($_SESSION) || !is_array($_SESSION) || !empty($_SESSION['chat_member'])) {
        return false;
    }
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($uid < 1) {
        return false;
    }
    if (!array_key_exists($uid, $cache)) {
        $row = ['id' => $uid];
        if (function_exists('get_db_conn')) {
            try {
                $conn = get_db_conn();
                if ($conn && !$conn->connect_error) {
                    // SELECT *: works with and without the hide_car_types column
                    $stmt = $conn->prepare('SELECT * FROM google_users WHERE id = ? LIMIT 1');
                    if ($stmt) {
                        $stmt->bind_param('i', $uid);
                        $stmt->execute();
                        $found = $stmt->get_result()->fetch_assoc();
                        $stmt->close();
                        if (is_array($found)) {
                            $row = $found;
                        }
                    }
                    $conn->close();
                }
            } catch (Throwable $e) {
                // keep the default: car types shown
            }
        }
        $cache[$uid] = car_types_hidden($row);
    }
    return $cache[$uid];
}
