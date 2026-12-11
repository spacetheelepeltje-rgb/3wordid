<?php
/**
 * Bumperchat Create account: optional Name (google_users.first_name) and the make / colour of a
 * Dutch plate (RDW) stored when the plate is registered. No database, no network. The end-to-end
 * flows (register with / without name, Google untouched, RDW lookup, badge on the plate chat) were
 * also run against a local test site. Run from the repo root:
 *   php tools/test_bumperchat_name_cartype.php
 */
require_once __DIR__ . '/../php/email_auth.php';
require_once __DIR__ . '/../php/car_chat.php';

$root = realpath(__DIR__ . '/..');
$fail = 0;
function expect($label, $got, $want) {
    global $fail;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    }
}
function src(string $rel): string { global $root; return (string) file_get_contents($root . '/' . $rel); }
function has(string $hay, string $needle): bool { return strpos($hay, $needle) !== false; }

// --- Name cleaning
expect('plain name', email_auth_clean_name('Jan'), 'Jan');
expect('whitespace collapsed', email_auth_clean_name("  Jan \t  de   Vries "), 'Jan de Vries');
expect('control characters removed', email_auth_clean_name("Ja\x00n\r\nX"), 'Ja n X');
expect('empty stays empty', email_auth_clean_name('   '), '');
expect('cut at 50 characters', mb_strlen(email_auth_clean_name(str_repeat('é', 80))), 50);

// --- RDW make text and plate helpers (car chat, reused)
expect('make: brand not repeated', car_make_from_rdw(['merk' => 'KIA', 'handelsbenaming' => 'PICANTO']), 'KIA PICANTO');
expect('make: model already starts with brand', car_make_from_rdw(['merk' => 'BMW', 'handelsbenaming' => 'BMW 320I']), 'BMW 320I');
expect('plate from words', car_plate_from_words('1 kbb 00'), '1KBB00');
expect('plate pattern of 3 parts', car_plate_pattern('ab 123 c'), true);

// --- Create account screen: name field, saved after the password registration only
$reg = src('bumperchat/claim_register.php');
expect('name input present', has($reg, 'name="name"') && has($reg, 'id="reg_name"'), true);
expect('name label is translated', has($reg, "t('bc.signup_name')"), true);
expect('name input before the password input', strpos($reg, 'id="reg_name"') < strpos($reg, 'id="reg_password"'), true);
expect('name saved after a successful registration', has($reg, 'email_auth_set_first_name($conn, (int) $result[\'user_id\'], $name_value)'), true);
expect('Google button/flow untouched (no name handling in google.php)', has(src('bumperchat/google.php'), 'first_name'), false);
$ea = src('php/email_auth.php');
expect('only password accounts get the typed name', has($ea, "AND auth_provider = 'password'"), true);
expect('first_name column used', has($ea, 'UPDATE google_users SET first_name = ?'), true);

// --- Name next to the plate
expect('My chats shows the name under the plate', has(src('bumperchat/list_messages.php'), "bc_e(account_holder_name(\$user)) . ' · '"), true);

// --- Car make / colour restored
$pb = src('php/plate_billing.php');
expect('claim stores RDW details', has($pb, 'plate_store_car_details($new_id, $words);'), true);
expect('only for plates entered as NL', has($pb, "!== 'NL'"), true);
expect('only stored when RDW found the car', has($pb, "\$rdw['status'] === 'found'"), true);
expect('plate chat shows the car badge', has(src('bumperchat/plate_chat.php'), 'car_topbar_badge($claimed'), true);

// --- Languages
foreach (['en', 'nl', 'fr', 'es'] as $l) {
    expect("lang $l has bc.signup_name", has(src("lang/$l.php"), "'bc.signup_name' =>"), true);
}

// --- 3WordID pages untouched (php/car_chat.php: the "Hide car types" setting lives there, see test_bumperchat_settings.php)
foreach (['3wid_list.php', '3wid_list_messages.php', 'php/account_settings.php'] as $f) {
    $diff = shell_exec('cd ' . escapeshellarg($root) . ' && git diff --name-only origin/main -- ' . escapeshellarg($f) . ' 2>/dev/null');
    expect("$f unchanged", trim((string) $diff), '');
}

echo $fail === 0 ? "OK\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
