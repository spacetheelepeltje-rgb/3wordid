<?php
// Request a password-reset email. Always shows the same neutral message.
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

$sent = false;
$error = '';
$id_value = '';
$country_value = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted = (string) ($_POST['csrf_token'] ?? '');
    $id_value = trim((string) ($_POST['identifier'] ?? $_POST['email'] ?? ''));
    $country_value = strtoupper(trim((string) ($_POST['country'] ?? '')));
    if (!hash_equals((string) $_SESSION['csrf_token'], $posted)) {
        $error = t_plain('common.session_expired');
    } else {
        password_reset_request($conn, $id_value, $country_value, '');
        $sent = true;
    }
}

$auth_page_title = t_plain('reset.title');
require __DIR__ . '/auth_page_head.php';
?>
        <h1><?php echo t('reset.h1'); ?></h1>
        <p class="sub"><?php echo t('reset.sub'); ?></p>

        <?php if ($error !== ''): ?>
            <div class="flash" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php elseif ($sent): ?>
            <div class="flash" role="status"><?php echo t('reset.sent'); ?></div>
        <?php endif; ?>

        <?php if (!$sent): ?>
        <form class="card" method="post" action="forgot.php" autocomplete="on">
            <label for="identifier"><?php echo t('reset.identifier'); ?></label>
            <input id="identifier" name="identifier" type="text" required maxlength="255" autocomplete="username" autocapitalize="off" spellcheck="false" placeholder="<?php echo t('reset.identifier_ph'); ?>" value="<?php echo htmlspecialchars($id_value, ENT_QUOTES, 'UTF-8'); ?>">
            <label for="reset_country"><?php echo t('reset.country'); ?></label>
            <?php echo password_reset_country_select($country_value); ?>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <button class="btn" type="submit"><?php echo t('reset.submit'); ?></button>
        </form>
        <?php endif; ?>

        <p class="hint"><a href="email_login.php"><?php echo t('reset.back'); ?></a></p>
    </main>
    <footer><?php echo site_copyright(); ?></footer>
</body>
</html>
