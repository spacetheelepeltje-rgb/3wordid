<?php
/**
 * Bumperchat settings (bumperchat/account.php, gear icon in My chats) and "Hide car types".
 * No database: the car-type functions of php/car_chat.php run against a fake connection,
 * with and without the google_users.hide_car_types column; the pages are checked on their wiring.
 * Run from the repo root:  php tools/test_bumperchat_settings.php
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
function has($hay, $needle) { return strpos($hay, $needle) !== false; }
$root = dirname(__DIR__);
function src($f) { global $root; return (string) file_get_contents($root . '/' . $f); }

// --- stubs ---
$_SESSION = [];
function t($k, $p = []) { return $k; }
function t_plain($k, $p = []) { return $k; }
function chat_e($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function car_chat_on($row) { return is_array($row) && (int) ($row['car_chat'] ?? 0) === 1; }
function car_colour_label($c) { return strtolower((string) $c); }
// fake google_users: $GLOBALS['db_row'] is what SELECT * returns; $GLOBALS['has_col'] says if the column exists
$GLOBALS['db_row'] = null;
$GLOBALS['has_col'] = false;
$GLOBALS['updates'] = [];
$GLOBALS['selects'] = 0;
class FakeResult { public $row; function __construct($r) { $this->row = $r; } function fetch_assoc() { return $this->row; } }
class FakeStmt {
    public $q; public $vals = [];
    function __construct($q) { $this->q = $q; }
    function bind_param($t, &...$v) { foreach ($v as $x) { $this->vals[] = $x; } return true; }
    function execute() {
        if (strpos($this->q, 'UPDATE') === 0) { $GLOBALS['updates'][] = $this->vals; }
        else { $GLOBALS['selects']++; }
        return true;
    }
    function get_result() { return new FakeResult($GLOBALS['db_row']); }
    function close() {}
}
class FakeConn {
    public $connect_error = null;
    function prepare($q) {
        if (has($q, 'hide_car_types') && !$GLOBALS['has_col']) { return false; } // column missing
        return new FakeStmt($q);
    }
    function close() {}
}
function get_db_conn() { return new FakeConn(); }

// only the functions needed from php/car_chat.php
$car = src('php/car_chat.php');
$want = ['car_summary', 'car_icon', 'car_list_badge', 'car_topbar_badge', 'car_types_hidden', 'car_types_hidden_save', 'car_types_hidden_for_viewer'];
foreach ($want as $fn) {
    if (!preg_match('/^function ' . $fn . '\(.*?^}\n/ms', $car, $m)) { echo "FAIL missing $fn\n"; $fail++; continue; }
    eval($m[0]);
}

$other = ['id' => 12, 'user_id' => 3, 'car_chat' => 1, 'car_make' => 'TOYOTA YARIS', 'car_colour' => 'GRIJS'];

// 1. stored choice on the user row
expect('column 1 hides', car_types_hidden(['id' => 1, 'hide_car_types' => 1]), true);
expect('column 0 shows', car_types_hidden(['id' => 1, 'hide_car_types' => 0]), false);
expect('no column, no session: shown (default)', car_types_hidden(['id' => 1]), false);
$_SESSION['bc_hide_car_types'] = ['user_id' => 1, 'on' => true];
expect('no column: session copy hides', car_types_hidden(['id' => 1]), true);
expect('session copy of another user is ignored', car_types_hidden(['id' => 2]), false);
expect('column wins over the session copy', car_types_hidden(['id' => 1, 'hide_car_types' => 0]), false);
$_SESSION = [];

// 2. viewer not logged in / disabled: badges unchanged
car_types_hidden_for_viewer(true);
expect('visitor sees the car badge', has(car_topbar_badge($other), 'TOYOTA YARIS'), true);
$_SESSION = ['user_id' => 1];
$GLOBALS['has_col'] = true;
$GLOBALS['db_row'] = ['id' => 1, 'hide_car_types' => 0];
car_types_hidden_for_viewer(true);
expect('setting off: chat top bar badge shown', has(car_topbar_badge($other), 'TOYOTA YARIS'), true);
expect('setting off: My chats row badge shown', has(car_list_badge($other), 'class="cr-car"'), true);

// 3. setting on (column): both badges gone; looked up once per request
$GLOBALS['db_row'] = ['id' => 1, 'hide_car_types' => 1];
car_types_hidden_for_viewer(true);
$GLOBALS['selects'] = 0;
expect('setting on: chat top bar badge hidden', car_topbar_badge($other), '');
expect('setting on: My chats row badge hidden', car_list_badge($other), '');
expect('one lookup per request', $GLOBALS['selects'], 1);
$_SESSION['chat_member'] = 5;
car_types_hidden_for_viewer(true);
expect('chat-login session (not an owner) sees badges', has(car_topbar_badge($other), 'TOYOTA YARIS'), true);
unset($_SESSION['chat_member']);

// 4. save with the column
$GLOBALS['updates'] = [];
expect('save on: written to google_users', car_types_hidden_save(new FakeConn(), 1, true), true);
expect('save on: values', $GLOBALS['updates'], [[1, 1]]);
car_types_hidden_save(new FakeConn(), 1, false);
expect('save off: values', $GLOBALS['updates'][1], [0, 1]);

// 5. before the SQL has run: no error, the session copy works
$GLOBALS['has_col'] = false;
$GLOBALS['db_row'] = ['id' => 1]; // SELECT * without the column
$GLOBALS['updates'] = [];
$_SESSION = ['user_id' => 1];
car_types_hidden_for_viewer(true);
expect('no column: default shown', has(car_list_badge($other), 'TOYOTA YARIS'), true);
expect('no column: save reports not stored, no error', car_types_hidden_save(new FakeConn(), 1, true), false);
expect('no column: nothing written', $GLOBALS['updates'], []);
expect('no column: session copy set', $_SESSION['bc_hide_car_types'], ['user_id' => 1, 'on' => true]);
expect('no column: badges hidden after save', car_list_badge($other), '');
car_types_hidden_save(new FakeConn(), 1, false);
expect('no column: shown again after switching off', has(car_list_badge($other), 'TOYOTA YARIS'), true);
expect('no database at all: default shown', car_types_hidden(null), false);

// 6. page wiring
$list = src('bumperchat/list_messages.php');
expect('My chats: gear icon in the top bar actions', has($list, "'actions' => bumperchat_settings_button() . chat_tb_button('compose.php'"), true);
expect('My chats: Log out on the left unchanged', has($list, "'back'    => array('logout.php', t_plain('bc.logout'), t_plain('bc.logout'))"), true);
$bc = src('php/bumperchat.php');
expect('gear links to account.php', (bool) preg_match('/function bumperchat_settings_button\(\).*?href="account\.php"/s', $bc), true);
$acct = src('bumperchat/account.php');
expect('settings: back to My chats', has($acct, "'back' => array('list_messages.php'"), true);
expect('settings: hide car types checkbox', has($acct, 'name="hide_car_types"'), true);
expect('settings: hide car types saved', has($acct, 'car_types_hidden_save($conn, $uid, $hide_new)'), true);
expect('settings: name field', has($acct, 'name="name"'), true);
expect('settings: email saved encrypted', has($acct, 'email_store_save($conn, $uid, $email_new)'), true);
expect('settings: phone saved encrypted with the claim-form rules', has($acct, 'notify_read_claim_post($_POST)') && has($acct, 'user_phone_store_save('), true);
expect('settings: CSRF check', has($acct, 'bumperchat_csrf_ok()'), true);
expect('settings: iDEAL pay link', has($acct, 'plate_pay_url($b[\'words\'])'), true);
expect('settings: own car hidden too when on', has($acct, '$car = (!$hide_cars'), true);
expect('plate chat keeps the car badge call', has(src('bumperchat/plate_chat.php'), 'car_topbar_badge($claimed'), true);
foreach (['nl', 'en', 'fr', 'es'] as $l) {
    $tr = include $root . '/lang/' . $l . '.php';
    expect("lang $l: settings keys", isset($tr['bc.settings'], $tr['bc.hide_car_types'], $tr['bc.my_details'], $tr['bc.set_expires'], $tr['bc.set_pay']), true);
    expect("lang $l: 12 months", count(explode(',', $tr['bc.set_months'])), 12);
}
$nl = include $root . '/lang/nl.php';
expect('nl: Autotypes verbergen', $nl['bc.hide_car_types'], 'Autotypes verbergen');
expect('nl: Instellingen', $nl['bc.settings'], 'Instellingen');

echo $fail ? "\n$fail failure(s)\n" : "\nall ok\n";
exit($fail ? 1 : 0);
