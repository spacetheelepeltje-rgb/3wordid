<?php
// Bumperchat: request a password-reset email. Always the same neutral message.
require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/password_reset.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$user = current_user_from_session($conn);
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$sent = false;
$error = '';
$id_value = '';
$country_value = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id_value = trim((string) ($_POST['identifier'] ?? $_POST['email'] ?? ''));
    $country_value = strtoupper(trim((string) ($_POST['country'] ?? '')));
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } else {
        password_reset_request($conn, $id_value, $country_value, 'bumperchat');
        $sent = true;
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
    <title><?php echo t('reset.title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/newstyle.css">
    <link rel="stylesheet" href="../css/bumperchat.css?v=10">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>
    <main class="bc-wrap bc-wrap-narrow">
        <div class="bc-eyebrow">Bumperchat.com</div>
        <h1 class="bc-h1"><?php echo t('reset.h1'); ?></h1>
        <p class="bc-lede"><?php echo t('reset.sub'); ?></p>

        <?php if ($error !== ''): ?>
            <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
        <?php elseif ($sent): ?>
            <div class="bc-flash" role="status"><?php echo t('reset.sent'); ?></div>
        <?php endif; ?>

        <?php if (!$sent): ?>
        <form class="bc-card" method="post" action="forgot.php" autocomplete="on">
            <label class="bc-label" for="identifier"><?php echo t('reset.identifier'); ?></label>
            <input id="identifier" name="identifier" class="bc-input" type="text" required maxlength="255" autocomplete="username" autocapitalize="off" spellcheck="false" placeholder="<?php echo bc_e(t('reset.identifier_ph')); ?>" value="<?php echo bc_e($id_value); ?>">
            <label class="bc-label" for="reset_country"><?php echo t('reset.country'); ?></label>
            <?php echo password_reset_country_select($country_value, 'reset_country', 'bc-input'); ?>
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('reset.submit'); ?></button>
        </form>
        <?php endif; ?>

        <p class="bc-back"><a href="login.php"><?php echo t('reset.back'); ?></a></p>
    </main>
    <footer class="site-footer">
        <span><?php echo bumperchat_footer_links(); ?></span>
        <?php echo site_copyright(); ?>
    </footer>
</body>
</html>
