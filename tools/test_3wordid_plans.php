<?php
/**
 * Checks 3WordID plans (php/payments/3wordid_plans.json + php/payments/3wordid_plans.php):
 * JSON loading and validation, server-side prices, the logged payment row, the
 * paid webhook setting max_3wids / paid_until (idempotent), and that Bumperchat
 * plate payments still work. Uses an in-memory SQLite database and a stubbed
 * Mollie API: no MySQL, no network, no login/payments.config.php needed.
 * Run from the repo root:  php tools/test_3wordid_plans.php
 * Not needed on the web server. Exit code 1 when something differs.
 */

if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP: pdo_sqlite is not available\n";
    exit(0);
}

// --- a tiny mysqli look-alike on SQLite (only what the payments code uses) ---
class T3Result {
    public $num_rows; private $rows; private $i = 0;
    function __construct(array $rows) { $this->rows = $rows; $this->num_rows = count($rows); }
    function fetch_assoc() { return $this->rows[$this->i++] ?? null; }
}
class T3Stmt {
    public $affected_rows = 0; private $pdo; private $sql; private $vals = []; private $res;
    function __construct(PDO $pdo, string $sql) { $this->pdo = $pdo; $this->sql = $sql; }
    function bind_param($types, &...$vars) { $this->vals = &$vars; return true; }
    function execute() {
        $st = $this->pdo->prepare($this->sql);
        $vals = [];
        foreach ($this->vals as $v) { $vals[] = $v; }
        $st->execute($vals);
        $this->res = new T3Result($st->columnCount() ? $st->fetchAll(PDO::FETCH_ASSOC) : []);
        $this->affected_rows = $st->rowCount();
        T3Conn::$last_id = (int) $this->pdo->lastInsertId();
        return true;
    }
    function get_result() { return $this->res; }
    function close() {}
}
class T3Conn {
    public static $pdo; public static $last_id = 0;
    function __get($n) { return $n === 'insert_id' ? self::$last_id : null; }
    static function sql(string $sql): string {
        if (preg_match("/^SHOW TABLES LIKE '(\w+)'/i", $sql, $m)) {
            return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . $m[1] . "'";
        }
        if (preg_match("/^SHOW COLUMNS FROM (\w+) LIKE '(\w+)'/i", $sql, $m)) {
            return "SELECT name FROM pragma_table_info('" . $m[1] . "') WHERE name = '" . $m[2] . "'";
        }
        return preg_replace('/^INSERT IGNORE/i', 'INSERT OR IGNORE', $sql);
    }
    function prepare($sql) { return new T3Stmt(self::$pdo, self::sql($sql)); }
    function query($sql) {
        $st = self::$pdo->query(self::sql($sql));
        return $st->columnCount() ? new T3Result($st->fetchAll(PDO::FETCH_ASSOC)) : true;
    }
}
function get_db_conn() { return new T3Conn(); }

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
T3Conn::$pdo = $pdo;
$pdo->exec("CREATE TABLE google_users (id INTEGER PRIMARY KEY, max_3wids INTEGER NOT NULL DEFAULT 0, paid_until TEXT NULL, reseller_id INTEGER NULL)");
$pdo->exec("CREATE TABLE payments (id INTEGER PRIMARY KEY AUTOINCREMENT, order_ref TEXT NOT NULL UNIQUE, user_id INTEGER NOT NULL,
    wid_id INTEGER NULL, product_key TEXT NOT NULL, subject TEXT NULL, amount TEXT NOT NULL, currency TEXT NOT NULL DEFAULT 'EUR',
    interval_unit TEXT NOT NULL DEFAULT 'year', interval_count INTEGER NOT NULL DEFAULT 1, method TEXT NOT NULL DEFAULT 'ideal',
    mollie_payment_id TEXT NULL UNIQUE, checkout_url TEXT NULL, status TEXT NOT NULL DEFAULT 'open', paid_at TEXT NULL,
    period_start TEXT NULL, period_end TEXT NULL, metadata_json TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, reseller_id INTEGER NULL)");
$pdo->exec("CREATE TABLE payment_events (id INTEGER PRIMARY KEY AUTOINCREMENT, mollie_payment_id TEXT NOT NULL, status_seen TEXT NOT NULL,
    received_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, processed_at TEXT NULL, UNIQUE (mollie_payment_id, status_seen))");
$pdo->exec("INSERT INTO google_users (id, max_3wids, reseller_id) VALUES (41, 0, 7), (42, 0, NULL), (43, 4, NULL)");

