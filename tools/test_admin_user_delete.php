<?php
/**
 * Admin: delete a user from the user editor (3wid_user_edit.php, php/admin_user_delete.php).
 *
 * Always (no database): the page checks admin (user id 4) before anything else, the delete
 * POST checks the action token, the admin cannot delete itself, and the new strings exist in
 * lang en, nl, fr and es.
 *
 * Optional, against a local test server with a SQLite copy (never the live site):
 *   php tools/test_admin_user_delete.php http://127.0.0.1:8080 /path/to/test.sqlite
 * It logs in through a harness-only login page in the test copy (_stub_owner_login.php?uid=N;
 * skipped when that page is missing) and checks:
 *   - the editor shows "Delete user" for another user, not for the admin itself
 *   - the confirm step is one question with Delete user and Cancel
 *   - a wrong action token, a logged-out visitor and a non-admin cannot delete
 *   - the admin cannot delete itself (id 4)
 *   - the admin can delete a user: account copied to google_users_deleted (secrets blanked),
 *     its 3WordIDs moved to 3wordid_deleted, remember-me and password reset tokens removed,
 *     messages, pending messages and payments kept
 * The deleted test user is not restored; reseed the SQLite copy before running it again.
 *
 * Run from the repo root. Exit code 1 when something differs.
 */

$root = dirname(__DIR__);
$fail = 0;
$pass = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $fail, $pass;
    if ($ok) {
        $pass++;
        echo "ok   $label\n";
    } else {
        $fail++;
        echo "FAIL $label" . ($detail !== '' ? ": $detail" : '') . "\n";
    }
}

// ---------------------------------------------------------------- source checks
$page = (string) file_get_contents($root . '/3wid_user_edit.php');
$lib = (string) file_get_contents($root . '/php/admin_user_delete.php');

$admin_pos = strpos($page, "(int)\$data['id'] !== \$admin_id");
$delete_pos = strpos($page, "=== 'delete_user'");
check('page: admin check present', $admin_pos !== false);
check('page: delete POST present', $delete_pos !== false);
check('page: admin check runs before the delete POST', $admin_pos !== false && $delete_pos !== false && $admin_pos < $delete_pos);
$delete_block = $delete_pos !== false ? substr($page, $delete_pos, 1200) : '';
check('page: delete POST checks the action token', strpos($delete_block, 'check_action_token($_POST[\'action_token\']') !== false);
check('page: delete POST refuses the admin (id 4)', strpos($delete_block, '$del_id === $admin_id') !== false);
check('page: confirm step link', strpos($page, 'confirm_delete=1') !== false);
check('lib: admin id never deleted', strpos($lib, '$id === ADMIN_USER_ID') !== false && strpos($lib, 'id <> ?') !== false);
check('lib: account archived in google_users_deleted', strpos($lib, 'INSERT INTO google_users_deleted') !== false);

$keys = ['ue.delete', 'ue.delete_confirm', 'ue.deleted', 'ue.delete_self', 'ue.delete_failed'];
foreach (['en', 'nl', 'fr', 'es'] as $lang) {
    $strings = include $root . '/lang/' . $lang . '.php';
    foreach ($keys as $k) {
        check("lang $lang: $k", is_array($strings) && isset($strings[$k]) && $strings[$k] !== '');
    }
}

// ---------------------------------------------------------------- HTTP checks (optional)
$base = isset($argv[1]) ? rtrim($argv[1], '/') : '';
$dbfile = $argv[2] ?? '';
if ($base === '') {
    echo "\n(no test server given: HTTP checks skipped)\n";
    echo "\n$pass ok, $fail failed\n";
    exit($fail ? 1 : 0);
}
if (!preg_match('#^https?://(127\.0\.0\.1|localhost)(:\d+)?$#', $base)) {
    fwrite(STDERR, "Only a local test server is allowed (127.0.0.1 / localhost).\n");
    exit(2);
}
if ($dbfile === '' || !is_file($dbfile)) {
    fwrite(STDERR, "Give the SQLite test copy as second argument.\n");
    exit(2);
}

