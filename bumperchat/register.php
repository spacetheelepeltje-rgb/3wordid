<?php
// Bumperchat "Create account": email + password, reached from the "Create account" choice on
// the Bumperchat login. No plate is claimed here (claiming stays on the claim path).
// The account is switched on automatically (no verification email, so no SMTP needed) and is
// recorded as created on Bumperchat, so it lands on the Bumperchat chats, also at later logins.
// "Continue with Google" uses the same Google login as the login page (a new Google account
// through Bumperchat is a Bumperchat account too).

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/email_auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$user = current_user_from_session($conn);
if ($user) {
    bumperchat_after_login_redirect($user, 'list_messages.php', false, '');
}

$error = '';
$email_value = strtolower(trim((string) ($_POST['email'] ?? $_GET['email'] ?? '')));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = (string) ($_POST['password'] ?? '');
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } elseif (botcheck_failed('bumperchat_register') !== '') {
        $error = 'bot.rejected';
    } else {
        // One password field only, as on claim_register.php and reply_register.php.
        $result = email_auth_register($conn, $email_value, $password, $password);
        if ($result['user_id'] > 0) {
            $new_id = (int) $result['user_id'];
            bumperchat_activate_user($conn, $new_id);
            bumperchat_remember_signup_source($conn, $new_id, 'bumperchat');
            establish_user_session($conn, $new_id, $email_value);
            bumperchat_claim_state_clear();
            bumperchat_mark_session('');
            header('Location: list_messages.php', true, 303);
            exit;
        }
        $error = $result['error'] !== '' ? $result['error'] : 'reg.failed';
    }
}
$providers = bumperchat_external_login_providers('');
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('reg.h1'); ?> · Bumperchat.com</title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/newstyle.css">
    <link rel="stylesheet" href="../css/bumperchat.css?v=14">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>

    <main class="bc-wrap bc-wrap-narrow">
        <?php if ($error !== ''): ?>
            <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
        <?php endif; ?>

        <form class="bc-card" method="post" action="register.php" id="register" autocomplete="on">
            <label class="bc-label" for="reg_email"><?php echo t('login.email'); ?></label>
            <input id="reg_email" name="email" class="bc-input" type="email" required maxlength="255" autocomplete="email" value="<?php echo bc_e($email_value); ?>" autofocus>
            <label class="bc-label" for="reg_password"><?php echo t('login.password'); ?></label>
            <input id="reg_password" name="password" class="bc-input" type="password" required minlength="<?php echo (int) EMAIL_PW_MIN; ?>" autocomplete="new-password">
            <?php echo botcheck_fields('bumperchat_register'); ?>
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('reg.submit'); ?></button>
        </form>
        <?php foreach ($providers as $prov): ?>
        <a class="btn bc-google bc-full bc-login-provider" href="<?php echo bc_e($prov['url']); ?>">
            <?php echo $prov['icon']; ?><span><?php echo t($prov['label']); ?></span>
        </a>
        <?php endforeach; ?>
        <p class="bc-back"><a href="login.php?both=1"><?php echo t('nav.login'); ?></a></p>
    </main>

    <footer class="site-footer">
        <span><?php echo bumperchat_footer_links(); ?></span>
        <?php echo site_copyright(); ?>
    </footer>
</body>
</html>
