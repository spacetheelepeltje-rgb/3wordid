<?php
/**
 * Bumperchat "My chats" (bumperchat/list_messages.php), compose.php, plate_help.php and the
 * chat.php redirect. No database: source wiring, lang keys, routing helpers.
 * Run from the repo root:  php tools/test_bumperchat_list_messages.php
 */
require_once __DIR__ . '/../php/bumperchat.php';

$fail = 0;
function expect($label, $got, $want) {
    global $fail;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    }
}
$root = dirname(__DIR__);
function src($f) { global $root; return (string) @file_get_contents($root . '/' . $f); }
function has($hay, $needle) { return strpos($hay, $needle) !== false; }

$list = src('bumperchat/list_messages.php');
$comp = src('bumperchat/compose.php');
$help = src('bumperchat/plate_help.php');
$shim = src('bumperchat/chat.php');
$plate_chat = src('bumperchat/plate_chat.php');
$js = src('js/bumperchat.js');
$bc = src('php/bumperchat.php');

// --- pages exist and lint-free is covered by php -l; here: wiring ---
expect('list page exists', $list !== '', true);
expect('compose page exists', $comp !== '', true);
expect('plate help page exists', $help !== '', true);

// chat.php is only a redirect that keeps the query string
expect('chat.php redirects to list_messages.php', has($shim, "Location: list_messages.php"), true);
expect('chat.php keeps the query string', has($shim, 'QUERY_STRING'), true);
expect('chat.php has no page markup left', has($shim, '<html'), false);

// list: login, compose icon, no My chats icon, expired plates pay
expect('list sends visitors to login', has($list, 'login.php?next=list_messages.php'), true);
expect('list has the compose icon to compose.php', has($list, "chat_tb_button('compose.php', 'compose'"), true);
expect('list has no My chats icon', has($list, 'chat_list_button(') || has($list, "'list', t_plain('bc.my_chats')"), false);
expect('list keeps the trial pill and Pay button', has($list, 'bc.trial_days') && has($list, 'bc.pay_now') && has($list, 'pay.php?words='), true);
expect('list refuses accounts without a plate', has($list, 'bumperchat_user_has_plate') && has($list, 'bc.first_register_plate'), true);
expect('list uses the chat list markup', has($list, 'chat-scroll plain') && has($list, 'chat-list') && has($list, 'chat_topbar('), true);
expect('list opens conversations in the shared view', has($list, '../3wid_list_messages.php?wid_id='), true);

// compose: plate face, country button, "?" help, live indicator, continue to plate_chat
expect('compose uses the plate face', has($comp, 'bumperchat_plate_face_html('), true);
expect('compose has the country icon button', has($comp, 'id="bcCountryBtn"') && has($comp, 'id="bcCountryPop" hidden'), true);
expect('compose has the ? help icon to plate_help.php', has($comp, 'id="bcHelp"') && has($comp, 'plate_help.php'), true);
expect('compose has the live indicator', has($comp, 'id="bcPlateStatus"') && has($comp, 'BC_COMPOSE_FORM'), true);
expect('compose continues to plate_chat', has($comp, 'bumperchat_plate_chat_url('), true);
expect('compose has no My chats icon (back arrow only)', has($comp, 'chat_list_button(') || has($comp, "'list', t_plain('bc.my_chats')"), false);
expect('compose does not bring back the three parts box', has($comp, 'bcThree') || has($comp, 'bc-three'), false);
expect('compose needs a login', has($comp, 'login.php?next=compose.php'), true);

// help: country rules, back
expect('help uses the shared country rules', has($help, 'bumperchat_country_rules_html('), true);
expect('help reuses the formats lede', has($help, 'bc.formats_lede'), true);
expect('help has a way back to compose', has($help, 'compose.php?country='), true);

// JS: indicator states and the known check
expect('js has the compose branch', has($js, 'root.BC_COMPOSE_FORM') && has($js, 'function composeStatus('), true);
expect('js asks 3wid_exists for known plates', has($js, "BC_EXISTS_URL || '../3wid_exists.php'"), true);
expect('js shows the pending notice for unregistered plates', has($js, 'bc_pending_notice') && has($js, 'rcpt-new'), true);

// unregistered plate chat shows the notice
expect('plate chat shows the notice for an unregistered plate', has($plate_chat, "if (!\$claimed)") && has($plate_chat, "t('bc.pending_notice')"), true);
expect('plate chat has no bullet-list icon (back arrow only)', has($plate_chat, "chat_tb_button('list_messages.php', 'list'") || has($plate_chat, 'chat_list_button('), false);
expect('shared chat view has no bullet-list icon in Bumperchat context', (bool) preg_match('~function chat_list_button\(\) \{\s*if \(bumperchat_active\(\)\) \{\s*return \'\';~', src('php/chat.php')), true);
expect('3wordID chat pages keep the My 3WordIDs list icon', has(src('php/chat.php'), "return chat_tb_button('3wid_list.php', 'list', t_plain('tb.my_ids'));"), true);

