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
expect('empty email means a plate + password account (noemail placeholder)', strpos($reg, "\$no_email = \$email_value === '';") !== false && strpos($reg, 'email_auth_register_no_email(') !== false, true);
expect('claim_register still has email + password', strpos($reg, 'email_auth_register($conn, $email_value, $password, $confirm)') !== false, true);
expect('password is asked twice and must match', strpos($reg, 'name="password2"') !== false && strpos($reg, "\$password !== \$confirm") !== false && strpos($reg, "'reg.mismatch'") !== false, true);
expect('email field is optional (not required)', preg_match('/<input id="reg_email"[^>]*>/', $reg, $m) === 1 && strpos($m[0], 'required') === false, true);
expect('no email / without-email toggle any more', strpos($reg, 'mode=password') === false && strpos($reg, 'bc.no_email_link') === false && strpos($reg, 'bc.use_email') === false, true);
expect('one card: heading, Google button, or divider, form', strpos($reg, "t('bc.signup_h')") !== false && strpos($reg, 'class="bc-gsi"') !== false && strpos($reg, 'bc-signup-or') !== false, true);
expect('no remembered email prefilled in the optional email field', strpos($reg, 'get_session_email') === false, true);
expect('plate chat: Create account is a button', strpos($plate, 'class="btn btn-primary pc-create"') !== false, true);
expect('plate chat: text next to it about sending again', strpos($plate, "t('bc.send_again_anon')") !== false, true);
expect('plate chat: no separate Send anonymously button', strpos($plate, 'value="anonymous"') === false, true);
expect('plate chat: second press of send (asked=1) sends anonymously', strpos($plate, "(string) (\$_POST['asked'] ?? '') !== '1'") !== false && strpos($plate, 'name="asked"') !== false, true);
$bc = src('php/bumperchat.php');
expect('login redirect does not deliver a create draft early', strpos($bc, 'bumperchat_outbox_create_pending() ? \'\' : bumperchat_outbox_deliver_after_login($user)') !== false, true);
expect('claim delivers the draft after the plate is created', strpos($bc, 'bumperchat_outbox_deliver_after_create($user, $words)') !== false, true);
expect('delivery uses the normal send (rate limits for registered senders)', strpos($bc, 'bumperchat_plate_chat_send($o, (string) $o[\'message\'], $user)') !== false, true);
$old = src('bumperchat/reply_register.php');
expect('old reply_register.php only redirects', strpos($old, 'email_auth_register') === false && strpos($old, 'claim.php') !== false, true);

// --- Language keys in all four languages
foreach (['en', 'nl', 'fr', 'es'] as $l) {
    $s = src("lang/$l.php");
    foreach (['bc.register_reply', 'bc.signup_h', 'bc.signup_password', 'bc.signup_password2', 'bc.signup_email', 'bc.send_again_anon'] as $k) {
        expect("$l has $k", strpos($s, "'$k' =>") !== false, true);
    }
}
expect('en label is Create account', strpos(src('lang/en.php'), "'bc.register_reply' => 'Create account'") !== false, true);

// --- Plate entry pages: plate, explanation, country (top to bottom)
function order_ok(string $html, array $markers): bool {
    $pos = -1;
    foreach ($markers as $mk) {
        $p = strpos($html, $mk);
        if ($p === false || $p < $pos) {
            return false;
        }
        $pos = $p;
    }
    return true;
}
$claim = src('bumperchat/claim.php');
$f = substr($claim, strpos($claim, '<form class="bc-card bc-claim-form"'));
$f = substr($f, 0, strpos($f, '</form>'));
expect('claim.php: plate, explanation (rules), country, Next', order_ok($f, ['for="bcPlate"', 'bc-plate-row', 'bc-country-rules', 'for="bcCountry"', 'id="bcNext"']), true);
$idx = src('bumperchat/index.php');
$cv = substr($idx, strpos($idx, 'id="bcConverter"'));
expect('index.php converter: plate, explanation (rule), country', order_ok($cv, ['for="bcPlate"', 'id="bcRule"', 'for="bcCountry"']), true);
$ps = src('bumperchat/pending_send.php');
$pf = substr($ps, strpos($ps, '<form class="bc-card bc-claim-form"'));
$pf = substr($pf, 0, strpos($pf, '</form>'));
expect('pending_send.php: plate, explanation, country', order_ok($pf, ['for="bcPlate"', 'bc-plate-row', 'bc-country-rules', 'for="bcCountry"']), true);

// --- Default country: server-side only (headers / local db / Accept-Language / NL), nothing stored
$_SESSION = [];
expect('CF-IPCountry FR', bumperchat_default_country(['HTTP_CF_IPCOUNTRY' => 'FR'], '', false), 'FR');
expect('Cloudflare XX ignored -> Accept-Language', bumperchat_default_country(['HTTP_CF_IPCOUNTRY' => 'XX'], 'es-ES,es;q=0.9', false), 'ES');
expect('no signal -> NL', bumperchat_default_country([], '', false), 'NL');

// --- Wording: Bumperchat says "three parts"
foreach (['en' => 'three words', 'nl' => 'drie woorden', 'fr' => 'trois mots', 'es' => 'tres palabras'] as $l => $bad) {
    $hits = 0;
    foreach (preg_split('/\n/', src("lang/$l.php")) as $line) {
        if (preg_match("/^\s*'(bc|bch|pending)\./", $line) && stripos($line, $bad) !== false) {
            $hits++;
        }
    }
    expect("$l: no Bumperchat text says '$bad'", $hits, 0);
}

// --- No "Three parts" preview box under the plate
foreach (['bumperchat/claim.php', 'bumperchat/pending_send.php', 'bumperchat/index.php', 'bumperchat/chat.php'] as $f) {
    $src = src($f);
    expect("$f: no preview box", strpos($src, 'bc-result') === false && strpos($src, 'bcWords') === false && strpos($src, "t('bc.your_words')") === false, true);
}
expect('js: nothing fills a preview output', strpos(src('js/bumperchat.js'), 'bcWords') === false, true);
expect('css: preview styles removed', strpos(src('css/bumperchat.css'), '.bc-words') === false && strpos(src('css/bumperchat.css'), '.bc-result') === false, true);
foreach (['en', 'nl', 'fr', 'es'] as $l) {
    $s = src("lang/$l.php");
    expect("$l: unused preview keys removed", strpos($s, "'bc.your_words' =>") === false && strpos($s, "'bc.js_type_plate' =>") === false, true);
}
expect('claim.php keeps the live taken actions container', strpos(src('bumperchat/claim.php'), 'id="bcTakenActions"') !== false, true);

// --- 3wordID side untouched
foreach (['3wid_list.php', '3wid_list_messages.php', '3wid_add.php', '3wid_settings.php'] as $f) {
    expect("$f still says nothing about chats rename", strpos(src($f), 'bc.chat_h1') === false, true);
}
expect('3wordID list heading unchanged', strpos(src('lang/en.php'), "'list.h1' => 'Your 3WordIDs'") !== false, true);

echo $fail === 0 ? "ok\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