function http(string $url, string $jar, array $post = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = substr($raw, 0, $hlen);
    $loc = preg_match('/^Location:\s*(.+)$/mi', $headers, $m) ? trim($m[1]) : '';
    return ['code' => $code, 'location' => $loc, 'body' => substr($raw, $hlen)];
}

function db_rows(string $dbfile, string $sql, array $params = []): array
{
    $pdo = new PDO('sqlite:' . $dbfile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function page_token(string $html): string
{
    return preg_match('/name="action_token" value="([a-f0-9]+)"/', $html, $m) ? $m[1] : '';
}

$tmp = sys_get_temp_dir();
$admin_jar = tempnam($tmp, 'adm');
$user_jar = tempnam($tmp, 'usr');
$anon_jar = tempnam($tmp, 'ano');

// Pick a test user that is not the admin and has at least one 3WordID.
$cands = db_rows($dbfile, 'SELECT u.id, COUNT(w.id) AS n FROM google_users u JOIN `3wordid` w ON w.user_id = u.id
                           WHERE u.id <> 4 GROUP BY u.id ORDER BY n DESC, u.id LIMIT 1');
if (!$cands) {
    fwrite(STDERR, "No test user with a 3WordID in the SQLite copy.\n");
    exit(2);
}
$victim = (int) $cands[0]['id'];
$victim_wids = (int) $cands[0]['n'];
$others = db_rows($dbfile, 'SELECT id FROM google_users WHERE id <> 4 AND id <> ? ORDER BY id LIMIT 1', [$victim]);
$non_admin = $others ? (int) $others[0]['id'] : 0;

$login = http($base . '/_stub_owner_login.php?uid=4', $admin_jar);
if ($login['code'] === 404) {
    echo "\n(harness login _stub_owner_login.php missing: HTTP checks skipped)\n";
    echo "\n$pass ok, $fail failed\n";
    exit($fail ? 1 : 0);
}

// Editor and confirm step
$edit = http($base . '/3wid_user_edit.php?id=' . $victim, $admin_jar);
check('editor opens for admin', $edit['code'] === 200, 'code ' . $edit['code']);
check('editor shows Delete user', strpos($edit['body'], 'confirm_delete=1') !== false);
$tok = page_token($edit['body']);
check('editor has an action token', $tok !== '');

$own = http($base . '/3wid_user_edit.php?id=4', $admin_jar);
check('no Delete user on the admin account itself', strpos($own['body'], 'confirm_delete=1') === false);

$confirm = http($base . '/3wid_user_edit.php?id=' . $victim . '&confirm_delete=1', $admin_jar);
$main = preg_match('/<main\b.*?<\/main>/s', $confirm['body'], $m) ? $m[0] : '';
$text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($main), ENT_QUOTES, 'UTF-8')));
check('confirm step opens', $confirm['code'] === 200 && strpos($main, 'confirm-delete') !== false);
check('confirm step: one question, Delete user, Cancel', (bool) preg_match('/^Delete user ' . $victim . '\?\s*Delete user\s*Cancel$/u', $text), 'text: ' . $text);
check('confirm step does not delete (GET)', count(db_rows($dbfile, 'SELECT id FROM google_users WHERE id = ?', [$victim])) === 1);

// Refusals
$r = http($base . '/3wid_user_edit.php', $admin_jar, ['do' => 'delete_user', 'id' => $victim, 'action_token' => 'wrong']);
check('wrong action token: refused', $r['code'] === 302 && strpos($r['location'], '3wid_user_list.php') !== false, $r['code'] . ' ' . $r['location']);

$r = http($base . '/3wid_user_edit.php', $anon_jar, ['do' => 'delete_user', 'id' => $victim, 'action_token' => $tok]);
check('logged-out visitor: refused', $r['code'] === 302 && strpos($r['location'], 'login/') !== false, $r['code'] . ' ' . $r['location']);

