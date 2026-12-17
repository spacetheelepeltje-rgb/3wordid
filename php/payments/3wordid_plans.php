<?php
/**
 * 3WordID plans: the editable list in php/payments/3wordid_plans.json, the
 * Mollie payment for a plan, and what a paid plan does to the account.
 *
 * - The browser only sends a plan id. Count and price always come from the JSON
 *   on the server, and are copied onto the payment row (amount, subject,
 *   metadata_json) when the payment is created, so a later edit of the JSON
 *   never changes what an earlier payment granted.
 * - A paid plan sets google_users.max_3wids for the account so it may have
 *   exactly "count" 3WordIDs (the site allows max_3wids + 1, see 3wid_list.php,
 *   so max_3wids = count - 1), and sets google_users.paid_until to one year
 *   after the payment (only when that column exists, see
 *   sql/2026-12-17_3wordid_plans.sql). The payments row always gets paid_at,
 *   period_start and period_end.
 * - Every payment is a row in payments (product_key '3wordid_plan'); every
 *   status Mollie reports is a row in payment_events.
 */

require_once __DIR__ . '/orders.php';

const THREEWORDID_PLAN_PRODUCT = '3wordid_plan';

function threewordid_plans_path(): string
{
    return __DIR__ . '/3wordid_plans.json';
}

/**
 * Turn one JSON entry into a clean plan, or null when a field is missing or wrong.
 * @param mixed $p
 */
function threewordid_plan_normalize($p): ?array
{
    if (!is_array($p)) {
        return null;
    }
    $id = trim((string) ($p['id'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{1,24}$/', $id)) {
        return null;
    }
    $count = $p['count'] ?? null;
    if (is_string($count) && ctype_digit(trim($count))) {
        $count = (int) trim($count);
    }
    if (!is_int($count) || $count < 1 || $count > 1000) {
        return null;
    }
    $cost = $p['cost'] ?? null;
    if (is_int($cost) || is_float($cost)) {
        $cost = (string) $cost;
    }
    if (!is_string($cost)) {
        return null;
    }
    $cost = str_replace(',', '.', trim($cost));
    if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $cost) || (float) $cost <= 0) {
        return null;
    }
    $currency = strtoupper(trim((string) ($p['currency'] ?? 'EUR')));
    if (!preg_match('/^[A-Z]{3}$/', $currency)) {
        return null;
    }
    $desc = $p['description'] ?? '';
    if (is_array($desc)) {
        $clean = [];
        foreach ($desc as $lang => $text) {
            if (is_string($lang) && is_string($text) && trim($text) !== '') {
                $clean[strtolower($lang)] = trim($text);
            }
        }
        $desc = $clean;
    } elseif (is_string($desc)) {
        $desc = trim($desc);
    } else {
        $desc = '';
    }
    return [
        'id' => $id,
        'count' => $count,
        'cost' => number_format((float) $cost, 2, '.', ''),
        'currency' => $currency,
        'description' => $desc,
    ];
}

/** All valid plans from the JSON file (or from $json when given, for tests), in file order. */
function threewordid_plans_load(?string $json = null): array
{
    if ($json === null) {
        $path = threewordid_plans_path();
        $json = is_readable($path) ? (string) file_get_contents($path) : '';
    }
    $data = json_decode($json, true);
    if (is_array($data) && isset($data['plans']) && is_array($data['plans'])) {
        $data = $data['plans'];
    }
    if (!is_array($data) || !array_is_list($data)) {
        if ($json !== '') {
            error_log('3wordid_plans.json: not a list of plans');
        }
        return [];
    }
    $plans = [];
    foreach ($data as $i => $entry) {
        $plan = threewordid_plan_normalize($entry);
        if ($plan === null) {
            error_log('3wordid_plans.json: plan #' . ($i + 1) . ' skipped (missing or wrong field)');
            continue;
        }
        if (isset($plans[$plan['id']])) {
            error_log('3wordid_plans.json: duplicate id ' . $plan['id'] . ' skipped');
            continue;
        }
        $plans[$plan['id']] = $plan;
    }
    return array_values($plans);
}

function threewordid_plan_find(string $id, ?array $plans = null): ?array
{
    foreach ($plans ?? threewordid_plans_load() as $plan) {
        if ($plan['id'] === $id) {
            return $plan;
        }
    }
    return null;
}

function threewordid_plan_description(array $plan, ?string $lang = null): string
{
    $desc = $plan['description'] ?? '';
    if (is_array($desc)) {
        $lang = $lang ?: (function_exists('current_lang') ? current_lang() : 'en');
        return (string) ($desc[$lang] ?? $desc['en'] ?? (reset($desc) ?: ''));
    }
    return (string) $desc;
}

/** "10 3WordIDs" (stored as the payment subject, English, max 80 chars). */
function threewordid_plan_subject(array $plan): string
{
    $n = (int) $plan['count'];
    return $n . ($n === 1 ? ' 3WordID' : ' 3WordIDs');
}

/** google_users.max_3wids for a plan: the site allows max_3wids + 1 3WordIDs. */
function threewordid_plan_max_3wids(int $count): int
{
    return max(0, $count - 1);
}

