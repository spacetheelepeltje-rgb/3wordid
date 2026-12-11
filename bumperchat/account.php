<?php
// Bumperchat settings (gear icon in My chats): own plate, name, email, phone (stored encrypted),
// "Hide car types", and the subscription of each plate with the iDEAL button. Stays inside /bumperchat/.

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/plate_billing.php';
require_once __DIR__ . '/../php/chat.php';
require_once __DIR__ . '/../php/email_auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/** "11 jan 2027" in the page language. */
function bc_set_date(?int $ts): string
{
    if ($ts === null) {
        return '';
    }
    $months = explode(',', t_plain('bc.set_months'));
    $m = (int) date('n', $ts) - 1;
    return date('j', $ts) . ' ' . ($months[$m] ?? date('M', $ts)) . ' ' . date('Y', $ts);
}

/** Save the name in google_users.first_name (the name shown next to the plate in My chats). */
function bc_set_save_name($conn, int $user_id, string $name): bool
{
    try {
        $stmt = $conn->prepare('UPDATE google_users SET first_name = ? WHERE id = ?');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('si', $name, $user_id);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool) $ok;
    } catch (Throwable $e) {
        error_log('bumperchat account: name save failed');
        return false;
    }
}

$user = current_user_from_session($conn);
if (!$user) {
    header('Location: login.php?next=account.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$notice = '';
$stored_email = email_store_plain($user);
$email_value = $stored_email;
if ($email_value === '' && function_exists('get_session_email')) {
    $email_value = (string) (get_session_email() ?? '');
}
$name_value = trim((string) ($user['first_name'] ?? ''));
$phone_value = phone_store_plain($user);
$consent_value = (int) ($user['notify_sms_consent'] ?? 0) === 1;
$hide_cars = car_types_hidden($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uid = (int) $user['id'];
    $name_new = email_auth_clean_name((string) ($_POST['name'] ?? ''));
    $email_new = strtolower(trim((string) ($_POST['email'] ?? '')));
    $phone_new = (string) ($_POST['notify_phone'] ?? '');
    $hide_new = !empty($_POST['hide_car_types']);
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } else {
        if ($name_new !== $name_value && !bc_set_save_name($conn, $uid, $name_new)) {
            $error = 'pii.save_failed';
        }
        car_types_hidden_save($conn, $uid, $hide_new);
        // Email: optional; an empty field or the same address changes nothing
        if ($error === '' && $email_new !== '' && $email_new !== strtolower($stored_email)) {
            $saved = email_store_save($conn, $uid, $email_new);
            if (!$saved['ok']) {
                $error = $saved['error'] !== '' ? $saved['error'] : 'pii.save_failed';
            } else {
                set_session_email($saved['plain']);
            }
        }
        // Phone (+ SMS consent): same rules as the claim form; only written when it changed
        if ($error === '') {
            $notify = function_exists('notify_read_claim_post') ? notify_read_claim_post($_POST) : ['ok' => true, 'phone' => null, 'consent' => false, 'error' => ''];
            if (!$notify['ok']) {
                $error = $notify['error'];
            } elseif ((string) ($notify['phone'] ?? '') !== $phone_value || !empty($notify['consent']) !== $consent_value) {
                $ps = user_phone_store_save($conn, $uid, $notify['phone'], !empty($notify['consent']));
                if (!$ps['ok']) {
                    $error = $ps['error'] !== '' ? $ps['error'] : 'pii.save_failed';
                }
            }
        }
        if ($error === '') {
            $notice = 'bc.set_saved';
        }
    }
    $user = current_user_from_session($conn) ?: $user;
    $stored_email = email_store_plain($user);
    if ($error === '') {
        $name_value = trim((string) ($user['first_name'] ?? ''));
        $email_value = $stored_email !== '' ? $stored_email : $email_value;
        $phone_value = phone_store_plain($user);
        $consent_value = (int) ($user['notify_sms_consent'] ?? 0) === 1;
    } else {
        // keep what was typed
        $name_value = $name_new;
        $email_value = $email_new;
        $phone_value = $phone_new;
        $consent_value = !empty($_POST['notify_sms_consent']);
    }
    $hide_cars = car_types_hidden($user);
}

$keys_ok = pii_email_keys_ready();

// Own plates: number-plate face (+ own car), and the subscription of each billed plate
$plates = [];
$billed = [];
foreach ((array) db_3wordid_list((int) $user['id']) as $r) {
    $words = (string) ($r['threeword'] ?? '');
    $face = '';
    $target = bumperchat_chat_target($words);
    if (!empty($target['ok']) && preg_match('/[0-9]/', $words)) {
        $code = (string) $target['country'] !== '' ? (string) $target['country'] : bumperchat_remembered_country();
        $c = bumperchat_country($code);
        if ($c && empty($c['regions'])) {
            $face = bumperchat_plate_face_html($c, ['value' => $target['plate'] !== '' ? $target['plate'] : $target['display'], 'readonly' => true]);
        }
    }
    $full = db_3wordid_get((int) $r['id']);
    $car = (!$hide_cars && is_array($full)) ? car_summary($full) : '';
    $plates[] = ['words' => $words, 'face' => $face, 'car' => $car];
    $state = plate_access_state($r);
    if ($state !== 'unbilled') {
        $billed[] = ['words' => $words, 'state' => $state, 'until' => plate_access_until($r)];
    }
}
$many = count($plates) > 1;
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('bc.settings'); ?> – Bumperchat</title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <?php echo lang_head_tags(); ?>
    <link rel="stylesheet" href="<?php echo chat_asset('../css/chat.css'); ?>">
    <link rel="stylesheet" href="../css/bumperchat.css?v=21">
</head>
<body class="chat-body bc-lm bc-settings">
<?php
  echo chat_topbar(array(
      'back' => array('list_messages.php', t('bch.back_chats'), t('bch.back_chats')),
      'name' => t('bc.settings'),
  ));
?>
<div class="chat-app">
    <main class="chat-scroll bc-set">
        <?php if ($error !== ''): ?>
            <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
        <?php elseif ($notice !== ''): ?>
            <div class="bc-flash is-ok" role="status"><?php echo t($notice); ?></div>
        <?php endif; ?>

        <?php if ($plates): ?>
        <div class="bc-card bc-set-plate">
            <?php foreach ($plates as $p): ?>
            <div class="bc-set-plate-one">
                <?php echo $p['face'] !== '' ? $p['face'] : '<span class="bc-set-words">' . bc_e(bumperchat_plate_label($p['words'])) . '</span>'; ?>
                <?php if ($p['car'] !== ''): ?><span class="bc-set-car"><?php echo car_icon(14); ?><?php echo bc_e($p['car']); ?></span><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <form class="bc-card" method="post" action="account.php" autocomplete="on">
            <h2><?php echo t('bc.my_details'); ?></h2>
            <label class="bc-label" for="acct_name"><?php echo t('bc.set_name'); ?></label>
            <input id="acct_name" name="name" class="bc-input" type="text" maxlength="50" autocomplete="given-name" value="<?php echo bc_e($name_value); ?>">
            <label class="bc-label" for="acct_email"><?php echo t('ue.email_label'); ?> <span class="bc-optional"><?php echo t('add.optional'); ?></span></label>
            <input id="acct_email" name="email" class="bc-input" type="email" maxlength="255" autocomplete="email" value="<?php echo bc_e($email_value); ?>"<?php echo $keys_ok ? '' : ' readonly'; ?>>
            <label class="bc-label" for="notify_phone"><?php echo t('bc.set_phone'); ?> <span class="bc-optional"><?php echo t('add.optional'); ?></span></label>
            <input id="notify_phone" name="notify_phone" class="bc-input" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="<?php echo bc_e(t_plain('bc.phone_ph')); ?>" value="<?php echo bc_e($phone_value); ?>">
            <label class="bc-check-row" id="acctConsent"<?php echo $phone_value === '' && !$consent_value ? ' hidden' : ''; ?>>
                <input type="checkbox" name="notify_sms_consent" value="1"<?php echo $consent_value ? ' checked' : ''; ?>>
                <span><?php echo t('acct.sms_consent'); ?></span>
            </label>
            <label class="bc-set-toggle">
                <input type="checkbox" name="hide_car_types" value="1"<?php echo $hide_cars ? ' checked' : ''; ?>>
                <span><?php echo t('bc.hide_car_types'); ?></span>
            </label>
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('acct.save'); ?></button>
        </form>

        <?php if ($billed): ?>
        <section class="bc-card">
            <h2><?php echo t('bc.subscription'); ?></h2>
            <?php foreach ($billed as $b): ?>
            <div class="bc-set-sub">
                <div class="bc-set-row">
                    <?php if ($many): ?><span class="bc-set-sub-plate"><?php echo bc_e(bumperchat_plate_label($b['words'])); ?></span><?php endif; ?>
                    <?php if ($b['state'] === 'trial'): ?><span class="bc-lm-pill is-trial"><?php echo t('bc.set_trial'); ?></span>
                    <?php elseif ($b['state'] === 'paid'): ?><span class="bc-lm-pill"><?php echo t('bc.set_paid'); ?></span>
                    <?php else: ?><span class="bc-lm-pill is-due"><?php echo t('bc.expired_h'); ?></span><?php endif; ?>
                </div>
                <?php if ($b['until'] !== null): ?><p class="bc-set-date"><?php echo t_raw('bc.set_expires', ['date' => bc_set_date($b['until'])]); ?></p><?php endif; ?>
                <?php if ($b['state'] !== 'paid'): ?><a class="btn bc-full bc-set-pay" href="<?php echo bc_e(plate_pay_url($b['words'])); ?>"><?php echo t('bc.set_pay'); ?></a><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
    </main>
</div>
<script>
    // The SMS consent box appears once a phone number is typed
    (function () {
        var phone = document.getElementById('notify_phone');
        var row = document.getElementById('acctConsent');
        if (!phone || !row) return;
        phone.addEventListener('input', function () {
            if ((phone.value || '').trim() !== '') row.hidden = false;
        });
    })();
</script>
</body>
</html>
