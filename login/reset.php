<?php
// Set a new password from a single-use email link.
require_once 'config.php';
require_once __DIR__ . '/../php/session_boot.php';
start_app_session();
require_once __DIR__ . '/../php/i18n.php';
require_once __DIR__ . '/../php/password_reset.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$raw = strtolower(trim((string) ($_POST['token'] ?? $_GET['token'] ?? '')));
$row = password_reset_find_token($conn, $raw);
$error = '';
$done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_token'], $posted)) {
        $error = t_plain('common.session_expired');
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
            $error = t_plain($result['error']);
            $row = password_reset_find_token($conn, $raw);
        }
    }
}

$auth_page_title = t_plain('reset.set_title');
require __DIR__ . '/auth_page_head.php';
?>
        <h1><?php echo t('reset.set_h1'); ?></h1>
        <p class="sub"><?php echo t('reset.set_sub'); ?></p>

        <?php if ($done): ?>
            <div class="flash" role="status"><?php echo t('reset.done'); ?></div>
            <p class="hint"><a href="email_login.php"><?php echo t('reset.back'); ?></a></p>
        <?php elseif (!$row && $error === ''): ?>
            <div class="flash" role="alert"><?php echo t('reset.invalid'); ?></div>
            <p class="hint"><a href="forgot.php"><?php echo t('reset.h1'); ?></a></p>
        <?php else: ?>
            <?php if ($error !== ''): ?>
                <div class="flash" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <?php if ($row): ?>
            <form class="card" method="post" action="reset.php" autocomplete="off">
                <label for="password"><?php echo t('login.password'); ?></label>
                <input id="password" name="password" type="password" required minlength="10" autocomplete="new-password">
                <label for="password_confirm"><?php echo t('reg.confirm'); ?></label>
                <input id="password_confirm" name="password_confirm" type="password" required minlength="10" autocomplete="new-password">
                <input type="hidden" name="token" value="<?php echo htmlspecialchars($raw, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                <button class="btn" type="submit"><?php echo t('reset.set_submit'); ?></button>
            </form>
            <?php else: ?>
            <p class="hint"><a href="forgot.php"><?php echo t('reset.h1'); ?></a></p>
            <?php endif; ?>
        <?php endif; ?>
    </main>
    <footer><?php echo site_copyright(); ?></footer>
</body>
</html>
