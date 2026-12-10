<?php
// Visitor plate chat -> "Register for a reply": the short Bumperchat registration
// (password + email only, account switched on automatically, as in claim_register.php).
// The plate typed on the start page is the plate being messaged, NOT a plate to claim, so
// nothing is claimed here. After registration the kept message (outbox) is delivered and
// the visitor lands in that plate's chat. "Log in" for people who already have an account.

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

$outbox = bumperchat_outbox_get();
if ($outbox === null) {
    header('Location: index.php');
    exit;
}
$back = bumperchat_plate_chat_url((string) $outbox['words']);

$user = current_user_from_session($conn);
if ($user) {
    $url = bumperchat_outbox_deliver_after_login($user);
    header('Location: ' . ($url !== '' ? $url : $back));
    exit;
}

$error = '';
$email_value = strtolower(trim((string) ($_POST['email'] ?? '')));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = (string) ($_POST['password'] ?? '');
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } elseif (botcheck_failed('bumperchat_register') !== '') {
        $error = 'bot.rejected';
    } else {
        $result = email_auth_register($conn, $email_value, $password, $password);
        if ($result['user_id'] > 0) {
            bumperchat_activate_user($conn, (int) $result['user_id']);
            bumperchat_remember_signup_source($conn, (int) $result['user_id'], 'bumperchat');
            establish_user_session($conn, $result['user_id'], $email_value);
            bumperchat_mark_session('');
            $user = current_user_from_session($conn);
            $url = bumperchat_outbox_deliver_after_login($user);
            header('Location: ' . ($url !== '' ? $url : $back));
            exit;
        }
        $error = $result['error'] !== '' ? $result['error'] : 'reg.failed';
    }
}
$login_href = 'login.php?next=' . rawurlencode($back);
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
    <link rel="stylesheet" href="../css/bumperchat.css?v=14">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>

    <main class="bc-wrap bc-wrap-narrow">
        <?php if ($error !== ''): ?>
            <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
        <?php endif; ?>

        <form class="bc-card" method="post" action="reply_register.php" id="register" autocomplete="off">
            <label class="bc-label" for="reg_password"><?php echo t('login.password'); ?></label>
            <input id="reg_password" name="password" class="bc-input" type="password" required minlength="<?php echo (int) EMAIL_PW_MIN; ?>" autocomplete="new-password" autofocus>
            <label class="bc-label" for="reg_email"><?php echo t('login.email'); ?></label>
            <input id="reg_email" name="email" class="bc-input" type="email" required maxlength="255" autocomplete="email" value="<?php echo bc_e($email_value); ?>">
            <?php echo botcheck_fields('bumperchat_register'); ?>
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('bc.next'); ?></button>
        </form>
        <?php if (in_array($error, ['reg.exists', 'reg.google'], true)): ?><p class="bc-back"><a href="<?php echo bc_e($login_href); ?>"><?php echo t('nav.login'); ?></a></p><?php endif; ?>
        <p class="bc-back"><a href="<?php echo bc_e($back); ?>"><?php echo t('bc.back_to_chat'); ?></a></p>
    </main>

    <footer class="site-footer">
        <span><?php echo bumperchat_footer_links(); ?></span>
        <?php echo site_copyright(); ?>
    </footer>
</body>
</html>
