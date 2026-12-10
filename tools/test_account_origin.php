<?php
/**
 * Where an account lands after login: a 3wordID account (first registered on 3wordID.com)
 * always on the 3wordID list, also through Bumperchat; a Bumperchat account on the chats.
 * No database. Run from the repo root:  php tools/test_account_origin.php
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

$normal = ['id' => 1, 'threeword' => 'apple pie tree', 'claim_source' => null, 'billing_product' => null];
$plate  = ['id' => 2, 'threeword' => 'l 657 fd', 'claim_source' => 'bumperchat', 'billing_product' => 'bumperchat_plate'];
$paid_plate = ['id' => 3, 'threeword' => 'gh 456 j', 'claim_source' => 'bumperchat', 'billing_product' => null];
$u = ['id' => 7];

// Origin
expect('normal 3WordIDs only', bumperchat_account_origin($u, [$normal], false), '3wordid');
expect('normal 3WordID and a plate', bumperchat_account_origin($u, [$normal, $plate], false), '3wordid');
expect('plates only', bumperchat_account_origin($u, [$plate, $paid_plate], false), 'bumperchat');
expect('plates only, ignores trial flag', bumperchat_account_origin($u, [$plate], false), 'bumperchat');
expect('nothing, no markers', bumperchat_account_origin($u, [], false), '3wordid');
expect('nothing, had a Bumperchat free month', bumperchat_account_origin($u, [], true), 'bumperchat');
expect('no user', bumperchat_account_origin(null, [], true), '3wordid');

// Login target per origin and requested page
expect('3wordid, nothing asked', bumperchat_login_target_by_origin('3wordid', ''), 'list');
expect('3wordid, chats asked (home Log in)', bumperchat_login_target_by_origin('3wordid', 'chat.php'), 'list');
expect('3wordid, index asked', bumperchat_login_target_by_origin('3wordid', 'index.php'), 'list');
expect('3wordid, claim asked', bumperchat_login_target_by_origin('3wordid', 'claim.php'), 'claim');
expect('3wordid, claim_register asked', bumperchat_login_target_by_origin('3wordid', 'claim_register.php'), 'claim');
expect('3wordid, plate chat asked', bumperchat_login_target_by_origin('3wordid', 'plate_chat.php?words=l+657+fd'), 'plate_chat.php?words=l+657+fd');
expect('3wordid, leave a message asked', bumperchat_login_target_by_origin('3wordid', 'pending_send.php'), 'pending_send.php');
expect('bumperchat, nothing asked', bumperchat_login_target_by_origin('bumperchat', ''), '');
expect('bumperchat, chats asked', bumperchat_login_target_by_origin('bumperchat', 'chat.php'), '');

// List URL from each place a login finishes
$_SERVER['SCRIPT_NAME'] = '/bumperchat/login.php';
expect('list url from /bumperchat/', bumperchat_main_list_url(), '../3wid_list.php');
$_SERVER['SCRIPT_NAME'] = '/login/welcome.php';
expect('list url from /login/', bumperchat_main_list_url(), '../3wid_list.php');
$_SERVER['SCRIPT_NAME'] = '/3wid_list.php';
expect('list url from the web root', bumperchat_main_list_url(), '3wid_list.php');

// Accounts created on Bumperchat ("Create account" on the Bumperchat login, "Register for a
// reply") record signup_source = 'bumperchat': with no normal 3WordID they are Bumperchat accounts.
$_SESSION = [];
expect('nothing, signup_source bumperchat', bumperchat_account_origin(['id' => 7, 'signup_source' => 'bumperchat'], [], false), 'bumperchat');
expect('nothing, signup_source empty', bumperchat_account_origin(['id' => 7, 'signup_source' => null], [], false), '3wordid');
expect('plates only, signup_source bumperchat', bumperchat_account_origin(['id' => 7, 'signup_source' => 'bumperchat'], [$plate], false), 'bumperchat');
expect('normal 3WordID wins over signup_source', bumperchat_account_origin(['id' => 7, 'signup_source' => 'bumperchat'], [$normal], false), '3wordid');
$_SESSION['bc_signup_source'] = ['user_id' => 7, 'source' => 'bumperchat'];
expect('session memo of the creating session', bumperchat_account_origin(['id' => 7, 'signup_source' => null], [], false), 'bumperchat');
expect('session memo is for that user only', bumperchat_account_origin(['id' => 8, 'signup_source' => null], [], false), '3wordid');
$_SESSION = [];
expect('signup bumperchat, no 3WordID: stays in Bumperchat chats', bumperchat_signup_is_bumperchat(['id' => 7, 'signup_source' => 'bumperchat'], []), true);
expect('signup bumperchat, normal 3WordID: 3wordID account', bumperchat_signup_is_bumperchat(['id' => 7, 'signup_source' => 'bumperchat'], [$normal]), false);
expect('no signup_source', bumperchat_signup_is_bumperchat(['id' => 7], []), false);
$_SESSION = [];

// Source checks: the Bumperchat login offers "Create account", which opens bumperchat/register.php
$login = file_get_contents(__DIR__ . '/../bumperchat/login.php');
$reg = @file_get_contents(__DIR__ . '/../bumperchat/register.php');
expect('login links to register.php', substr_count($login, 'href="register.php"') >= 2, true);
expect('register.php exists', is_string($reg) && $reg !== '', true);
expect('register.php creates an email account', strpos((string) $reg, 'email_auth_register(') !== false, true);
expect('register.php switches the account on', strpos((string) $reg, 'bumperchat_activate_user(') !== false, true);
expect('register.php records Bumperchat origin', strpos((string) $reg, "bumperchat_remember_signup_source(") !== false, true);
expect('register.php lands on the chats', strpos((string) $reg, "header('Location: list_messages.php'") !== false, true);
$chat = file_get_contents(__DIR__ . '/../bumperchat/list_messages.php');
expect('chats page keeps an account created on Bumperchat without a plate', strpos($chat, '!bumperchat_signup_is_bumperchat($user)') !== false, true);
$sql = @file_get_contents(__DIR__ . '/../sql/2026-12-09_bumperchat_signup_source.sql');
expect('SQL adds signup_source to google_users and google_users_deleted', is_string($sql) && substr_count($sql, 'ADD COLUMN IF NOT EXISTS signup_source') >= 2, true);

echo $fail === 0 ? "ok\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
