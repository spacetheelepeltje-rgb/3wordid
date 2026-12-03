<?php
/**
 * Login with email, 3WordID or licence plate (same account password).
 * No database needed for these checks.
 *
 * Run from the repo root:  php tools/test_email_auth_login.php
 * Not needed on the web server. Exit code 1 when something differs.
 */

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

// --- identifier normalisation ---
expect('email is detected', email_auth_is_email('  User@Example.COM '), true);
expect('3WordID is not an email', email_auth_is_email('red blue fox'), false);
expect('plate is not an email', email_auth_is_email('AB-123-C'), false);
expect('empty is not an email', email_auth_is_email(''), false);

expect('words, extra spaces and case', email_auth_three_tokens('  Red   Blue  FOX '), 'red blue fox');
expect('words with dashes', email_auth_three_tokens('red-blue-fox'), 'red blue fox');
expect('words with commas', email_auth_three_tokens('red,blue,fox'), 'red blue fox');
expect('words with dots', email_auth_three_tokens('red.blue.fox'), 'red blue fox');
expect('NL plate as three groups', email_auth_three_tokens('AB-123-C'), 'ab 123 c');
expect('NL plate with spaces', email_auth_three_tokens('AB 123 C'), 'ab 123 c');
expect('compact plate is not three tokens', email_auth_three_tokens('AB123C'), '');
expect('two tokens are not a 3WordID', email_auth_three_tokens('red blue'), '');
expect('four tokens are not a 3WordID', email_auth_three_tokens('one two three four'), '');

$nl = email_auth_identifier_words('AB-123-C', 'NL');
expect('NL plate AB-123-C includes ab 123 c', in_array('ab 123 c', $nl, true), true);
$compact = email_auth_identifier_words('ab123c', 'NL');
expect('NL compact plate includes ab 123 c', in_array('ab 123 c', $compact, true), true);
$spaced = email_auth_identifier_words('  AB  123  C  ');
expect('spaced NL-style plate includes ab 123 c without a country', in_array('ab 123 c', $spaced, true), true);

$fr = email_auth_identifier_words('AB123CD', 'FR');
expect('FR plate with country includes ab 123 cd', in_array('ab 123 cd', $fr, true), true);

// A plate that fits more than one official country: several word strings may appear.
// Picking one silently would be unsafe; the login requires a unique account (or a country).
$multi = email_auth_identifier_words('AB-123-C'); // no country
expect('ambiguous plate without country still includes the three-token reading', in_array('ab 123 c', $multi, true), true);

// unique id helper (collision vs single owner)
expect('no ids: reject', email_auth_unique_user_id([]), 0);
expect('one id: accept', email_auth_unique_user_id([7]), 7);
expect('same id twice: accept', email_auth_unique_user_id([7, 7]), 7);
expect('two accounts: reject (generic error)', email_auth_unique_user_id([7, 9]), 0);
expect('zeros ignored', email_auth_unique_user_id([0, 7]), 7);

// login() without a matching account (no DB): generic error, never a special "not found"
$miss = email_auth_login(null, 'red blue fox', 'a-long-enough-password');
expect('unknown 3WordID: generic error', $miss['error'] ?? '', 'elogin.invalid');
expect('unknown 3WordID: no user', $miss['user_id'] ?? -1, 0);
$miss_plate = email_auth_login(null, 'AB-123-C', 'a-long-enough-password', 'NL');
expect('unknown plate: generic error', $miss_plate['error'] ?? '', 'elogin.invalid');
$bad = email_auth_login(null, 'not-an-identifier', 'x');
expect('junk identifier: generic error', $bad['error'] ?? '', 'elogin.invalid');
$empty = email_auth_login(null, 'user@example.com', '');
expect('empty password: generic error', $empty['error'] ?? '', 'elogin.invalid');

// --- forms accept a 3WordID or plate (type=text, not type=email) ---
$main = file_get_contents($root . '/login/email_login.php');
$bc = file_get_contents($root . '/bumperchat/login.php');
foreach (['main' => $main, 'bumperchat' => $bc] as $name => $src) {
    expect("$name login field is text, not email", strpos($src, 'type="text"') !== false && strpos($src, 'type="email"') === false, true);
    expect("$name login posts identifier", strpos($src, 'name="identifier"') !== false, true);
    expect("$name login has optional country", strpos($src, 'email_auth_country_select(') !== false, true);
    expect("$name login does not pass a plate as the session email", strpos($src, "establish_user_session(\$conn, \$result['user_id'], \$plain_email") !== false, true);
}

$auth = file_get_contents($root . '/php/email_auth.php');
$google_block = '';
if (preg_match('/if \(empty\(\$user\[.password_hash.\]\)\) \{(.*?)\n    \}/s', $auth, $m)) {
    $google_block = $m[1];
}
expect('Google-only email login can still show elogin.google_account', strpos($google_block, "'elogin.google_account'") !== false && strpos($google_block, '$plain_email !==') !== false, true);
expect('Google-only plate/3WordID path returns the generic fail', strpos($google_block, 'return $fail;') !== false, true);

expect('login uses password_verify on the existing hash', strpos($auth, 'password_verify($password, $user[\'password_hash\'])') !== false, true);
expect('wrong password uses the same generic fail as an unknown identifier', strpos($auth, 'return $fail;') !== false && strpos($auth, 'password_verify') !== false, true);
expect('no IP stored on this login path', preg_match('/\$_SERVER\[.REMOTE_ADDR.\]/', $auth) !== 1, true);

$en = include $root . '/lang/en.php';
expect('en invalid mentions plate and 3WordID', strpos((string) ($en['elogin.invalid'] ?? ''), 'licence plate') !== false && strpos((string) $en['elogin.invalid'], '3WordID') !== false, true);
expect('en identifier label', $en['login.identifier'] ?? '', 'Email, 3WordID or licence plate');

if ($fail) {
    echo "$fail failed\n";
    exit(1);
}
echo "ok\n";
exit(0);