$GLOBALS['_payments_config_stub'] = [
    'public_base_url' => 'https://www.3wordid.com',
    'mollie' => ['api_key' => 'test_stubkey123'],
    'products' => ['bumperchat_plate' => ['name' => 'Bumperchat plate', 'amount' => '7.95', 'currency' => 'EUR',
        'interval' => 'year', 'interval_count' => 1, 'method' => 'ideal', 'renewal' => 'manual',
        'description' => 'Bumperchat {subject} — {period}']],
];
$GLOBALS['_reseller_schema_ready'] = true;
$GLOBALS['_reseller_payments_column_ready'] = true;

// Mollie stub: remembers created payments; $mollie_status[tr_id] is what GET returns.
$mollie_sent = [];
$mollie_status = [];
$GLOBALS['_mollie_api_stub'] = function (string $method, string $path, ?array $body) use (&$mollie_sent, &$mollie_status) {
    if ($method === 'POST' && $path === '/payments') {
        $id = 'tr_test' . (count($mollie_sent) + 1);
        $mollie_sent[$id] = $body;
        $mollie_status[$id] = 'open';
        return ['ok' => true, 'error' => '', 'status' => 201, 'data' => ['id' => $id, 'status' => 'open',
            'metadata' => $body['metadata'] ?? [], '_links' => ['checkout' => ['href' => 'https://www.mollie.com/checkout/' . $id]]]];
    }
    if ($method === 'GET' && preg_match('#^/payments/(tr_\w+)$#', $path, $m) && isset($mollie_sent[$m[1]])) {
        return ['ok' => true, 'error' => '', 'status' => 200, 'data' => ['id' => $m[1], 'status' => $mollie_status[$m[1]],
            'metadata' => $mollie_sent[$m[1]]['metadata'] ?? []]];
    }
    return ['ok' => false, 'error' => 'not found', 'status' => 404, 'data' => null];
};

require_once __DIR__ . '/../php/resellers.php';
require_once __DIR__ . '/../php/notify.php';
require_once __DIR__ . '/../php/plate_billing.php';
require_once __DIR__ . '/../php/payments/3wordid_plans.php';

