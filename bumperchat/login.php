<?php
// Bumperchat email + password login (top-right corner). No login form in the claim flow.
// After login, return to the claim flow or to chat. Optional "stay logged in" (30 days).

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/email_auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

$next = bumperchat_safe_next((string) ($_POST['next'] ?? $_GET['next'] ?? ''), '');
if ($next === 'index.php') {
    // Homepage sign-in should open the chat inbox, not return to the landing page.
    $next = 'chat.php';
}
if ($next === '' || $next === 'login.php') {
    $state = bumperchat_claim_state();
    $next = bumperchat_normalize_words((string) ($state['words'] ?? '')) !== ''
        ? 'claim_register.php'
        : ((string) ($state['country'] ?? '') !== '' ? 'claim.php' : 'chat.php');
}

$user = current_user_from_session($conn);
if ($user) {
    bumperchat_after_login_redirect($user, $next);
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
bumperchat_ident_handle_forget();

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$error = '';
$country_value = strtoupper(trim((string) ($_POST['country'] ?? '')));
// Message from the Google return (login/welcome.php): only known lang keys
$err_get = (string) ($_GET['err'] ?? '');
if (in_array($err_get, ['welcome.expired', 'welcome.failed', 'welcome.spam'], true)) {
    $error = $err_get;
}
$id_value = bumperchat_ident_cookie_read();
$remember_value = false;
$remember_ident = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id_value = trim((string) ($_POST['identifier'] ?? $_POST['email'] ?? ''));
    $country_value = strtoupper(trim((string) ($_POST['country'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $remember_value = !empty($_POST['remember_me']);
    $remember_ident = !empty($_POST['remember_identifier']);
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } else {
        $result = email_auth_login($conn, $id_value, $password, $country_value);
        if ($result['user_id'] > 0) {
            $plain_email = (string) ($result['email'] ?? '');
            establish_user_session($conn, $result['user_id'], $plain_email !== '' ? $plain_email : null);
            $words = bumperchat_normalize_words((string) (bumperchat_claim_state()['words'] ?? ''));
            bumperchat_mark_session($words);
            if ($remember_value) {
                remember_issue($conn, $result['user_id'], 'bumperchat');
            }
            if (isset($_POST['remember_identifier'])) {
                if ($remember_ident) {
                    bumperchat_ident_cookie_save($id_value);
                } else {
                    bumperchat_ident_cookie_clear();
                }
            }
            $user = current_user_from_session($conn);
            if ($user) {
                bumperchat_after_login_redirect($user, $next);
            }
        }
        $error = $result['error'];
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
    <title><?php echo t('bc.login_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/newstyle.css">
    <link rel="stylesheet" href="../css/bumperchat.css?v=11">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>

    <main class="bc-wrap bc-wrap-narrow">
        <div class="bc-eyebrow">Bumperchat.com</div>
        <h1 class="bc-h1"><?php echo t('bc.login_h'); ?></h1>
        <p class="bc-lede"><?php echo t('bc.login_p'); ?></p>

        <?php if ($error !== ''): ?>
            <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
        <?php endif; ?>

        <div class="bc-card bc-google-card">
            <a class="btn bc-google bc-full" href="<?php echo bc_e(bumperchat_google_start_url($next)); ?>">
                <?php echo bumperchat_google_icon(); ?><span><?php echo t('bc.google_btn'); ?></span>
            </a>
            <p class="bc-meta"><?php echo t('bc.google_hint'); ?></p>
        </div>
        <p class="bc-or"><span><?php echo t('bc.or_email'); ?></span></p>

        <form class="bc-card" method="post" action="login.php" autocomplete="on">
            <label class="bc-label" for="login_identifier"><?php echo t('login.identifier'); ?></label>
            <input id="login_identifier" name="identifier" class="bc-input" type="text" required maxlength="255" placeholder="<?php echo bc_e(t('elogin.identifier_ph')); ?>" autocomplete="username" autocapitalize="off" spellcheck="false" value="<?php echo bc_e($id_value); ?>">
            <?php if (bumperchat_ident_cookie_read() !== ''): ?>
                <p class="bc-home-forget"><a href="<?php echo bc_e(bumperchat_ident_forget_href('login.php')); ?>"><?php echo t('bc.forget_ident'); ?></a></p>
            <?php endif; ?>
            <label class="bc-label" for="login_country"><?php echo t('elogin.country'); ?></label>
            <?php echo email_auth_country_select($country_value, 'login_country', 'bc-input'); ?>
            <label class="bc-label" for="login_password"><?php echo t('login.password'); ?></label>
            <input id="login_password" name="password" class="bc-input" type="password" required autocomplete="current-password" placeholder="<?php echo t('elogin.password_ph'); ?>"<?php echo $id_value !== '' ? ' autofocus' : ''; ?>>
            <input type="hidden" name="remember_identifier" value="0">
            <label class="bc-check-row">
                <input type="checkbox" name="remember_identifier" value="1"<?php echo $remember_ident ? ' checked' : ''; ?>>
                <span><?php echo t('bc.remember_ident'); ?></span>
            </label>
            <label class="bc-check-row">
                <input type="checkbox" name="remember_me" value="1"<?php echo $remember_value ? ' checked' : ''; ?>>
                <span><?php echo t('login.remember'); ?><br><span class="bc-meta" style="margin:4px 0 0"><?php echo t('login.remember_hint'); ?></span></span>
            </label>
            <input type="hidden" name="next" value="<?php echo bc_e($next); ?>">
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('elogin.submit'); ?></button>
        </form>

        <p class="bc-back"><a href="forgot.php"><?php echo t('reset.forgot_link'); ?></a></p>
        <p class="bc-back"><a href="claim.php"><?php echo t('bc.login_claim_hint'); ?></a></p>
    </main>

    <footer class="site-footer">
        <span><?php echo bumperchat_footer_links(); ?></span>
        <?php echo site_copyright(); ?>
    </footer>
</body>
</html>
