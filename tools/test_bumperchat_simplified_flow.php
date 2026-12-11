<?php
/**
 * Simplified Bumperchat flow (start page -> Log in / Send a message). No database.
 * The end-to-end flows (login, register, anonymous send, create account) were also run against
 * a local test site. Run from the repo root:
 *   php tools/test_bumperchat_simplified_flow.php
 */
if (!function_exists('t')) {
    function t(string $key, array $vars = []): string { return $key; }
}
if (!function_exists('current_lang')) {
    function current_lang(): string { return 'en'; }
}
require_once __DIR__ . '/../php/bumperchat.php';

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
function has(string $hay, string $needle): bool { return strpos($hay, $needle) !== false; }

// --- Start page: plate field, "Send a message" and "Log in" only
$index = src('bumperchat/index.php');
foreach (['bcClaimLink', 'bcSearchLeave', 'bcLeaveMsg'] as $id) {
    expect("index has no #$id", has($index, 'id="' . $id . '"'), false);
}
expect('index keeps Send a message (plate chat)', has($index, 'action="plate_chat.php"'), true);
expect('index keeps Log in with ?plate=', has($index, "'login.php?plate=' + encodeURIComponent(v)"), true);
expect('index keeps the logged-in bar', has($index, 'bc-home-signedin') && has($index, 'logout.php'), true);
expect('index shows "Message sent" after ?sent=1', has($index, "isset(\$_GET['sent'])") && has($index, "t('bc.anon_sent')"), true);
foreach (['en', 'nl', 'fr', 'es'] as $l) {
    $lang = include $root . "/lang/$l.php";
    expect("lang $l has bc.anon_sent", isset($lang['bc.anon_sent']) && $lang['bc.anon_sent'] !== '', true);
}

// --- Anonymous send goes back to the start page; logged in stays in the chat
$plate = src('bumperchat/plate_chat.php');
expect('anonymous send -> index.php?sent=1', has($plate, "(\$user ? \$self : 'index.php?sent=1')"), true);
expect('Create account still goes to claim.php', has($plate, "header('Location: claim.php', true, 303)"), true);

// --- Log in with a plate: unknown -> create account for it, known -> login step
$login = src('bumperchat/login.php');
expect('login checks whether the plate is registered', has($login, 'db_3wordid_exists_status($free[\'words\']) === null'), true);
expect('unknown plate -> claim_register.php with the plate in the claim state', has($login, 'bumperchat_claim_state_set([') && has($login, "header('Location: claim_register.php', true, 303)"), true);
expect('known plate keeps the password / Google step', has($login, "'from_plate' => 1"), true);
// The check login.php uses before claim_register.php (same as claim_register.php rechecks)
$t = bumperchat_chat_target('GH-456-J');
$c = $t['country'] !== '' ? bumperchat_country($t['country']) : null;
expect('typed NL plate resolves to a country and plate', $t['ok'] && $t['country'] === 'NL' && $t['plate'] === 'GH-456-J', true);
expect('claim_register recheck matches', $c && bumperchat_plate_to_words($c, $t['plate'], $t['region']) === $t['words'], true);
// "MN-321-P" also reads as a US (Minnesota) plate: same three parts, shown in the visitor's country
$t = bumperchat_chat_target('MN-321-P');
$nl = bumperchat_country('NL');
$nl_plate = bumperchat_format_plate($nl, 'MN-321-P', '');
expect('same three parts in NL', bumperchat_plate_to_words($nl, $nl_plate, ''), $t['words']);
expect('login.php prefers the visitor country for the plate face', has($login, 'bumperchat_remembered_country()') && has($login, "\$free = ['country' => \$home['code'], 'region' => '', 'plate' => \$home_plate] + \$free;"), true);
$t = bumperchat_chat_target('apple pie tree');
expect('three words (no plate) have no country, so no plate registration', $t['country'], '');

// --- Create account sign-up screen shows the plate as a licence plate
$reg = src('bumperchat/claim_register.php');
expect('claim_register shows the plate face', has($reg, 'bumperchat_plate_face_html($country') && has($reg, "'readonly' => true"), true);
$face = bumperchat_plate_face_html(bumperchat_country('NL'), ['value' => 'GH-456-J', 'readonly' => true]);
expect('read-only plate face has no input', has($face, 'is-readonly') && !has($face, '<input'), true);

// --- Create account with an own plate that is registered: log in, the draft goes once
$claim = src('bumperchat/claim.php');
expect('known own plate in the create-account flow -> login.php', has($claim, '!$user && bumperchat_outbox_create_pending()') && has($claim, "header('Location: login.php?' . http_build_query(\$login_qs), true, 303)"), true);
expect('owner on claim.php sends the waiting draft once', substr_count($claim, 'bumperchat_outbox_deliver_after_create($user,'), 2);
$bc = src('php/bumperchat.php');
expect('3wordID account (lands on its list) still sends the draft once', has($bc, "if (\$own_words !== '' && bumperchat_outbox_create_pending()"), true);

// Draft delivery empties the outbox first (no double send)
$_SESSION = [];
bumperchat_outbox_set(['words' => 'gh 456 j', 'country' => 'NL', 'plate' => 'GH-456-J'], 'hi', true);
expect('draft to the own plate is dropped and not kept', [bumperchat_outbox_deliver_after_create(['id' => 1], 'gh 456 j'), bumperchat_outbox_get()], ['', null]);

echo $fail === 0 ? "OK\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