$fail = 0;
function expect($label, $got, $want) {
    global $fail;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    }
}
function user_row(int $id): array {
    return T3Conn::$pdo->query('SELECT * FROM google_users WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
}
function pay_row(string $ref): array {
    $st = T3Conn::$pdo->prepare('SELECT * FROM payments WHERE order_ref = ?');
    $st->execute([$ref]);
    return $st->fetch(PDO::FETCH_ASSOC);
}
ini_set('error_log', '/dev/null'); // skipped-plan notices are expected below

// --- the shipped JSON file ---
$plans = threewordid_plans_load();
expect('shipped plans counts', array_column($plans, 'count'), [1, 2, 3, 10, 20]);
expect('shipped plans ids', array_column($plans, 'id'), ['3wid_1', '3wid_2', '3wid_3', '3wid_10', '3wid_20']);
foreach ($plans as $p) {
    expect('shipped ' . $p['id'] . ' currency', $p['currency'], 'EUR');
    expect('shipped ' . $p['id'] . ' cost format', (bool) preg_match('/^\d+\.\d{2}$/', $p['cost']), true);
    expect('shipped ' . $p['id'] . ' description', threewordid_plan_description($p) !== '', true);
}
expect('find 3wid_10', threewordid_plan_find('3wid_10')['count'] ?? null, 10);
expect('find unknown', threewordid_plan_find('nope'), null);

// --- validation ---
$json = json_encode([
    ['id' => 'a', 'count' => 1, 'cost' => '10', 'description' => 'One'],
    ['id' => 'b', 'count' => 2, 'cost' => 18.5, 'currency' => 'eur', 'description' => ['en' => 'Two EN', 'nl' => 'Twee NL']],
    ['id' => 'c', 'count' => '3', 'cost' => '25,00', 'description' => 'Three'],
    ['id' => 'a', 'count' => 5, 'cost' => '1.00'],             // duplicate id
    ['count' => 4, 'cost' => '1.00'],                            // no id
    ['id' => 'bad id!', 'count' => 4, 'cost' => '1.00'],         // bad id
    ['id' => 'z0', 'count' => 0, 'cost' => '1.00'],              // count 0
    ['id' => 'zn', 'count' => -2, 'cost' => '1.00'],             // negative
    ['id' => 'zf', 'count' => 1.5, 'cost' => '1.00'],            // not whole
    ['id' => 'zc', 'count' => 1, 'cost' => 'abc'],               // bad cost
    ['id' => 'zz', 'count' => 1, 'cost' => '0'],                 // free
    ['id' => 'zm', 'count' => 1, 'cost' => '-5'],                // negative cost
    ['id' => 'zx', 'count' => 1, 'cost' => '1.00', 'currency' => 'EURO'],
    'not an object',
]);
$v = threewordid_plans_load($json);
expect('valid ids only', array_column($v, 'id'), ['a', 'b', 'c']);
expect('cost 10 -> 10.00', $v[0]['cost'], '10.00');
expect('cost float 18.5 -> 18.50', $v[1]['cost'], '18.50');
expect('cost comma 25,00', $v[2]['cost'], '25.00');
expect('count string 3', $v[2]['count'], 3);
expect('currency upper', $v[1]['currency'], 'EUR');
expect('default currency', $v[0]['currency'], 'EUR');
expect('plain description', threewordid_plan_description($v[0], 'nl'), 'One');
expect('localized nl', threewordid_plan_description($v[1], 'nl'), 'Twee NL');
expect('localized fallback en', threewordid_plan_description($v[1], 'fr'), 'Two EN');
expect('object form with plans key', count(threewordid_plans_load('{"_how_to_edit":"x","plans":' . $json . '}')), 3);
expect('broken json', threewordid_plans_load('{not json'), []);
expect('empty', threewordid_plans_load(''), []);
expect('subject one', threewordid_plan_subject(['count' => 1]), '1 3WordID');
expect('subject many', threewordid_plan_subject(['count' => 10]), '10 3WordIDs');
expect('max_3wids for 1', threewordid_plan_max_3wids(1), 0);
expect('max_3wids for 10', threewordid_plan_max_3wids(10), 9);
expect('price en', threewordid_price('130.00', 'EUR', 'en'), '€130.00');
expect('price nl', threewordid_price('1300.5', 'EUR', 'nl'), '€ 1.300,50');

// --- start a payment: price from the JSON, never from the form ---
$_POST = ['plan_id' => '3wid_10', 'amount' => '0.01', 'count' => '999']; // tampered fields are ignored
$unknown = threewordid_plan_start('3wid_999', 41);
expect('unknown plan refused', $unknown['error'] ?? '', 'unknown_plan');
expect('unknown plan no row', (int) $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn(), 0);

$start = threewordid_plan_start($_POST['plan_id'], 41);
expect('start ok', $start['ok'] ?? false, true);
expect('checkout url', $start['checkout_url'] ?? '', 'https://www.mollie.com/checkout/tr_test1');
$sent = $mollie_sent['tr_test1'];
expect('mollie amount from JSON', $sent['amount'], ['currency' => 'EUR', 'value' => '75.00']);
expect('mollie redirect', $sent['redirectUrl'], 'https://www.3wordid.com/3wid_pay_return.php?ref=' . $start['order_ref']);
expect('mollie webhook', $sent['webhookUrl'], 'https://www.3wordid.com/payments/webhook.php');
expect('mollie description', $sent['description'], '3WordID.com: 10 3WordIDs — 1 year');
expect('mollie metadata count', $sent['metadata']['count'] ?? null, 10);
expect('mollie metadata plan', $sent['metadata']['plan_id'] ?? null, '3wid_10');

$row = pay_row($start['order_ref']);
expect('row product', $row['product_key'], '3wordid_plan');
expect('row subject', $row['subject'], '10 3WordIDs');
expect('row amount', $row['amount'], '75.00');
expect('row currency', $row['currency'], 'EUR');
expect('row status open', $row['status'], 'open');
expect('row mollie id', $row['mollie_payment_id'], 'tr_test1');
expect('row dated', (bool) preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $row['created_at']), true);
expect('row reseller from user', (int) $row['reseller_id'], 7);
expect('row user', (int) $row['user_id'], 41);
expect('row metadata count', json_decode($row['metadata_json'], true)['count'] ?? null, 10);
expect('row not paid yet', $row['paid_at'], null);
expect('max untouched before paid', (int) user_row(41)['max_3wids'], 0);

// entered reseller code (user without one)
$start42 = threewordid_plan_start('3wid_2', 42, ['reseller_id' => 9]);
expect('entered reseller on row', (int) pay_row($start42['order_ref'])['reseller_id'], 9);
expect('2-plan amount', pay_row($start42['order_ref'])['amount'], '18.00');

