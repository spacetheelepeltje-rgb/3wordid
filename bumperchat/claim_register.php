<?php
// Bumperchat claim flow, step 3: sign up for the plate chosen in claim.php:
//   - Continue with Google (the external providers of the login page), "or",
//   - one form: password (twice, must match) and an optional email address.
//     No email: the plate + password is the login (the email column holds a noemail: placeholder).
// Also the second step of "Create account" in a visitor plate chat: the draft waiting in the
// outbox is sent from the new account right after the plate is claimed (bumperchat.php).
// No login form here: login stays in the top-right corner.
// A user who is already logged in is sent through to the claim (or chat) immediately.

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/email_auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

$user = current_user_from_session($conn);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$state = bumperchat_claim_state();
$country = bumperchat_country((string) ($state['country'] ?? ''));
$words = bumperchat_normalize_words((string) ($state['words'] ?? ''));
if (!$country || $words === '') {
    header('Location: claim.php');
    exit;
}

// Recheck that the words are still free (and still match the stored plate).
$recalc = bumperchat_plate_to_words($country, (string) ($state['plate'] ?? ''), (string) ($state['region'] ?? ''));
if ($recalc !== $words) {
    header('Location: claim.php');
    exit;
}

$error = '';
// Email is optional here: only what was typed is shown again after an error (no remembered email).
$email_value = (string) ($_POST['email'] ?? '');
$name_value = email_auth_clean_name((string) ($_POST['name'] ?? ''));
$phone_value = (string) ($_POST['notify_phone'] ?? '');
$consent_value = !empty($_POST['notify_sms_consent']);

$reseller_unknown = false;
$reseller_code = reseller_remembered_code();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted_code = (string) ($_POST['reseller_code'] ?? '');
    if ($posted_code !== '') {
        $reseller_code = reseller_normalize_code($posted_code);
        if ($reseller_code === '') {
            $reseller_code = strtoupper(trim($posted_code));
        }
    }
}

if ($user) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $applied = reseller_apply_to_user((int) $user['id'], (string) ($_POST['reseller_code'] ?? $reseller_code));
        $reseller_unknown = !empty($applied['unknown']);
    }
    bumperchat_try_claim_and_redirect($user, $words, $_POST);
    if (!empty($GLOBALS['error'])) {
        $error = (string) $GLOBALS['error'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$user) {
    $email_value = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['password2'] ?? '');
    // Email is optional: empty means a plate + password account (noemail: placeholder).
    $no_email = $email_value === '';
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } elseif (botcheck_failed('bumperchat_register') !== '') {
        $error = 'bot.rejected';
    } else {
        if ($password !== $confirm) {
            // The password is asked twice (also for a plate + password account).
            $result = ['user_id' => 0, 'error' => 'reg.mismatch'];
        } elseif ($no_email) {
            $result = email_auth_register_no_email($conn, $password);
        } else {
            $result = email_auth_register($conn, $email_value, $password, $confirm);
        }
        if ($result['user_id'] > 0) {
            // The optional name goes in first_name (Google accounts keep the name Google gave)
            email_auth_set_first_name($conn, (int) $result['user_id'], $name_value);
            // Registering a plate switches the account on (privacy consent), so the chat opens at once.
            bumperchat_activate_user($conn, (int) $result['user_id']);
            bumperchat_remember_signup_source($conn, (int) $result['user_id'], 'bumperchat');
            establish_user_session($conn, $result['user_id'], $no_email ? null : $email_value);
            bumperchat_mark_session($words);
            $user = current_user_from_session($conn);
            if ($user) {
                bumperchat_try_claim_and_redirect($user, $words, $_POST);
            }
        }
        if ($error === '') {
            $error = $result['error'] !== '' ? $result['error'] : (string) ($GLOBALS['error'] ?? '');
        }
    }
}

// "Continue with Google" (and later Apple / Facebook): back into this step after the login
$providers = bumperchat_external_login_providers('claim_register.php');