/** Product array for payments_start(): price and period from the plan, never from the browser. */
function threewordid_plan_product(array $plan): array
{
    return [
        'key' => THREEWORDID_PLAN_PRODUCT,
        'name' => '3WordID.com',
        'amount' => payments_amount_value($plan['cost']),
        'currency' => $plan['currency'],
        'interval' => 'year',
        'interval_count' => 1,
        'method' => 'ideal',
        'renewal' => 'manual',
        'description' => '3WordID.com: {subject} — {period}',
    ];
}

/** "€ 10,00" (nl, fr, es) or "€10.00" (en). */
function threewordid_price(string $amount, string $currency = 'EUR', ?string $lang = null): string
{
    $lang = $lang ?: (function_exists('current_lang') ? current_lang() : 'en');
    $sym = $currency === 'EUR' ? '€' : $currency . ' ';
    if ($lang === 'en') {
        return $sym . number_format((float) $amount, 2, '.', ',');
    }
    return rtrim($sym) . ' ' . number_format((float) $amount, 2, ',', '.');
}

/**
 * Start the Mollie payment for plan $plan_id. Returns payments_start()'s result
 * (with 'error' => 'unknown_plan' for an id that is not in the JSON).
 */
function threewordid_plan_start(string $plan_id, int $user_id, array $opts = []): array
{
    $plan = threewordid_plan_find($plan_id, $opts['plans'] ?? null);
    if (!$plan) {
        return ['ok' => false, 'error' => 'unknown_plan'];
    }
    return payments_start(THREEWORDID_PLAN_PRODUCT, $user_id, [
        'product' => threewordid_plan_product($plan),
        'subject' => threewordid_plan_subject($plan),
        'return_path' => '/3wid_pay_return.php',
        'reseller_id' => $opts['reseller_id'] ?? null,
        'metadata' => [
            'plan_id' => $plan['id'],
            'count' => (int) $plan['count'],
        ],
    ]);
}

/** Does google_users have paid_until (sql/2026-12-17_3wordid_plans.sql)? */
function threewordid_paid_until_ready(): bool
{
    static $ok = null;
    if (array_key_exists('_threewordid_paid_until_ready', $GLOBALS)) {
        return (bool) $GLOBALS['_threewordid_paid_until_ready'];
    }
    if ($ok !== null) {
        return $ok;
    }
    $conn = get_db_conn();
    if (!$conn) {
        return false;
    }
    try {
        $r = @$conn->query("SHOW COLUMNS FROM google_users LIKE 'paid_until'");
        $ok = $r && $r->num_rows > 0;
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

/** The 3WordID count a payment row was bought for (from metadata_json, else the subject). */
function threewordid_payment_count(array $payment): int
{
    $meta = json_decode((string) ($payment['metadata_json'] ?? ''), true);
    if (is_array($meta) && isset($meta['count']) && (int) $meta['count'] > 0) {
        return (int) $meta['count'];
    }
    if (preg_match('/^(\d+)\s/', (string) ($payment['subject'] ?? ''), $m)) {
        return (int) $m[1];
    }
    return 0;
}

/**
 * Fulfiller (see payments_apply_mollie): runs once when a plan payment becomes
 * paid. Sets max_3wids and paid_until; returns the period end for the payments row.
 */
function threewordid_plan_fulfill(array $payment, array $product, string $now): string
{
    $end = payments_period_end($now, $product, strtotime($now) ?: null);
    $user_id = (int) ($payment['user_id'] ?? 0);
    $count = threewordid_payment_count($payment);
    if ($user_id <= 0 || $count <= 0) {
        error_log('threewordid_plan_fulfill: no user or count on payment ' . ($payment['order_ref'] ?? ''));
        return $end;
    }
    $max = threewordid_plan_max_3wids($count);
    $conn = get_db_conn();
    if (threewordid_paid_until_ready()) {
        $st = $conn->prepare('UPDATE google_users SET max_3wids = ?, paid_until = ? WHERE id = ?');
        if ($st) {
            $st->bind_param('isi', $max, $end, $user_id);
            $st->execute();
            $st->close();
        }
    } else {
        $st = $conn->prepare('UPDATE google_users SET max_3wids = ? WHERE id = ?');
        if ($st) {
            $st->bind_param('ii', $max, $user_id);
            $st->execute();
            $st->close();
        }
    }
    return $end;
}

payments_register_fulfiller(THREEWORDID_PLAN_PRODUCT, 'threewordid_plan_fulfill');

/** The account's payments, newest first (all products), for the history table. */
function threewordid_payment_history(int $user_id, int $limit = 20): array
{
    if ($user_id <= 0 || !payments_schema_ready()) {
        return [];
    }
    $conn = get_db_conn();
    $limit = max(1, min(100, $limit));
    $stmt = $conn->prepare(
        'SELECT order_ref, product_key, subject, amount, currency, status, created_at, paid_at, period_end, metadata_json
           FROM payments WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit
    );
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($res && ($row = $res->fetch_assoc())) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}
