<?php
// Bumperchat plate help: the full explanation of how a licence plate is read, as on the
// registration / claim pages (country rule, format, examples, notes), reached from the "?"
// next to the plate field of compose.php. The back arrow returns to the plate entry screen.
// Open to everyone: it only explains the formats.

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/chat.php';

header('X-Robots-Tag: noindex, nofollow');

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

$formats = bumperchat_formats();
$countries = $formats['countries'] ?? [];
$selected = strtoupper(trim((string) ($_GET['country'] ?? '')));
if ($selected === '' || !bumperchat_country($selected)) {
    $selected = bumperchat_remembered_country();
}
bumperchat_remember_country($selected);
$chosen = bumperchat_country($selected);
$user = current_user_from_session($conn);
// Back to the plate entry screen (a visitor, who cannot compose, goes back to the start page)
$back_url = $user ? 'compose.php?country=' . rawurlencode($selected) : 'index.php';
$back_label = $user ? t_plain('chat.new_message') : t_plain('tb.back_home');
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('bc.ph_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <?php echo lang_head_tags(); ?>
    <link rel="stylesheet" href="<?php echo chat_asset('../css/chat.css'); ?>">
    <link rel="stylesheet" href="../css/bumperchat.css?v=18">
</head>
<body class="chat-body bc-cp bc-ph">
<?php
  echo chat_topbar(array(
      'back'    => array($back_url, $back_label, $back_label),
      'avatar'  => '',
      'name'    => t('bc.ph_h'),
      'actions' => '',
  ));
?>
<div class="chat-app">
    <main class="chat-scroll">
        <div class="setup bc-cp-card bc-ph-card">
            <p class="bc-ph-lede"><?php echo t('bc.formats_lede'); ?></p>
            <form method="get" action="plate_help.php" class="bc-ph-pick">
                <label class="bc-label" for="bcCountry"><?php echo t('bc.country'); ?></label>
                <select id="bcCountry" name="country" class="bc-input" onchange="this.form.submit()">
                    <?php foreach ($countries as $c): ?>
                    <option value="<?php echo bc_e($c['code']); ?>"<?php echo $c['code'] === $selected ? ' selected' : ''; ?>><?php echo bc_e(bumperchat_text($c['name'])); ?> (<?php echo bc_e($c['strip']); ?>)</option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="bc-cp-next" type="submit">OK</button></noscript>
            </form>
            <?php if ($chosen): ?>
            <div class="bc-ph-rules"><?php echo bumperchat_country_rules_html($chosen); ?></div>
            <?php endif; ?>
        </div>

        <details class="setup bc-cp-card bc-ph-all">
            <summary><?php echo t('bc.filter'); ?></summary>
            <ul class="bc-format-list">
                <?php foreach ($countries as $c): ?>
                <li class="bc-format-row"><?php echo bumperchat_country_rules_html($c); ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    </main>
</div>
<script src="<?php echo chat_asset('../js/chat.js'); ?>"></script>
</body>
</html>