// Status recap (no new exists-check slot after a failed POST)
$status = db_3wordid_exists_status($words);
$exists = $status !== null;
$owned = false;
$owned_expired = false;
if ($exists && $user) {
    $own = db_3wordid_get_threeword($words);
    if (is_array($own) && (int) ($own['user_id'] ?? 0) === (int) $user['id']) {
        $owned = true;
        $owned_expired = plate_billing_requires_payment($own);
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('bc.reg_step_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/newstyle.css">
    <link rel="stylesheet" href="../css/bumperchat.css?v=16">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>

    <main class="bc-wrap bc-wrap-narrow">
        <?php if ($error !== ''): ?>
            <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
        <?php endif; ?>

        <?php if (!$user && !$exists): ?>
        <section class="bc-card bc-signup">
            <h1 class="bc-signup-title"><?php echo t('bc.signup_h'); ?></h1>
            <div class="bc-plate-row"><?php echo bumperchat_plate_face_html($country, [
                'value' => (string) ($state['plate'] ?? ''),
                'region' => (string) ($state['region'] ?? ''),
                'readonly' => true,
            ]); ?></div>
            <?php if ($providers): ?>
            <?php foreach ($providers as $prov): ?>
            <a class="bc-gsi" href="<?php echo bc_e($prov['url']); ?>">
                <?php echo $prov['icon']; ?><span><?php echo t($prov['label']); ?></span>
            </a>
            <?php endforeach; ?>
            <div class="bc-or bc-signup-or"><span><?php echo t('login.or'); ?></span></div>
            <?php endif; ?>
            <form method="post" action="claim_register.php" id="register" autocomplete="off">
                <label class="bc-label" for="reg_name"><?php echo t('bc.signup_name'); ?> <span class="bc-optional"><?php echo t('add.optional'); ?></span></label>
                <input id="reg_name" name="name" class="bc-input" type="text" maxlength="50" autocomplete="given-name" value="<?php echo bc_e($name_value); ?>">
                <label class="bc-label" for="reg_password"><?php echo t('bc.signup_password'); ?></label>
                <input id="reg_password" name="password" class="bc-input" type="password" required minlength="<?php echo (int) EMAIL_PW_MIN; ?>" autocomplete="new-password">
                <label class="bc-label" for="reg_password2"><?php echo t('bc.signup_password2'); ?></label>
                <input id="reg_password2" name="password2" class="bc-input" type="password" required minlength="<?php echo (int) EMAIL_PW_MIN; ?>" autocomplete="new-password">
                <label class="bc-label" for="reg_email"><?php echo t('bc.signup_email'); ?> <span class="bc-optional"><?php echo t('add.optional'); ?></span></label>
                <input id="reg_email" name="email" class="bc-input" type="email" maxlength="255" autocomplete="email" value="<?php echo bc_e($email_value); ?>">
                <?php echo botcheck_fields('bumperchat_register'); ?>
                <?php echo bumperchat_csrf_field(); ?>
                <button class="btn btn-primary bc-full" type="submit"><?php echo t('bc.register_reply'); ?></button>
            </form>
        </section>
        <?php if (in_array($error, ['reg.exists', 'reg.google'], true)): ?>
        <p class="bc-back"><a href="login.php?next=<?php echo rawurlencode('claim_register.php'); ?>"><?php echo t('nav.login'); ?></a></p>
        <?php endif; ?>
        <?php elseif ($user && !$exists): ?>
        <form class="bc-card" method="post" action="claim_register.php" id="claim" autocomplete="off">
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('bc.claim_now'); ?></button>
        </form>
        <?php elseif ($exists): ?>
        <div class="bc-card bc-status is-taken" role="status">
            <h2><?php echo t('bc.status_taken', ['words' => $words]); ?></h2>
            <?php echo bumperchat_taken_actions($words, ['logged_in' => (bool) $user]); ?>
        </div>
        <?php endif; ?>
    </main>

    <footer class="site-footer">
        <span><?php echo bumperchat_footer_links(); ?></span>
        <?php echo site_copyright(); ?>
    </footer>
</body>
</html>
