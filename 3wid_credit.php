<?php

  require_once 'php/functions.php';
  require_once 'login/config.php';
  
  error_log('credit page');
   
  $data = current_user_from_session($conn);
if ($data == NULL) {
    header('Location: login/options.php?message=' . rawurlencode(t_plain('common.login_required')));
    exit;
}

// 3WordID plans (php/payments/3wordid_plans.json), paid with iDEAL via Mollie.
// Only the plan id comes from the form; count and price are looked up on the server.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$plans = threewordid_plans_load();
$pay_ready = payments_schema_ready() && payments_configured();
$pay_error = '';
$selected_plan = (string) ($_POST['plan_id'] ?? '');
$reseller_code = reseller_remembered_code();
$reseller_unknown = false;
$user_reseller_id = reseller_user_reseller_id((int) $data['id']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['plan_id'])) {
    $posted_code = (string) ($_POST['reseller_code'] ?? '');
    if ($posted_code !== '') {
        $reseller_code = reseller_normalize_code($posted_code) ?: strtoupper(trim($posted_code));
    }
    if (!hash_equals((string) $_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
        $pay_error = 'common.session_expired';
    } elseif (!$pay_ready) {
        $pay_error = 'credit.pay_not_configured';
    } elseif (!threewordid_plan_find($selected_plan, $plans)) {
        $pay_error = 'credit.pay_choose';
    } else {
        $applied = reseller_apply_to_user((int) $data['id'], $posted_code !== '' ? $posted_code : $reseller_code);
        $reseller_unknown = !empty($applied['unknown']);
        $started = threewordid_plan_start($selected_plan, (int) $data['id'], [
            'plans' => $plans,
            'reseller_id' => $applied['id'] ?? $user_reseller_id,
        ]);
        if (!empty($started['ok']) && !empty($started['checkout_url'])) {
            header('Location: ' . $started['checkout_url']);
            exit;
        }
        $pay_error = in_array($started['error'] ?? '', ['not_configured', 'public_url', 'schema'], true)
            ? 'credit.pay_not_configured'
            : 'credit.pay_failed';
    }
}
if ($selected_plan === '' && $plans) {
    $selected_plan = $plans[0]['id'];
}
$pay_history = threewordid_payment_history((int) $data['id']);
$allowed_now = (int) ($data['max_3wids'] ?? 0) + 1;
$paid_until_now = !empty($data['paid_until']) ? substr((string) $data['paid_until'], 0, 10) : '';
function credit_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
?>  
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <meta charset="UTF-8"> 
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo t('credit.title'); ?></title>
    <link rel="icon" type="image/x-icon" href="img/favicon.ico">
    <link rel="stylesheet" href="css/styles_2.css">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
		/* Center all main content sections */
main {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}

.logo, #bankdata, .search-container-mid {
  max-width: 600px; /* Adjust as needed */
  width: 100%;
  margin: 0 auto; /* Centers the block horizontally */
  padding: 20px;
}

