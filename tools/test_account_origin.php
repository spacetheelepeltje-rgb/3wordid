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

echo $fail === 0 ? "ok\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