// --- webhook: open, then paid, then the same paid again ---
expect('webhook open', payments_handle_webhook('tr_test1'), true);
expect('open: max untouched', (int) user_row(41)['max_3wids'], 0);
$mollie_status['tr_test1'] = 'paid';
$before = time();
payments_handle_webhook('tr_test1');
$row = pay_row($start['order_ref']);
$user = user_row(41);
expect('paid status', $row['status'], 'paid');
expect('paid_at set', $row['paid_at'] !== null, true);
expect('period_start = paid_at', $row['period_start'], $row['paid_at']);
expect('period_end one year', $row['period_end'], date('Y-m-d H:i:s', strtotime('+1 year', strtotime($row['paid_at']))));
expect('paid_at is now', abs(strtotime($row['paid_at']) - $before) < 5, true);
expect('max_3wids for 10 3WordIDs', (int) $user['max_3wids'], 9);
expect('allowed = max_3wids + 1 = 10', (int) $user['max_3wids'] + 1, 10);
expect('user paid_until', $user['paid_until'], $row['period_end']);
$ev = $pdo->query("SELECT status_seen, processed_at FROM payment_events WHERE mollie_payment_id = 'tr_test1' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
expect('events logged', array_column($ev, 'status_seen'), ['open', 'paid']);
expect('paid event processed', $ev[1]['processed_at'] !== null, true);

// duplicate webhook + return page sync: nothing runs again
$pdo->exec('UPDATE google_users SET max_3wids = 55 WHERE id = 41');
payments_handle_webhook('tr_test1');
payments_sync_ref($start['order_ref']);
expect('idempotent: max not set again', (int) user_row(41)['max_3wids'], 55);
expect('idempotent: same paid_at', pay_row($start['order_ref'])['paid_at'], $row['paid_at']);
expect('idempotent: one paid event', (int) $pdo->query("SELECT COUNT(*) FROM payment_events WHERE mollie_payment_id = 'tr_test1' AND status_seen = 'paid'")->fetchColumn(), 1);

// a JSON edit after payment does not change what was bought
$pdo->exec("UPDATE payments SET status = 'open', paid_at = NULL WHERE order_ref = '" . $start42['order_ref'] . "'");
$mollie_status['tr_test2'] = 'paid';
payments_sync_ref($start42['order_ref']); // return page path; plan 3wid_2 bought for 2
expect('return sync paid', pay_row($start42['order_ref'])['status'], 'paid');
expect('2 3WordIDs -> max_3wids 1', (int) user_row(42)['max_3wids'], 1);

// failed / canceled: no change
$s43 = threewordid_plan_start('3wid_20', 43);
$mollie_status['tr_test3'] = 'canceled';
payments_handle_webhook('tr_test3');
expect('canceled status', pay_row($s43['order_ref'])['status'], 'canceled');
expect('canceled: max untouched', (int) user_row(43)['max_3wids'], 4);

// paid_until column missing (SQL not run yet): max_3wids still set, nothing crashes
$GLOBALS['_threewordid_paid_until_ready'] = false;
$s43b = threewordid_plan_start('3wid_3', 43);
$mollie_status['tr_test4'] = 'paid';
payments_handle_webhook('tr_test4');
expect('no column: paid', pay_row($s43b['order_ref'])['status'], 'paid');
expect('no column: max_3wids', (int) user_row(43)['max_3wids'], 2);
expect('no column: paid_until untouched', user_row(43)['paid_until'], null);
expect('no column: period_end on payment', pay_row($s43b['order_ref'])['period_end'] !== null, true);
unset($GLOBALS['_threewordid_paid_until_ready']);

// --- Bumperchat plate payment still works as before ---
$plate = payments_start(BILLING_PRODUCT_PLATE, 42, ['subject' => 'vlj 86 p', 'return_path' => '/bumperchat/pay_return.php']);
expect('plate start ok', $plate['ok'] ?? false, true);
$prow = pay_row($plate['order_ref']);
expect('plate amount from config', $prow['amount'], '7.95');
expect('plate product', $prow['product_key'], 'bumperchat_plate');
expect('plate description', $mollie_sent['tr_test5']['description'], 'Bumperchat vlj 86 p — 1 year');
expect('plate redirect', $mollie_sent['tr_test5']['redirectUrl'], 'https://www.3wordid.com/bumperchat/pay_return.php?ref=' . $plate['order_ref']);
expect('plate metadata unchanged', array_keys($mollie_sent['tr_test5']['metadata']), ['order_ref', 'product', 'wid_id', 'subject', 'user_id']);
$mollie_status['tr_test5'] = 'paid';
payments_handle_webhook('tr_test5');
$prow = pay_row($plate['order_ref']);
expect('plate paid', $prow['status'], 'paid');
expect('plate period one year', $prow['period_end'], date('Y-m-d H:i:s', strtotime('+1 year', strtotime($prow['paid_at']))));
expect('plate does not touch max_3wids', (int) user_row(42)['max_3wids'], 1);

// --- payment history (newest first, only own rows) ---
$hist = threewordid_payment_history(42);
expect('history rows for user 42', count($hist), 2);
expect('history has dates', $hist[0]['created_at'] !== null, true);
expect('history other user', count(threewordid_payment_history(41)), 1);

if ($fail) {
    echo "$fail check(s) failed\n";
    exit(1);
}
echo "OK: 3WordID plans, payments log and fulfillment\n";