/* 3WordID plans (iDEAL) and payment history */
.wid-pay, .wid-history { max-width: 600px; width: 100%; margin: 0 auto; padding: 20px; box-sizing: border-box; text-align: left; }
.wid-pay h2, .wid-history h2 { font-size: 1.2em; margin: 0 0 6px; text-align: center; }
.wid-pay-now { text-align: center; margin: 0 0 14px; color: #444; }
.wid-plans { display: grid; gap: 10px; margin: 0 0 14px; }
.wid-plan { display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: 4px 12px; padding: 12px 14px; border: 1px solid #d6d6d6; border-radius: 10px; background: #fff; cursor: pointer; }
.wid-plan:has(input:checked) { border-color: #0f1c3f; box-shadow: 0 0 0 1px #0f1c3f; }
.wid-plan input { margin: 0; grid-row: span 2; }
.wid-plan-count { font-weight: 700; }
.wid-plan-price { font-weight: 700; white-space: nowrap; text-align: right; }
.wid-plan-desc { grid-column: 2 / 4; color: #555; font-size: 0.92em; }
.wid-pay-btn { display: block; width: 100%; padding: 12px; border: 0; border-radius: 8px; background: #0f1c3f; color: #fff; font-size: 1em; font-weight: 700; cursor: pointer; margin-top: 12px; }
.wid-pay-note, .wid-pay-error { margin: 10px 0 0; padding: 10px 12px; border-radius: 8px; background: #f4f1ea; font-size: 0.95em; }
.wid-pay-error { background: #fdecec; color: #9b1c1c; }
.wid-pay .reseller-opt { margin-top: 10px; font-size: 0.95em; }
.wid-pay .reseller-opt input { display: block; margin-top: 4px; padding: 8px; border: 1px solid #ccc; border-radius: 6px; width: 100%; max-width: 240px; box-sizing: border-box; }
.wid-pay .reseller-opt .bc-meta, .wid-pay .reseller-note { margin: 4px 0 0; font-size: 0.9em; color: #666; }
.wid-history-scroll { overflow-x: auto; }
.wid-history table { width: 100%; border-collapse: collapse; font-size: 0.9em; }
.wid-history th, .wid-history td { padding: 6px 8px; border-bottom: 1px solid #e3e3e3; text-align: left; white-space: nowrap; }
.wid-history td.wid-st-paid { color: #16794a; font-weight: 600; }
.wid-history-none { text-align: center; color: #666; }
@media (max-width: 520px) {
  .wid-pay, .wid-history { padding: 16px 12px; }
  /* history: one small card per payment instead of a wide table */
  .wid-history thead { display: none; }
  .wid-history tr { display: grid; grid-template-columns: 1fr auto; gap: 2px 10px; padding: 8px 0; border-bottom: 1px solid #e3e3e3; }
  .wid-history td { border: 0; padding: 0; white-space: normal; }
  .wid-history td:nth-child(1) { order: 1; color: #666; }
  .wid-history td:nth-child(4) { order: 2; text-align: right; }
  .wid-history td:nth-child(2) { order: 3; font-weight: 600; }
  .wid-history td:nth-child(3) { order: 4; text-align: right; }
  .wid-history td:nth-child(5) { order: 5; grid-column: 1 / 3; color: #666; }
  .wid-history td:nth-child(5)::before { content: attr(data-label) ": "; }
  .wid-history td.wid-no-valid { display: none; }
}

/* Optional: Style for PayPal button container */
#paypal-button-container-P-1FG26942UU083052AM56O4OA {
  display: inline-block; /* Ensures the PayPal button is centered */
}
</style>
</head>
<body>
    <header>
        <div class="top-right" id="userPortrait">
            <?php echo lang_switcher(); ?>
            <a href="#" class="login-icon" title="<?php echo t('credit.account_title'); ?>">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-label="<?php echo t('icon.login'); ?>">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                    <circle cx="12" cy="7" r="4"></circle>
                </svg>
            </a>
            <img id="userPortrait" style="display:none;" alt="<?php echo t('icon.portrait'); ?>">
        </div>
    </header>
   <main>
  <div class="logo">
    <a href='<?php echo $main_url;?>'><img width="100" src="img/3wid_big.png" alt="<?php echo t('icon.logo'); ?>"></a><br>
  </div>

  <div id='bankdata'>
	<?php 
	if($data != NULL) {
	?>	 
    <strong><?php echo t('credit.current', ['amount' => $data["credit"]]); ?></strong><br><br>
    <?php
	}
	?>
    <?php echo t_raw('credit.p1'); ?><br><br>
    <?php echo t_raw('credit.p2'); ?><br><br>
    <?php echo t_raw('credit.p3'); ?><br><br>
    <?php echo t_raw('credit.p4'); ?>
  </div>

  <section class="wid-pay" id="plans">
    <h2><?php echo t('credit.plans_h'); ?></h2>
    <p class="wid-pay-now"><?php echo t('credit.limit_now', ['n' => $allowed_now]); ?><?php if ($paid_until_now !== '') { echo ' · ' . t('credit.paid_until', ['date' => credit_e($paid_until_now)]); } ?></p>
    <?php if ($pay_error !== '') { ?>
    <p class="wid-pay-error" role="alert"><?php echo t($pay_error); ?></p>
    <?php } ?>
    <?php if (!$plans) { ?>
    <p class="wid-pay-note"><?php echo t('credit.no_plans'); ?></p>
    <?php } else { ?>
    <form method="post" action="3wid_credit.php#plans">
      <input type="hidden" name="csrf_token" value="<?php echo credit_e($_SESSION['csrf_token']); ?>">
      <div class="wid-plans" role="radiogroup" aria-label="<?php echo t('credit.plans_h'); ?>">
        <?php foreach ($plans as $plan) {
            $n = (int) $plan['count'];
            $desc = threewordid_plan_description($plan);
        ?>
        <label class="wid-plan">
          <input type="radio" name="plan_id" value="<?php echo credit_e($plan['id']); ?>"<?php echo $plan['id'] === $selected_plan ? ' checked' : ''; ?> required>
          <span class="wid-plan-count"><?php echo $n === 1 ? t('credit.plan_count_one') : t('credit.plan_count', ['n' => $n]); ?></span>
          <span class="wid-plan-price"><?php echo t('credit.per_year', ['price' => threewordid_price($plan['cost'], $plan['currency'])]); ?></span>
          <?php if ($desc !== '') { ?><span class="wid-plan-desc"><?php echo credit_e($desc); ?></span><?php } ?>
        </label>
        <?php } ?>
      </div>
      <?php
      if (!$user_reseller_id) {
          echo reseller_field_html(['code' => $reseller_code, 'unknown' => $reseller_unknown, 'id' => 'credit_reseller', 'class' => 'reseller-opt']);
      }
      ?>
      <?php if ($pay_ready) { ?>
      <button type="submit" class="wid-pay-btn"><?php echo t('credit.pay_submit'); ?></button>
      <?php if (payments_is_test_mode()) { ?><p class="wid-pay-note"><?php echo t('credit.pay_testmode'); ?></p><?php } ?>
      <?php } else { ?>
      <p class="wid-pay-note" role="status"><?php echo t('credit.pay_not_configured'); ?></p>
      <?php } ?>
    </form>
    <?php } ?>
  </section>

  <div class="search-container-mid">
    <br>
    PayPal<br><br>
    <div id="paypal-button-container-P-1FG26942UU083052AM56O4OA"></div><br><br>
    <?php echo t_raw('credit.paypal'); ?><br>
 
    <br>
    QR Code<br><br>
    <img size="200" src="rabo_qr__jun_21_2025.png">
    <?php echo t_raw('credit.qr'); ?>
    
  </div>

  <section class="wid-history" id="history">
    <h2><?php echo t('credit.history_h'); ?></h2>
    <?php if (!$pay_history) { ?>
    <p class="wid-history-none"><?php echo t('credit.history_none'); ?></p>
    <?php } else { ?>
    <div class="wid-history-scroll">
    <table>
      <thead><tr>
        <th><?php echo t('credit.h_date'); ?></th>
        <th><?php echo t('credit.h_plan'); ?></th>
        <th><?php echo t('credit.h_amount'); ?></th>
        <th><?php echo t('credit.h_status'); ?></th>
        <th><?php echo t('credit.h_valid'); ?></th>
      </tr></thead>
      <tbody>
      <?php foreach ($pay_history as $p) {
          $st = (string) $p['status'];
          $st_key = in_array($st, ['paid', 'open', 'pending', 'failed', 'canceled', 'expired'], true) ? 'credit.st_' . $st : '';
          $what = (string) ($p['subject'] ?? '');
          if ((string) $p['product_key'] !== THREEWORDID_PLAN_PRODUCT) {
              $what = trim('Bumperchat ' . $what);
          } elseif (($pc = threewordid_payment_count($p)) > 0) {
              $what = $pc === 1 ? t_plain('credit.plan_count_one') : t_plain('credit.plan_count', ['n' => $pc]);
          }
      ?>
        <tr>
          <td><?php echo credit_e(substr((string) ($p['paid_at'] ?: $p['created_at']), 0, 10)); ?></td>
          <td><?php echo credit_e($what); ?></td>
          <td><?php echo credit_e(threewordid_price((string) $p['amount'], (string) $p['currency'])); ?></td>
          <td class="wid-st-<?php echo credit_e($st); ?>"><?php echo $st_key !== '' ? t($st_key) : credit_e($st); ?></td>
          <?php $valid = $st === 'paid' && !empty($p['period_end']) ? substr((string) $p['period_end'], 0, 10) : ''; ?>
          <td data-label="<?php echo t('credit.h_valid'); ?>"<?php echo $valid === '' ? ' class="wid-no-valid"' : ''; ?>><?php echo $valid !== '' ? credit_e($valid) : '–'; ?></td>
        </tr>
      <?php } ?>
      </tbody>
    </table>
    </div>
    <?php } ?>
  </section>
</main>
    <?php echo $footer; ?>
</body>
<script src="js/3wid_add.js"></script>
<script>
    function handleGoogleLogin() {
        let userImageURL = 'path/to/user/image.jpg';
        if (userImageURL) {
            document.getElementById('userPortrait').src = userImageURL;
            document.getElementById('userPortrait').style.display = 'block';
        }
    }

    document.querySelector('.login-icon').addEventListener('click', function(e) {
        e.preventDefault();
        handleGoogleLogin();
        setTimeout(() => {
            window.location.href = '/login/options.php';
        }, 1000);
    });
</script>

<script src="https://www.paypal.com/sdk/js?client-id=Ac5eOpu4IFKpLujHDgAbDZVcvZyeVa42fs-5B3I6oiviSrJHwPJmMIPK0qKvYOUTGD7500l8ZsbKJoTq&vault=true&intent=subscription" data-sdk-integration-source="button-factory"></script>
<script>
  paypal.Buttons({
      style: {
          shape: 'rect',
          color: 'gold',
          layout: 'vertical',
          label: 'subscribe'
      },
      createSubscription: function(data, actions) {
        return actions.subscription.create({
          /* Creates the subscription */
          plan_id: 'P-1FG26942UU083052AM56O4OA'
        });
      },
      onApprove: function(data, actions) {
		  
        alert(<?php echo json_encode(t_plain('credit.thanks')); ?>); // You can add optional success message for the subscriber here
      }
  }).render('#paypal-button-container-P-1FG26942UU083052AM56O4OA'); // Renders the PayPal button
</script>
</html>
