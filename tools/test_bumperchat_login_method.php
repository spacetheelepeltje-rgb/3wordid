<?php
/**
 * Bumperchat login method per account (password vs Google), no database.
 * Run from the repo root:  php tools/test_bumperchat_login_method.php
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

expect('password account', bumperchat_account_login_method(['id' => 1, 'password_hash' => 'x', 'auth_provider' => 'password']), 'password');
expect('google-only account', bumperchat_account_login_method(['id' => 2, 'password_hash' => '', 'auth_provider' => null]), 'google');
expect('google-only, provider google', bumperchat_account_login_method(['id' => 3, 'password_hash' => null, 'auth_provider' => 'google']), 'google');
expect('google user who set a password', bumperchat_account_login_method(['id' => 4, 'password_hash' => 'x', 'auth_provider' => 'google']), 'password');
expect('unknown future provider, no password', bumperchat_account_login_method(['id' => 5, 'password_hash' => '', 'auth_provider' => 'apple']), 'google');
expect('null user', bumperchat_account_login_method(null), 'password');
$providers = bumperchat_external_login_providers('chat.php');
expect('google provider registered', isset($providers['google']['url']), true);
echo $fail === 0 ? "ok\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
