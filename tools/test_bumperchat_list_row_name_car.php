<?php
/**
 * Bumperchat "My chats": each conversation row shows the other plate owner's first name
 * (when they gave one) next to the plate; the car make/colour badge stays as it was.
 * No database: source wiring + rendering of bc_conversation_row() with stubbed lookups.
 * Run from the repo root:  php tools/test_bumperchat_list_row_name_car.php
 */
$fail = 0;
function expect($label, $got, $want) {
    global $fail;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    } else {
        echo "ok   $label\n";
    }
}
$root = dirname(__DIR__);
$src = (string) file_get_contents($root . '/bumperchat/list_messages.php');

// --- stubs for everything the row function calls ---
$GLOBALS['plates'] = [];   // wid => 3wordid row
$GLOBALS['names'] = [];    // user id => first_name
function t($k, $p = []) { return $k; }
function t_plain($k, $p = []) { return $k; }
function t_n($k, $n, $p = []) { return $k; }
function chat_e($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function chat_preview($s, $n = 80) { return (string) $s; }
function chat_title_redundant($a, $b) { return true; }
function chat_time_label($s) { return '12:00'; }
function chat_visitor_avatar() { return '<span class="avatar"></span>'; }
function chat_avatar_for($n, $w, $p) { return '<span class="avatar"></span>'; }
function db_3wordid_get($id) { return $GLOBALS['plates'][(int) $id] ?? false; }
function sender_list_badges($row, $not_for = []) {
    $make = trim((string) ($row['car_make'] ?? ''));
    return $make === '' ? '' : '<span class="cr-car"><span class="tb-car-text">' . chat_e($make) . '</span></span>';
}
function get_db_conn() { return new FakeConn(); }
class FakeResult { public $row; function __construct($r) { $this->row = $r; } function fetch_assoc() { return $this->row; } }
class FakeStmt {
    public $id = 0;
    function bind_param($t, &$v) { $this->id = (int) $v; return true; }
    function execute() { return true; }
    function get_result() { $n = $GLOBALS['names'][$this->id] ?? null; return new FakeResult($n === null ? null : ['first_name' => $n]); }
    function close() {}
}
class FakeConn { public $connect_error = null; function prepare($q) { return new FakeStmt(); } function close() {} }

// pull in only the functions of list_messages.php (the page itself needs a session + database)
preg_match_all('/^(function bc_\w+\(.*?^}\n)/ms', $src, $m);
eval(implode("\n", $m[1]));
expect('row + name helpers found', function_exists('bc_conversation_row') && function_exists('bc_partner_first_name'), true);

$GLOBALS['plates'] = [
    11 => ['id' => 11, 'user_id' => 2, 'car_make' => 'KIA PICANTO'],
    12 => ['id' => 12, 'user_id' => 3, 'car_make' => ''],
    13 => ['id' => 13, 'user_id' => 4, 'car_make' => ''],
    14 => ['id' => 14, 'user_id' => 5, 'car_make' => 'VOLVO'],
    15 => ['id' => 15, 'user_id' => null, 'car_make' => ''],
    16 => ['id' => 16, 'user_id' => 1, 'car_make' => ''],
];
$GLOBALS['names'] = [2 => 'Jan', 3 => 'Piet', 4 => '', 5 => '  ', 1 => 'Ik'];
function conv($wid, $name, $extra = []) {
    return array_merge(['key' => 'w' . $wid, 'name' => $name, 'visitor' => false, 'deleted' => false, 'wid' => $wid, 'unread' => 0,
        'items' => [['message' => 'Hoi', 'mine' => true, 'sent_at' => '2026-12-11 10:00:00']]], $extra);
}
function who($html) { preg_match('/<span class="cr-who">(.*?)<\/span><span class="cr-time/s', $html, $m); return preg_replace('/\s+/', ' ', $m[1] ?? ''); }
function person($html) { return preg_match('/<span class="cr-person"[^>]*>(.*?)<\/span>/s', $html, $m) ? $m[1] : null; }

$own = [1];
$r = bc_conversation_row(conv(11, '1 kbb 00'), 'x', [], $own);
expect('name + car type: name shown', person($r), 'Jan');
expect('name + car type: car badge kept', strpos($r, 'KIA PICANTO') !== false, true);
expect('name + car type: name between plate and car badge', (bool) preg_match('/cr-name"[^>]*>1 kbb 00<\/span><span class="cr-person".*<\/span><span class="cr-car"/', who($r)), true);

$r = bc_conversation_row(conv(12, 'gh 456 j'), 'x', [], $own);
expect('name only: name shown', person($r), 'Piet');
expect('name only: no car badge', strpos($r, 'cr-car') !== false, false);

$r = bc_conversation_row(conv(14, 'xy 987 z'), 'x', [], $own);
expect('car type only (blank name): no name span', person($r), null);
expect('car type only: car badge shown', strpos($r, 'VOLVO') !== false, true);

$r = bc_conversation_row(conv(13, 'ab 123 c'), 'x', [], $own);
expect('neither: no name span', person($r), null);
expect('neither: row is just the plate', who($r), '<span class="cr-name">ab 123 c</span>');

$r = bc_conversation_row(conv(15, 'no 0 wn'), 'x', [], $own);
expect('plate without owner (user_id null): no name, no error', person($r), null);

$r = bc_conversation_row(conv(16, 'vlj 86 p'), 'x', [], $own);
expect('own account as partner: own name not shown', person($r), null);

$r = bc_conversation_row(conv(0, 'NL · ZZ-999-Z', ['pending' => true, 'pending_status' => 'waiting', 'words' => 'zz 999 z']), 'x', [], $own);
expect('pending (unregistered) plate: no name, no error', person($r), null);

$r = bc_conversation_row(conv(0, '', ['visitor' => true]), 'x', [], $own);
expect('visitors row: no name, no error', person($r), null);

$GLOBALS['plates'][17] = ['id' => 17, 'user_id' => 7, 'car_make' => ''];
$GLOBALS['names'][7] = '<b>Piet</b> & co';
$r = bc_conversation_row(conv(17, 'gh 456 j'), 'x', [], $own);
expect('name is HTML-escaped', person($r), '&lt;b&gt;Piet&lt;/b&gt; &amp; co');

expect('name lookup reads google_users.first_name', strpos($src, 'SELECT first_name FROM google_users WHERE id = ?') !== false, true);
expect('no separator characters added around the name', (bool) preg_match('/cr-person[^;]*(·|&middot;|\|)/', $src), false);

echo $fail ? "FAILURES: $fail\n" : "ALL OK\n";
exit($fail ? 1 : 0);
