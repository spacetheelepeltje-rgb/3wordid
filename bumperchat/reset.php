<?php
// Bumperchat: set a new password from a single-use email link.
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

$raw = strtolower(trim((string) ($_POST['token'] ?? $_GET['token'] ?? '')));
$row = password_reset_find_token($conn, $raw);
$error = '';
$done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } else {
        $result = password_reset_apply(
            $conn,
            $raw,
            (string) ($_POST['password'] ?? ''),
            (string) ($_POST['password_confirm'] ?? '')
        );
        if ($result['ok']) {
            $done = true;
            $row = null;
        } else {
            $error = $result['error'];
            $row = password_reset_find_token($conn, $raw);
        }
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
    <title><?php echo t('reset.set_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/newstyle.css">
    <link rel="stylesheet" href="../css/bumperchat.css?v=10">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>
    <main class="bc-wrap bc-wrap-narrow">
        <div class="bc-eyebrow">Bumperchat.com</div>
        <h1 class="bc-h1"><?php echo t('reset.set_h1'); ?></h1>
        <p class="bc-lede"><?php echo t('reset.set_sub'); ?></p>

        <?php if ($done): ?>
            <div class="bc-flash" role="status"><?php echo t('reset.done'); ?></div>
        <?php elseif (!$row && $error === ''): ?>
            <div class="bc-flash" role="alert"><?php echo t('reset.invalid'); ?></div>
        <?php else: ?>
            <?php if ($error !== ''): ?>
                <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
            <?php endif; ?>
            <?php if ($row): ?>
            <form class="bc-card" method="post" action="reset.php" autocomplete="off">
                <label class="bc-label" for="password"><?php echo t('login.password'); ?></label>
                <input id="password" name="password" class="bc-input" type="password" required minlength="10" autocomplete="new-password">
                <label class="bc-label" for="password_confirm"><?php echo t('reg.confirm'); ?></label>
                <input id="password_confirm" name="password_confirm" class="bc-input" type="password" required minlength="10" autocomplete="new-password">
                <input type="hidden" name="token" value="<?php echo bc_e($raw); ?>">
                <?php echo bumperchat_csrf_field(); ?>
                <button class="btn btn-primary bc-full" type="submit"><?php echo t('reset.set_submit'); ?></button>
            </form>
            <?php endif; ?>
        <?php endif; ?>

        <p class="bc-back"><a href="<?php echo $done ? 'login.php' : 'forgot.php'; ?>"><?php echo $done ? t('reset.back') : t('reset.h1'); ?></a></p>
    </main>
    <footer class="site-footer">
        <span><?php echo bumperchat_footer_links(); ?></span>
        <?php echo site_copyright(); ?>
    </footer>
</body>
</html>
