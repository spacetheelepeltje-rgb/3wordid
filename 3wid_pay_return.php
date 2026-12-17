<?php
// 3WordID: back from Mollie iDEAL after paying for a plan (3wid_credit.php).
// The status is fetched from Mollie by id (here and in payments/webhook.php);
// the query string is never proof of payment. Applying a paid plan is idempotent.

require_once 'php/functions.php';
require_once 'login/config.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

$data = current_user_from_session($conn);
if ($data == NULL) {
    header('Location: login/options.php?message=' . rawurlencode(t_plain('common.login_required')));
    exit;
}

function ret_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$ref = (string) ($_GET['ref'] ?? '');
$row = preg_match('/^[a-f0-9]{24}$/', $ref) ? payments_sync_ref($ref) : null;
if ($row && ((int) ($row['user_id'] ?? 0) !== (int) $data['id'] || (string) $row['product_key'] !== THREEWORDID_PLAN_PRODUCT)) {
    $row = null;
}

$status = $row ? (string) $row['status'] : '';
$is_paid = $status === 'paid';
$count = $row ? threewordid_payment_count($row) : 0;
if ($is_paid) {
    $key = 'credit.return_paid';
} elseif (in_array($status, ['canceled', 'expired'], true)) {
    $key = 'credit.return_canceled';
} elseif ($status === 'failed') {
    $key = 'credit.return_failed';
} else {
    $key = 'credit.return_pending';
}
$until = $is_paid && !empty($row['period_end']) ? substr((string) $row['period_end'], 0, 10) : '';
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('credit.return_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link href="/css/3wid_list.css?v=5" rel="stylesheet">
    <style>
        .pay-ret { max-width: 560px; margin: 0 auto; padding: 22px; }
        .pay-ret h2 { margin: 0 0 8px; font-size: 20px; }
        .pay-ret p { margin: 0 0 10px; }
        .pay-ret.is-paid { border-left: 4px solid var(--ok); }
        .pay-ret .toolbar { margin: 16px 0 0; }
    </style>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="<?php echo $main_url; ?>" title="<?php echo t('nav.to_home'); ?>">
            <span class="brand-mark"><img width='35' src='img/3wid_big.png' alt=""></span>
            3WordID
        </a>
        <div class="header-actions">
            <?php echo lang_switcher(); ?>
        </div>
    </header>

    <main class="wrap">
        <div class="page-head"><div><h1><?php echo t('credit.return_title'); ?></h1></div></div>
        <section class="panel pay-ret<?php echo $is_paid ? ' is-paid' : ''; ?>" role="status">
            <h2><?php echo t($key); ?></h2>
            <?php if ($is_paid) { ?>
            <p><?php echo t('credit.return_paid_p', ['n' => $count]); ?></p>
            <?php if ($until !== '') { ?><p><?php echo t('credit.paid_until', ['date' => ret_e($until)]); ?></p><?php } ?>
            <?php } elseif ($status === 'open' || $status === 'pending' || !$row) { ?>
            <p><?php echo t('credit.return_pending_p'); ?></p>
            <?php } ?>
            <div class="toolbar">
                <a class="btn btn-primary" href="3wid_list.php"><?php echo t('credit.back_list'); ?></a>
                <?php if (!$is_paid) { ?>
                <a class="btn btn-ghost" href="3wid_credit.php#plans"><?php echo t('credit.back_plans'); ?></a>
                <?php } ?>
            </div>
        </section>
    </main>
    <?php echo $footer; ?>
</body>
</html>
