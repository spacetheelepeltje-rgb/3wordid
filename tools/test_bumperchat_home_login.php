<?php
/**
 * Homepage login slot and BCIDENT identifier cookie (no database).
 *
 * Run from the repo root:  php tools/test_bumperchat_home_login.php
 * Not needed on the web server. Exit code 1 when something differs.
 */

if (!function_exists('current_lang')) {
    function current_lang(): string { return 'en'; }
}
if (!function_exists('t')) {
    function t(string $key, array $vars = []): string { return $key; }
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

expect('cookie name', bumperchat_ident_cookie_name(), 'BCIDENT');
expect('trim identifier', bumperchat_ident_clean('  user@example.com  '), 'user@example.com');
expect('reject newline identifier', bumperchat_ident_clean("user\n@example.com"), '');
expect('reject empty', bumperchat_ident_clean('   '), '');
$long = str_repeat('a', 300);
expect('cap length at 255', strlen(bumperchat_ident_clean($long)), 255);

$_SERVER['SCRIPT_NAME'] = '/bumperchat/index.php';
expect('path scoped under /bumperchat', bumperchat_ident_cookie_path(), '/bumperchat');
$_SERVER['SCRIPT_NAME'] = '/subdir/bumperchat/login.php';
expect('path keeps site prefix', bumperchat_ident_cookie_path(), '/subdir/bumperchat');
$_SERVER['SCRIPT_NAME'] = '/index.php';
expect('site-root bumperchat host uses /', bumperchat_ident_cookie_path(), '/');

unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
$_SERVER['SCRIPT_NAME'] = '/bumperchat/index.php';
$opts = bumperchat_ident_cookie_options(time() + 10);
expect('SameSite Lax', $opts['samesite'] ?? '', 'Lax');
expect('HttpOnly (server-side read)', $opts['httponly'] ?? false, true);
expect('path in options', $opts['path'] ?? '', '/bumperchat');
expect('not Secure on plain HTTP', $opts['secure'] ?? true, false);
$_SERVER['HTTPS'] = 'on';
$opts = bumperchat_ident_cookie_options(time() + 10);
expect('Secure on HTTPS', $opts['secure'] ?? false, true);

expect('no identifier in cookie store when empty', bumperchat_ident_cookie_read(), '');
$_COOKIE['BCIDENT'] = 'red blue fox';
expect('read stored identifier', bumperchat_ident_cookie_read(), 'red blue fox');
unset($_COOKIE['BCIDENT']);

$src = file_get_contents($root . '/php/bumperchat.php');
expect('save helper never receives a password argument name as the cookie value setter only', preg_match('/function bumperchat_ident_cookie_save\\(string \\$identifier\\)/', $src) === 1, true);
expect('helpers do not mention password as a stored cookie', preg_match('/setcookie\\([^\\n]*password/i', $src) !== 1, true);

$index = file_get_contents($root . '/bumperchat/index.php');
expect('homepage Log in is a plain link to the login page', strpos($index, 'id="bcHomeLogin"') !== false && strpos($index, "href=\"login.php?next=<?php echo rawurlencode('chat.php'); ?>\"") !== false, true);
expect('homepage Log in sits in the same search-shell as Send a message', strpos($index, 'id="submitBtn"') !== false && strpos($index, 'id="bcHomeLogin"') !== false && strpos($index, '<details') === false, true);
expect('homepage has no login form or modal script', strpos($index, 'action="login.php"') === false && strpos($index, 'bc-home-login-panel') === false && strpos($index, 'bcHomeLoginPanel') === false, true);
$css = file_get_contents($root . '/css/newstyle.css');
expect('homepage Log in reuses the Send a message button CSS', strpos($css, '#submitBtn, #bcHomeLogin') !== false, true);
$shared = '';
if (preg_match('/#submitBtn, #bcHomeLogin \{([^}]+)\}/s', $css, $m)) {
    $shared = $m[1];
}
expect('shared rule sets the same font-size', strpos($shared, 'font-size: 16px') !== false, true);
expect('shared rule sets the same line-height', strpos($shared, 'line-height: 1.2') !== false, true);
expect('shared rule sets the same height', strpos($shared, 'height: 44px') !== false, true);
expect('shared rule resets button UA font and margin', strpos($shared, 'font: inherit') !== false && strpos($shared, 'margin: 0') !== false, true);
expect('no separate modal login CSS', strpos(file_get_contents($root . '/css/bumperchat.css'), 'bc-home-login-panel') === false, true);
expect('signed-in slot is in the search-shell and links to chat and logout', strpos($index, 'bc-home-signedin') !== false && strpos($index, 'href="chat.php"') !== false && strpos($index, 'href="logout.php"') !== false, true);

$login = file_get_contents($root . '/bumperchat/login.php');
expect('login saves cookie only after a successful user_id', strpos($login, "if (\$result['user_id'] > 0)") !== false && strpos($login, 'bumperchat_ident_cookie_save($id_value)') !== false, true);
expect('login does not save the password into the cookie', strpos($login, 'bumperchat_ident_cookie_save($password)') === false, true);
expect('login remaps a homepage return to chat', strpos($login, "if (\$next === 'index.php')") !== false && strpos($login, "\$next = 'chat.php'") !== false, true);
expect('login prefills from the cookie', strpos($login, 'bumperchat_ident_cookie_read()') !== false, true);

$who = bumperchat_home_signed_in_text(['full_name' => 'Jane Doe']);
expect('signed-in text uses the account name', $who, 'Jane Doe');

$en = include $root . '/lang/en.php';
expect('en Log in', $en['bc.home_login'] ?? '', 'Log in');
expect('en forget link', $en['bc.forget_ident'] ?? '', 'Not you?');
expect('cookie banner mentions BCIDENT', strpos((string) ($en['cookie.text'] ?? ''), 'BCIDENT') !== false, true);
expect('cookie banner says never the password', strpos((string) ($en['cookie.text'] ?? ''), 'never your password') !== false, true);
expect('terms cookie list mentions BCIDENT', strpos((string) ($en['terms.s10_p3'] ?? ''), 'BCIDENT') !== false, true);

if ($fail) {
    echo "$fail failed\n";
    exit(1);
}
echo "ok\n";
exit(0);