// routing: landing pages and shared helpers
expect('safe next allows list_messages', bumperchat_safe_next('list_messages.php', 'x'), 'list_messages.php');
expect('safe next allows compose', bumperchat_safe_next('compose.php', 'x'), 'compose.php');
expect('safe next allows plate_help', bumperchat_safe_next('plate_help.php?country=NL', 'x'), 'plate_help.php?country=NL');
expect('old chat.php return still allowed', bumperchat_safe_next('chat.php', 'x'), 'chat.php');
expect('default landing is the new list', bumperchat_safe_next('', 'list_messages.php'), 'list_messages.php');
expect('3wordID helper links in Bumperchat context point at the new list', has(src('php/chat.php'), "bumperchat/list_messages.php") && !has(src('php/chat.php'), "'bumperchat/chat.php'"), true);
expect('route_chat_only default target is the new list', has($bc, "string \$target = 'bumperchat/list_messages.php'"), true);
expect('create-account and login land on the new list', has(src('bumperchat/register.php'), "'list_messages.php'") && has(src('bumperchat/claim.php'), 'Location: list_messages.php'), true);
expect('usage stats know the new page', has(src('php/usage_stats.php'), "'bumperchat/list_messages.php'"), true);
foreach (glob($root . '/bumperchat/*.php') as $f) {
    if (basename($f) === 'chat.php') { continue; }
    expect(basename($f) . ' no longer links to chat.php', (bool) preg_match('~(?<![a-z_/])chat\.php~', preg_replace('#//.*#', '', (string) file_get_contents($f))), false);
}

// 3wordID pages untouched by this change (compared to the git index when available)
$changed = [];
@exec('cd ' . escapeshellarg($root) . ' && git diff --name-only origin/main 2>/dev/null', $changed);
$touched = array_filter($changed, function ($f) { return strpos($f, '3wid_') === 0; });
expect('no 3wid_* page is changed', array_values($touched), []);

// --- follow-up: log out icon in My chats, inline message entry in compose ---
expect('list: "Log out" link to logout.php replaces "Back to the homepage"', has($list, "array('logout.php', t_plain('bc.logout'), t_plain('bc.logout'))") && !has($list, "'back'    => array('index.php'"), true);
expect('list: no log out icon on the right any more', has($list, "chat_tb_button('logout.php'"), false);
expect('list keeps the compose icon', has($list, "chat_tb_button('compose.php', 'compose'"), true);
expect('logout page exists', src('bumperchat/logout.php') !== '', true);
expect('compose has no Continue button any more', has($comp, 'bc-cp-next" id="bcNext"') || has($comp, "t('bc.cp_next')"), false);
expect('compose has the message entry (textarea + send) like plate_chat', has($comp, 'class="composer bc-cp-composer"') && has($comp, 'id="message"') && has($comp, 'id="bcSend" class="send"'), true);
expect('compose keeps the ? help and the live indicator', has($comp, 'id="bcHelp"') && has($comp, 'id="bcPlateStatus"'), true);
expect('compose sends with the csrf token', has($comp, 'bumperchat_csrf_field()'), true);
expect('compose no-JS fallback passes a valid plate on with 307', has($comp, 'true, 307)'), true);
expect('js greys out send until plate valid and text typed', has($js, 'function composeSend(') && has($js, "cmpSend.disabled = !cmpOkWords"), true);

// lang: new keys in all four languages, notice text, no "three words" wording
$keys = ['bc.cp_title', 'bc.cp_next', 'bc.cp_help', 'bc.cp_checking', 'bc.cp_known', 'bc.cp_unknown', 'bc.cp_valid', 'bc.pending_notice', 'bc.ph_title', 'bc.ph_h'];
foreach (['en', 'nl', 'fr', 'es'] as $l) {
    $L = require $root . '/lang/' . $l . '.php';
    foreach ($keys as $k) {
        expect("lang $l: $k", isset($L[$k]) && trim((string) $L[$k]) !== '', true);
        if (isset($L[$k])) {
            expect("lang $l: $k says no 'three words'", (bool) preg_match('/three words|drie woorden|trois mots|tres palabras/i', (string) $L[$k]), false);
        }
    }
}
$en = require $root . '/lang/en.php';
$nl = require $root . '/lang/nl.php';
expect('en notice', $en['bc.pending_notice'], 'This message can be read once the license plate owner registers.');
expect('nl notice', $nl['bc.pending_notice'], 'Dit bericht kan worden gelezen zodra de eigenaar van het kenteken zich registreert.');

echo $fail === 0 ? "ok\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
