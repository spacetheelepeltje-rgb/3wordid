<?php
/**
 * Password reset helpers (tokens, throttle keys, mailer config, pages).
 * No database and no SMTP needed.
 *
 * Run from the repo root:  php tools/test_password_reset.php
 * Not needed on the web server. Exit code 1 when something differs.
 */

require_once __DIR__ . '/../php/bumperchat.php';
require_once __DIR__ . '/../php/mailer.php';
require_once __DIR__ . '/../php/password_reset.php';

$root = realpath(__DIR__ . '/..');
$fail = 0;
function expect($label, $got, $want) {
    global $fail;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    }
}

// --- identifier normalisation (same idea as login, self-contained on this branch) ---
expect('three words', password_reset_three_tokens('  Red   Blue  FOX '), 'red blue fox');
expect('dashes', password_reset_three_tokens('red-blue-fox'), 'red blue fox');
expect('NL plate groups', password_reset_three_tokens('AB-123-C'), 'ab 123 c');
expect('compact plate is not three tokens', password_reset_three_tokens('AB123C'), '');
$nl = password_reset_identifier_words('ab123c', 'NL');
expect('NL compact plate includes ab 123 c', in_array('ab 123 c', $nl, true), true);

expect('no ids', password_reset_unique_ids([]), []);
expect('one id', password_reset_unique_ids([7, 7, 0]), [7]);
expect('two accounts stay two (do not send)', password_reset_unique_ids([7, 9]), [7, 9]);

// --- rate keys: stable, no raw email, no IP ---
$k1 = password_reset_rate_key('ident', 'user@example.com');
$k2 = password_reset_rate_key('ident', 'user@example.com');
$k3 = password_reset_rate_key('ident', 'other@example.com');
expect('rate key is 64 hex', (bool) preg_match('/^[a-f0-9]{64}$/', $k1), true);
expect('same identifier, same key', $k1, $k2);
expect('different identifier, different key', $k1 !== $k3, true);
expect('rate key is not the email', strpos($k1, 'user@example.com') === false, true);
$src = file_get_contents($root . '/php/password_reset.php');
expect('reset module does not store REMOTE_ADDR', preg_match('/REMOTE_ADDR/', $src) !== 1, true);
expect('token INSERT is present', strpos($src, 'INSERT INTO password_reset_tokens') !== false, true);
expect('token INSERT does not take a raw identifier column', preg_match('/INSERT INTO password_reset_tokens \([^)]*identifier/', $src) !== 1, true);

// --- token shape ---
$raw = bin2hex(random_bytes(32));
$hash = hash('sha256', $raw);
expect('token is 64 hex', (bool) preg_match('/^[a-f0-9]{64}$/', $raw), true);
expect('stored form is not the raw token', $hash !== $raw, true);
expect('find_token rejects junk without a database', password_reset_find_token(null, 'not-a-token'), null);
expect('find_token rejects empty', password_reset_find_token(null, ''), null);

// apply() validation without a valid token
$short = password_reset_apply(null, $raw, 'short', 'short');
expect('short password rejected', $short['error'] ?? '', 'reg.short');
$mis = password_reset_apply(null, $raw, 'a-long-enough-password', 'different-password');
expect('mismatch rejected', $mis['error'] ?? '', 'reg.mismatch');
$bad = password_reset_apply(null, $raw, 'a-long-enough-password', 'a-long-enough-password');
expect('unknown token rejected', $bad['error'] ?? '', 'reset.invalid');

// --- mailer ---
expect('mailer is off without config constants', mailer_configured(), false);
expect('mailer_send fails closed when unconfigured', mailer_send('user@example.com', 'Subject', 'Body'), false);
$example = file_get_contents($root . '/login/smtp.example.php');
expect('example file has only placeholders', strpos($example, 'PASTE_SMTP_PASSWORD_HERE') !== false, true);
expect('example password is a commented placeholder', strpos($example, "// define('SMTP_PASS', 'PASTE_SMTP_PASSWORD_HERE');") !== false, true);
expect('example has no uncommented SMTP_PASS', preg_match("/^\\s*define\\('SMTP_PASS'/m", $example) !== 1, true);
expect('example defines host/port/user/from/encryption', strpos($example, 'SMTP_HOST') !== false && strpos($example, 'SMTP_ENCRYPTION') !== false, true);

$mailer = file_get_contents($root . '/php/mailer.php');
expect('mailer never logs the recipient', strpos($mailer, 'error_log') !== false && preg_match('/error_log\\([^)]*\\$to/', $mailer) !== 1, true);
expect('no PHPMailer / Composer in this repo path', is_file($root . '/composer.json'), false);

// --- pages and wiring ---
foreach (['login/forgot.php', 'bumperchat/forgot.php'] as $f) {
    $s = file_get_contents($root . '/' . $f);
    expect("$f always can show the neutral sent message", strpos($s, 'reset.sent') !== false, true);
    expect("$f accepts identifier", strpos($s, 'name="identifier"') !== false, true);
    expect("$f does not mention Google on the form after send", strpos($s, 'elogin.google_account') === false, true);
}
$elogin = file_get_contents($root . '/login/email_login.php');
expect('3wordid login shows the forgot-password string', strpos($elogin, "t_raw('elogin.forgot')") !== false, true);
expect('forgot string contains the forgot.php link', strpos(file_get_contents($root . '/lang/en.php'), "'elogin.forgot' => '<a href=\"forgot.php\">") !== false, true);
$bclogin = file_get_contents($root . '/bumperchat/login.php');
expect('Bumperchat login links to forgot.php', strpos($bclogin, 'forgot.php') !== false, true);
foreach (['login/reset.php', 'bumperchat/reset.php'] as $f) {
    $s = file_get_contents($root . '/' . $f);
    expect("$f applies the token", strpos($s, 'password_reset_apply(') !== false, true);
}
expect('Bumperchat reset links stay in Bumperchat', strpos(file_get_contents($root . '/php/password_reset.php'), "/bumperchat/reset.php") !== false, true);
expect('safe_next allows forgot and reset', strpos(file_get_contents($root . '/php/bumperchat.php'), 'forgot|reset') !== false, true);

$sql = file_get_contents($root . '/sql/2026-12-03_password_reset.sql');
expect('SQL creates token table', strpos($sql, 'CREATE TABLE IF NOT EXISTS password_reset_tokens') !== false, true);
expect('SQL creates attempts table', strpos($sql, 'CREATE TABLE IF NOT EXISTS password_reset_attempts') !== false, true);
expect('SQL has no ip column', preg_match('/^\\s*`?ip`?\\s+/im', $sql) !== 1, true);

$en = include $root . '/lang/en.php';
expect('neutral sent message (en)', $en['reset.sent'] ?? '', 'If an account exists, we sent an email.');
expect('mail body has a link placeholder', strpos((string) ($en['reset.mail_body'] ?? ''), '{link}') !== false, true);
expect('Google mail is a different letter', ($en['reset.mail_google_subject'] ?? '') !== ($en['reset.mail_subject'] ?? '') && strpos((string) ($en['reset.mail_google_body'] ?? ''), 'Google') !== false, true);

if ($fail) {
    echo "$fail failed\n";
    exit(1);
}
echo "ok\n";
exit(0);
