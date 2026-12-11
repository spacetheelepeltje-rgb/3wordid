<?php
/**
 * Bumperchat login without a plate: licence plate field (number-plate look) + password + Google.
 * No database. Run from the repo root:  php tools/test_bumperchat_login_plate_only.php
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
$login = (string) file_get_contents($root . '/bumperchat/login.php');
$has = function (string $n) use ($login): bool { return strpos($login, $n) !== false; };

// The "both" screen (no plate entered) asks for the licence plate, not "email / 3WordID / licence plate"
expect('no-plate screen has no login.identifier label', $has("t('login.identifier')"), false);
expect('no-plate screen has no email/3WordID placeholder', $has("t('elogin.identifier_ph')"), false);
expect('no-plate screen labels the plate field', $has("t('bc.plate')"), true);
expect('no-plate screen uses the number-plate face', substr_count($login, 'bumperchat_plate_face_html(') >= 2, true);
expect('plate field posts as identifier (login POST unchanged)', $has("'name' => 'identifier'"), true);
expect('plate face country: remembered / IP default, else NL', $has('bumperchat_country(bumperchat_remembered_country())'), true);
expect('password field stays', $has('name="password"'), true);
expect('Google button stays on the no-plate screen', $has('bc-login-provider'), true);
expect('forgot password link stays', substr_count($login, 'href="forgot.php"') >= 2, true);

// Plate entered on the start page: shown as a licence plate
expect('known ?plate= shows the plate face', $has("!empty(\$step['from_plate'])"), true);
// Unknown ?plate= still goes to create account
expect('unknown ?plate= -> claim_register.php', $has("header('Location: claim_register.php', true, 303)"), true);

// Plate face renders an editable text input named identifier
$face = bumperchat_plate_face_html(bumperchat_country('NL'), ['name' => 'identifier', 'value' => '']);
expect('plate face input is text', strpos($face, 'type="text"') !== false, true);
expect('plate face input posts identifier', strpos($face, 'name="identifier"') !== false, true);

// Plate spellings all resolve to the same three parts (login lookup)
require_once __DIR__ . '/../php/email_auth.php';
foreach (['VLJ-86-P', 'vlj 86 p', 'VLJ86P', 'vlj-86-p'] as $typed) {
    expect("login lookup '$typed' finds the plate's three parts", in_array('vlj 86 p', email_auth_identifier_words($typed), true), true);
}

if ($fail) {
    echo "$fail failed\n";
    exit(1);
}
echo "OK\n";
