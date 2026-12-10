<?php
// Bumperchat claim flow, step 3: sign up for the plate chosen in claim.php, one of three ways:
//   - Continue with Google (the external providers of the login page),
//   - email + password,
//   - password only (?mode=password): no email address; the plate is the login.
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
$email_value = (string) ($_POST['email'] ?? '');
if ($email_value === '' && function_exists('get_session_email')) {
    $email_value = (string) (get_session_email() ?? '');
}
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

// Password only: no email address (the plate is the login). Default is email + password.
$no_email = (string) ($_POST['mode'] ?? $_GET['mode'] ?? '') === 'password';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$user) {
    $email_value = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } elseif (botcheck_failed('bumperchat_register') !== '') {
        $error = 'bot.rejected';
    } else {
        // One password field only (no confirmation field on this screen).
        $result = $no_email
            ? email_auth_register_no_email($conn, $password)
            : email_auth_register($conn, $email_value, $password, $password);
        if ($result['user_id'] > 0) {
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
    <link rel="stylesheet" href="../css/bumperchat.css?v=13">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>

    <main class="bc-wrap bc-wrap-narrow">
        <?php if ($error !== ''): ?>
            <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
        <?php endif; ?>

        <?php if (!$user && !$exists): ?>
        <?php foreach ($providers as $prov): ?>
        <a class="btn bc-google bc-full bc-login-provider" href="<?php echo bc_e($prov['url']); ?>">
            <?php echo $prov['icon']; ?><span><?php echo t($prov['label']); ?></span>
        </a>
        <?php endforeach; ?>
        <form class="bc-card" method="post" action="claim_register.php<?php echo $no_email ? '?mode=password' : ''; ?>" id="register" autocomplete="off">
            <label class="bc-label" for="reg_password"><?php echo t('login.password'); ?></label>
            <input id="reg_password" name="password" class="bc-input" type="password" required minlength="<?php echo (int) EMAIL_PW_MIN; ?>" autocomplete="new-password"<?php echo $no_email ? ' autofocus' : ''; ?>>
            <?php if ($no_email): ?>
            <p class="bc-meta"><?php echo t('bc.no_email_note'); ?></p>
            <?php else: ?>
            <label class="bc-label" for="reg_email"><?php echo t('login.email'); ?></label>
            <input id="reg_email" name="email" class="bc-input" type="email" required maxlength="255" autocomplete="email" value="<?php echo bc_e($email_value); ?>">
            <?php endif; ?>
            <?php echo botcheck_fields('bumperchat_register'); ?>
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('bc.next'); ?></button>
        </form>
        <p class="bc-back"><?php if ($no_email): ?><a href="claim_register.php"><?php echo t('bc.use_email'); ?></a><?php else: ?><a href="claim_register.php?mode=password"><?php echo t('bc.no_email_link'); ?></a><?php endif; ?></p>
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
