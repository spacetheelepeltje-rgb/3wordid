<?php
/**
 * "Create account" in a visitor plate chat: the draft waits in the session (outbox) while the
 * visitor claims their OWN plate (claim flow: Google, password only, or email + password); it is
 * sent once from the new account. No database. Run from the repo root:
 *   php tools/test_bumperchat_create_account.php
 */
if (!function_exists('t')) {
    function t(string $key, array $vars = []): string { return $key; }
}
if (!function_exists('current_lang')) {
    function current_lang(): string { return 'en'; }
}
require_once __DIR__ . '/../php/bumperchat.php';
require_once __DIR__ . '/../php/email_auth.php';

$root = realpath(__DIR__ . '/..');
$fail = 0;
function expect($label, $got, $want) {
    global $fail;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    }
}
function src(string $rel): string {
    global $root;
    return (string) file_get_contents($root . '/' . $rel);
}

// --- Outbox: the "create" flag and the claim state reset
$_SESSION = [];
$target = ['words' => 'gh 456 j', 'country' => 'NL', 'region' => '', 'plate' => 'GH-456-J', 'display' => 'GH-456-J'];
bumperchat_outbox_set($target, '  hello  ');
expect('plain outbox is not a create draft', bumperchat_outbox_create_pending(), false);
bumperchat_claim_state_set(['country' => 'NL', 'plate' => 'XX-999-X', 'words' => 'xx 999 x']);
bumperchat_outbox_set($target, '  hello  ', true);
expect('create draft pending', bumperchat_outbox_create_pending(), true);
expect('draft is trimmed', bumperchat_outbox_get()['message'], 'hello');
bumperchat_outbox_start_create();
expect('create flow starts with an empty claim state (no prefilled plate)', bumperchat_claim_state(), []);
expect('create flag kept', bumperchat_outbox_create_pending(), true);
bumperchat_outbox_clear();
expect('cleared', bumperchat_outbox_create_pending(), false);
expect('nothing to deliver without a draft', bumperchat_outbox_deliver_after_create(['id' => 1], 'ab 123 c'), '');

// A draft addressed to the account's own plate is dropped, not sent to itself, and not kept
bumperchat_outbox_set($target, 'to myself', true);
expect('own plate = recipient: nothing sent, land on chats', bumperchat_outbox_deliver_after_create(['id' => 1], 'gh 456 j'), '');
expect('own plate = recipient: draft gone', bumperchat_outbox_get(), null);

// --- Password-only account: placeholder instead of an email address, nothing like an email hash
class CreateAccountStubStmt {
    public $insert_id = 7;
    public $bound = [];
    function bind_param($types, &...$vars) { $this->bound = $vars; return true; }
    function execute() { return true; }
    function close() {}
}
class CreateAccountStubConn {
    public $last;
    function prepare($sql) { $this->last = new CreateAccountStubStmt(); return $this->last; }
}
$conn = new CreateAccountStubConn();
$res = email_auth_register_no_email($conn, 'longpassword123');
expect('password-only account created', $res, ['user_id' => 7, 'error' => '']);
$email_col = (string) $conn->last->bound[0];
expect('email column holds a placeholder, not an address', strpos($email_col, 'noemail:') === 0 && strpos($email_col, '@') === false, true);
expect('placeholder is unique per account', $email_col !== 'noemail:' . md5(''), true);
expect('password is hashed', password_verify('longpassword123', (string) $conn->last->bound[1]), true);
expect('short password refused', email_auth_register_no_email($conn, 'short'), ['user_id' => 0, 'error' => 'reg.short']);
expect('placeholder is not an email for the stored-email reader', email_store_plain_safe($email_col), '');
function email_store_plain_safe(string $col): string {
    return function_exists('email_store_plain') ? email_store_plain(['email' => $col]) : '';
}

// --- Source checks: the steps are wired to the existing claim flow
$plate = src('bumperchat/plate_chat.php');
expect('Create account keeps the draft as a create draft', strpos($plate, 'bumperchat_outbox_set($target, $message, true)') !== false, true);
expect('Create account goes to the claim flow', strpos($plate, "header('Location: claim.php', true, 303)") !== false, true);
expect('sending anonymously drops a kept draft (no double send)', strpos($plate, "bumperchat_outbox_clear();\n        \$res = bumperchat_plate_chat_send") !== false, true);
expect('no register page of its own any more', strpos($plate, 'reply_register.php') === false, true);
$reg = src('bumperchat/claim_register.php');
expect('claim_register offers the login providers (Google)', strpos($reg, "bumperchat_external_login_providers('claim_register.php')") !== false, true);
expect('claim_register has a password-only mode', strpos($reg, 'email_auth_register_no_email(') !== false && strpos($reg, "'password'") !== false, true);
expect('claim_register still has email + password', strpos($reg, 'email_auth_register($conn, $email_value') !== false, true);
expect('claim_register short note without email', strpos($reg, "t('bc.no_email_note')") !== false, true);
$bc = src('php/bumperchat.php');
expect('login redirect does not deliver a create draft early', strpos($bc, 'bumperchat_outbox_create_pending() ? \'\' : bumperchat_outbox_deliver_after_login($user)') !== false, true);
expect('claim delivers the draft after the plate is created', strpos($bc, 'bumperchat_outbox_deliver_after_create($user, $words)') !== false, true);
expect('delivery uses the normal send (rate limits for registered senders)', strpos($bc, 'bumperchat_plate_chat_send($o, (string) $o[\'message\'], $user)') !== false, true);
$old = src('bumperchat/reply_register.php');
expect('old reply_register.php only redirects', strpos($old, 'email_auth_register') === false && strpos($old, 'claim.php') !== false, true);

// --- Language keys in all four languages
foreach (['en', 'nl', 'fr', 'es'] as $l) {
    $s = src("lang/$l.php");
    foreach (['bc.register_reply', 'bc.no_email_link', 'bc.use_email', 'bc.no_email_note'] as $k) {
        expect("$l has $k", strpos($s, "'$k' =>") !== false, true);
    }
}
expect('en label is Create account', strpos(src('lang/en.php'), "'bc.register_reply' => 'Create account'") !== false, true);

// --- 3wordID side untouched
foreach (['3wid_list.php', '3wid_list_messages.php', '3wid_add.php', '3wid_settings.php'] as $f) {
    expect("$f still says nothing about chats rename", strpos(src($f), 'bc.chat_h1') === false, true);
}
expect('3wordID list heading unchanged', strpos(src('lang/en.php'), "'list.h1' => 'Your 3WordIDs'") !== false, true);

echo $fail === 0 ? "ok\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
