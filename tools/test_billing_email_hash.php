<?php
/**
 * billing_trials.email_hash is CHAR(32) (sql/2026-11-18_bumperchat_trial_payments.sql).
 * plate_email_hash_for_user() must never return more than 32 characters, also for a
 * plate + password account (email column "noemail:<32 hex>", 40 characters), which
 * otherwise fails with "Data too long for column 'email_hash'" when the plate is claimed.
 * No database. Run from the repo root:  php tools/test_billing_email_hash.php
 */
require_once __DIR__ . '/../php/plate_billing.php';

$fail = 0;
function expect($label, $got, $want) {
    global $fail;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    }
}

$schema = (string) file_get_contents(__DIR__ . '/../sql/2026-11-18_bumperchat_trial_payments.sql');
preg_match('/email_hash\s+(?:VAR)?CHAR\((\d+)\)/i', $schema, $m);
$width = (int) ($m[1] ?? 0);
expect('schema width of billing_trials.email_hash', $width, 32);

$_SESSION = [];
$placeholder = 'noemail:' . bin2hex(random_bytes(16));
$cases = [
    'plate + password account (noemail placeholder)' => ['email' => $placeholder],
    'email stored as md5' => ['email' => md5('owner@example.com')],
    'legacy plain email in the email column' => ['email' => 'a.rather.long.address@example.com'],
    'no email column' => [],
];
foreach ($cases as $label => $user) {
    $h = plate_email_hash_for_user($user);
    expect("$label: fits CHAR($width)", strlen($h) <= $width, true);
}
expect('md5 email column is used as is', plate_email_hash_for_user(['email' => md5('owner@example.com')]), md5('owner@example.com'));
expect('legacy plain email is hashed to 32 chars', plate_email_hash_for_user(['email' => 'Owner@Example.com']), md5('Owner@Example.com'));
expect('placeholder hash is stable', plate_email_hash_for_user(['email' => $placeholder]), plate_email_hash_for_user(['email' => $placeholder]));
expect('different placeholders give different hashes', plate_email_hash_for_user(['email' => $placeholder]) !== plate_email_hash_for_user(['email' => 'noemail:' . str_repeat('0', 32)]), true);
expect('empty stays empty', plate_email_hash_for_user([]), '');

echo $fail === 0 ? "OK\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
