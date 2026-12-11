<?php
/**
 * Bumperchat plate display with the country's dashes (plate_chat.php and list_messages.php).
 * A plate typed without dashes ("VLJ86P", "vlj 86 p") is shown with the dashes of its country
 * when that country uses dashes (NL, FR, BE, PT, ...), and without dashes when it does not
 * (IT, ES, DE, GB-style "AB12 CDE", ...). Display only: the three-part key stays the same.
 * No database: helpers + source wiring.
 *
 * Run from the repo root:  php tools/test_bumperchat_plate_dashes.php
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (!function_exists('current_lang')) {
    function current_lang(): string { return 'nl'; }
}
if (!function_exists('t')) {
    function t(string $key, array $vars = []): string { return $key; }
}
require_once __DIR__ . '/../php/bumperchat.php';

$fail = 0;
$n = 0;
function expect($label, $got, $want) {
    global $fail, $n;
    $n++;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    }
}

/** What plate_chat.php shows at the top for this input, for a visitor from $country. */
function chat_display(string $input, string $country): array {
    unset($_SESSION['bc_country']);
    $_SERVER['HTTP_CF_IPCOUNTRY'] = $country;
    $t = bumperchat_chat_target($input);
    if (empty($t['ok'])) {
        return ['', ''];
    }
    return [bumperchat_plate_display_dashes($t), (string) $t['words']];
}
function list_label(string $words, string $country): string {
    unset($_SESSION['bc_country']);
    $_SERVER['HTTP_CF_IPCOUNTRY'] = $country;
    return bumperchat_plate_label($words);
}

// [input, visitor country, expected display, expected three-part key]
$cases = [
    // NL uses dashes
    ['VLJ86P', 'NL', 'VLJ-86-P', 'vlj 86 p'],
    ['vlj 86 p', 'NL', 'VLJ-86-P', 'vlj 86 p'],
    ['VLJ-86-P', 'NL', 'VLJ-86-P', 'vlj 86 p'],
    ['ab123c', 'NL', 'AB-123-C', 'ab 123 c'],
    ['1kbb00', 'NL', '1-KBB-00', '1 kbb 00'],
    ['92zdng', 'NL', '92-ZD-NG', '92 zd ng'],
    // Dutch plate stays Dutch (with dashes) for a visitor from a country that uses spaces
    ['vlj 86 p', 'IT', 'VLJ-86-P', 'vlj 86 p'],
    ['vlj 86 p', 'DE', 'VLJ-86-P', 'vlj 86 p'],
    // country not known for sure: the visitor's country decides
    ['ab123cd', 'NL', 'AB-123-CD', 'ab 123 cd'],
    ['ab 123 cd', 'NL', 'AB-123-CD', 'ab 123 cd'],
    ['AB-123-CD', 'NL', 'AB-123-CD', 'ab 123 cd'],
    ['ab123cd', 'FR', 'AB-123-CD', 'ab 123 cd'],
    ['ab 123 cd', 'FR', 'AB-123-CD', 'ab 123 cd'],
    ['ab123cd', 'BE', 'AB-123-CD', 'ab 123 cd'],
    ['ab 123 cd', 'PT', 'AB-123-CD', 'ab 123 cd'],
    ['1abc234', 'BE', '1-ABC-234', '1 abc 234'],
    ['ab123cd', 'IT', 'AB 123 CD', 'ab 123 cd'],
    ['ab 123 cd', 'IT', 'AB 123 CD', 'ab 123 cd'],
    ['AB-123-CD', 'IT', 'AB 123 CD', 'ab 123 cd'],
    ['ab 123 cd', 'DE', 'AB 123 CD', 'ab 123 cd'],
    ['ab 123 cd', 'ES', 'AB 123 CD', 'ab 123 cd'],
    // British-style plates are written with a space
    ['ab12cde', 'NL', 'AB 12 CDE', 'ab 12 cde'],
    ['ab 12 cde', 'NL', 'AB 12 CDE', 'ab 12 cde'],
    ['ab12cde', 'FR', 'AB 12 CDE', 'ab 12 cde'],
    // plates with a country prefix keep their own country's display
    ['b abc 123', 'NL', 'ABC-123', 'b abc 123'],
    ['fin abc 123', 'IT', 'ABC-123', 'fin abc 123'],
    ['e 1234 bcd', 'NL', '1234 BCD', 'e 1234 bcd'],
    ['tx abc 1234', 'NL', 'ABC 1234', 'tx abc 1234'],
    // letter-only 3WordIDs are not plates
    ['red green blue', 'NL', 'RED GREEN BLUE', 'red green blue'],
];
foreach ($cases as [$in, $cc, $want_display, $want_words]) {
    [$d, $w] = chat_display($in, $cc);
    expect("plate_chat '$in' ($cc) display", $d, $want_display);
    expect("plate_chat '$in' ($cc) key unchanged", $w, $want_words);
}

// My chats (list_messages.php): stored keys shown as a licence plate
$labels = [
    ['vlj 86 p', 'NL', 'VLJ-86-P'],
    ['1 kbb 00', 'NL', '1-KBB-00'],
    ['ab 123 cd', 'FR', 'AB-123-CD'],
    ['ab 123 cd', 'IT', 'AB 123 CD'],
    ['ab 12 cde', 'NL', 'AB 12 CDE'],
    ['e 1234 bcd', 'NL', '1234 BCD'],
    ['red green blue', 'NL', 'red green blue'],
];
foreach ($labels as [$w, $cc, $want]) {
    expect("My chats '$w' ($cc)", list_label($w, $cc), $want);
}

// wiring: both pages use the display helpers; lookup still uses the three-part key
$root = dirname(__DIR__);
$pc = (string) file_get_contents($root . '/bumperchat/plate_chat.php');
$lm = (string) file_get_contents($root . '/bumperchat/list_messages.php');
expect('plate_chat uses display dashes', strpos($pc, "\$target['display'] = bumperchat_plate_display_dashes(\$target);") !== false, true);
expect('plate_chat lookup by words', strpos($pc, 'db_3wordid_get_threeword($words)') !== false, true);
expect('list header uses plate label', strpos($lm, 'bc_e(bumperchat_plate_label($single))') !== false, true);
expect('list rows use plate label', strpos($lm, "bumperchat_plate_label((string) \$c['name'])") !== false, true);
foreach (['3wid_list.php', '3wid_list_messages.php'] as $f) {
    expect("$f untouched", strpos((string) file_get_contents($root . '/' . $f), 'bumperchat_plate_label') === false, true);
}

echo $fail ? "$fail problem(s) in $n checks\n" : "OK $n checks\n";
exit($fail ? 1 : 0);