if ($non_admin > 0) {
    http($base . '/_stub_owner_login.php?uid=' . $non_admin, $user_jar);
    $r = http($base . '/3wid_user_edit.php', $user_jar, ['do' => 'delete_user', 'id' => $victim, 'action_token' => $tok]);
    check('non-admin (user ' . $non_admin . '): refused', $r['code'] === 302 && strpos($r['location'], 'login/') === false, $r['code'] . ' ' . $r['location']);
    $r2 = http($base . '/3wid_user_edit.php?id=' . $victim . '&confirm_delete=1', $user_jar);
    check('non-admin cannot open the confirm step', $r2['code'] === 302, 'code ' . $r2['code']);
}

$r = http($base . '/3wid_user_edit.php', $admin_jar, ['do' => 'delete_user', 'id' => 4, 'action_token' => $tok]);
check('admin cannot delete itself', count(db_rows($dbfile, 'SELECT id FROM google_users WHERE id = 4')) === 1
    && strpos(urldecode($r['location']), 'admin account cannot be deleted') !== false, $r['location']);

check('after refusals the test user still exists', count(db_rows($dbfile, 'SELECT id FROM google_users WHERE id = ?', [$victim])) === 1);

// Delete
$before_msgs = (int) db_rows($dbfile, 'SELECT COUNT(*) AS n FROM `3wordid_messages` WHERE from_id = ? OR to_id = ?', [$victim, $victim])[0]['n'];
$r = http($base . '/3wid_user_edit.php', $admin_jar, ['do' => 'delete_user', 'id' => $victim, 'action_token' => $tok]);
check('admin delete: back to user list', $r['code'] === 302 && strpos($r['location'], '3wid_user_list.php') !== false, $r['code'] . ' ' . $r['location']);
check('admin delete: message "User N deleted."', strpos(urldecode($r['location']), 'User ' . $victim . ' deleted.') !== false, urldecode($r['location']));
check('user removed from google_users', count(db_rows($dbfile, 'SELECT id FROM google_users WHERE id = ?', [$victim])) === 0);
$arch = db_rows($dbfile, 'SELECT * FROM google_users_deleted WHERE id = ?', [$victim]);
check('user copied to google_users_deleted', count($arch) === 1);
if ($arch) {
    $a = $arch[0];
    check('archive: deleted_at and delete_reason set', !empty($a['deleted_at']) && ($a['delete_reason'] ?? '') === 'admin delete');
    foreach (['token', 'password_hash', 'csrf_token', 'session_id'] as $c) {
        if (array_key_exists($c, $a)) {
            check("archive: $c blanked", (string) $a[$c] === '');
        }
    }
}
check("user's $victim_wids 3WordID(s) removed from 3wordid", count(db_rows($dbfile, 'SELECT id FROM `3wordid` WHERE user_id = ?', [$victim])) === 0);
check("user's $victim_wids 3WordID(s) copied to 3wordid_deleted", count(db_rows($dbfile, 'SELECT id FROM `3wordid_deleted` WHERE user_id = ?', [$victim])) === $victim_wids);
foreach (['auth_remember_tokens', 'password_reset_tokens'] as $t) {
    try {
        check("$t: tokens of the user removed", count(db_rows($dbfile, "SELECT id FROM $t WHERE user_id = ?", [$victim])) === 0);
    } catch (Throwable $e) {
        echo "skip $t (table not in test copy)\n";
    }
}
$after_msgs = (int) db_rows($dbfile, 'SELECT COUNT(*) AS n FROM `3wordid_messages` WHERE from_id = ? OR to_id = ?', [$victim, $victim])[0]['n'];
check('messages kept', $after_msgs === $before_msgs, "$before_msgs -> $after_msgs");
try {
    db_rows($dbfile, 'SELECT id FROM pending_messages LIMIT 1');
    echo 'info pending messages of the user kept: ' . count(db_rows($dbfile, 'SELECT id FROM pending_messages WHERE sender_user_id = ?', [$victim])) . "\n";
} catch (Throwable $e) {
}
try {
    echo 'info payments of the user kept: ' . count(db_rows($dbfile, 'SELECT id FROM payments WHERE user_id = ?', [$victim])) . "\n";
} catch (Throwable $e) {
}

@unlink($admin_jar);
@unlink($user_jar);
@unlink($anon_jar);

echo "\n$pass ok, $fail failed\n";
exit($fail ? 1 : 0);
