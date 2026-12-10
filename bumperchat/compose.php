<?php
// Bumperchat "new message": the plate entry screen behind the compose icon of My chats
// (list_messages.php). Same idea as the recipient field of 3wid_messageform.php: type the
// plate, an indicator under it says whether the plate is valid and whether it is registered.
// Continue opens plate_chat.php for that plate. A valid plate that nobody registered yet can
// still be messaged (pending_messages); the indicator says when the owner can read it.
// The "?" next to the plate leads to plate_help.php (the full plate-syntax explanation).

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/chat.php';

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

$user = current_user_from_session($conn);
if (!$user) {
    header('Location: login.php?next=compose.php');
    exit;
}
bumperchat_mark_session(bumperchat_session_words());

// Same formatter / validator / country list as claim.php and pending_send.php
$formats = bumperchat_formats();
$countries = $formats['countries'] ?? [];
$country_explicit = strtoupper(trim((string) ($_GET['country'] ?? ''))) !== '';
$selected = strtoupper(trim((string) ($_GET['country'] ?? '')));
if ($selected === '' || !bumperchat_country($selected)) {
    $selected = bumperchat_remembered_country();
    $country_explicit = false;
}
bumperchat_remember_country($selected);
$chosen = bumperchat_country($selected);
$region = strtoupper(trim((string) ($_GET['region'] ?? '')));
$plate = (string) ($_GET['plate'] ?? '');
if ($chosen && $plate !== '') {
    $plate = bumperchat_format_plate($chosen, $plate, $region);
}

$error = '';
if ($chosen && isset($_GET['go'])) {
    $words = $plate !== '' ? bumperchat_plate_to_words($chosen, $plate, $region) : '';
    if ($words !== '' && !(!empty($chosen['regions']) && $region === '')) {
        header('Location: ' . bumperchat_plate_chat_url($words));
        exit;
    }
    $error = (!empty($chosen['regions']) && $region === '' && $words !== '')
        ? t_plain('bc.err_region')
        : t_plain('bc.plate_invalid', ['country' => bumperchat_text($chosen['name'] ?? ''), 'example' => bumperchat_plate_example($chosen)]);
}
$help_url = 'plate_help.php?country=' . rawurlencode($selected);
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('bc.cp_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <?php echo lang_head_tags(); ?>
    <link rel="stylesheet" href="<?php echo chat_asset('../css/chat.css'); ?>">
    <link rel="stylesheet" href="../css/bumperchat.css?v=18">
</head>
<body class="chat-body bc-cp">
<?php
  // Back to My chats; no other icons: you are already writing a new message
  echo chat_topbar(array(
      'back'    => array('list_messages.php', t_plain('bc.my_chats'), t_plain('bc.tb_back')),
      'avatar'  => '',
      'name'    => t('chat.new_message'),
      'actions' => '',
  ));
?>
<div class="chat-app">
    <main class="chat-scroll">
        <form id="bcComposeForm" method="get" action="compose.php" autocomplete="off">
            <?php if ($error !== ''): ?>
            <div class="pill-wrap"><span class="pill info" role="alert"><?php echo bc_e($error); ?></span></div>
            <?php endif; ?>
            <div class="setup bc-cp-card">
                <div class="bc-cp-row">
                    <div class="bc-country-pick">
                        <button type="button" class="bc-country-btn" id="bcCountryBtn" aria-haspopup="true" aria-expanded="false" aria-controls="bcCountryPop" title="<?php echo bc_e(t_plain('bc.country_btn')); ?>" aria-label="<?php echo bc_e(t_plain('bc.country_btn')); ?>">
                            <?php echo bumperchat_globe_icon(18); ?>
                            <span class="bc-country-cc" id="bcCountryBtnCc"><?php echo bc_e($chosen ? ($chosen['strip'] ?? $chosen['code']) : ''); ?></span>
                        </button>
                        <div class="bc-country-pop" id="bcCountryPop" hidden>
                            <label class="bc-label" for="bcCountry"><?php echo t('bc.country'); ?></label>
                            <select id="bcCountry" name="country" class="bc-input">
                                <?php foreach ($countries as $c): ?>
                                <option value="<?php echo bc_e($c['code']); ?>"<?php echo $c['code'] === $selected ? ' selected' : ''; ?>><?php echo bc_e(bumperchat_text($c['name'])); ?> (<?php echo bc_e($c['strip']); ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <div id="bcRegionWrap"<?php echo ($chosen && !empty($chosen['regions'])) ? '' : ' hidden'; ?>>
                                <label class="bc-label" for="bcRegion"><?php echo t('bc.region'); ?></label>
                                <select id="bcRegion" name="region" class="bc-input">
                                    <option value=""><?php echo t('bc.choose_region_ph'); ?></option>
                                    <?php if ($chosen && !empty($chosen['regions'])): foreach ($chosen['regions'] as $code => $label): ?>
                                    <option value="<?php echo bc_e($code); ?>"<?php echo $code === $region ? ' selected' : ''; ?>><?php echo bc_e($code . ' · ' . $label); ?></option>
                                    <?php endforeach; endif; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <?php echo bumperchat_plate_face_html($chosen ?: ['code' => 'NL', 'strip' => 'NL', 'examples' => [['plate' => 'AB-123-C']]], [
                        'value' => $plate,
                        'region' => $region,
                    ]); ?>
                    <a class="bc-cp-help" id="bcHelp" href="<?php echo bc_e($help_url); ?>" title="<?php echo bc_e(t_plain('bc.cp_help')); ?>" aria-label="<?php echo bc_e(t_plain('bc.cp_help')); ?>"><?php echo bumperchat_help_icon(22); ?></a>
                </div>
                <div class="f-status" id="bcPlateStatus" role="status" aria-live="polite"></div>
            </div>
            <input type="hidden" name="go" value="1">
            <button class="bc-cp-next" id="bcNext" type="submit"><?php echo t('bc.cp_next'); ?></button>
        </form>
    </main>
</div>
<?php echo i18n_js([
    'bc_plate_invalid'  => 'bc.plate_invalid',
    'bc_err_region'     => 'bc.err_region',
    'bc_country_btn'    => 'bc.country_btn',
    'bc_choose_region'  => 'bc.choose_region_ph',
    'bc_cp_checking'    => 'bc.cp_checking',
    'bc_cp_known'       => 'bc.cp_known',
    'bc_cp_unknown'     => 'bc.cp_unknown',
    'bc_cp_valid'       => 'bc.cp_valid',
    'bc_pending_notice' => 'bc.pending_notice',
]); ?>
<script>
    window.BC_FORMATS = <?php echo json_encode($formats, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    window.BC_LANG = <?php echo json_encode(current_lang()); ?>;
    window.BC_COMPOSE_FORM = true;   // live plate check: format + registered or not
    window.BC_CHAT_FORM = true;      // compact country icon + dropdown
    window.BC_COUNTRY_EXPLICIT = <?php echo json_encode($country_explicit || $plate !== ''); ?>;
    // The "?" opens the help for the country that is chosen right now
    (function () {
        var a = document.getElementById('bcHelp'), s = document.getElementById('bcCountry');
        if (a && s) a.addEventListener('click', function () { a.href = 'plate_help.php?country=' + encodeURIComponent(s.value); });
    })();
</script>
<script src="<?php echo chat_asset('../js/chat.js'); ?>"></script>
<script src="../js/bumperchat.js?v=15"></script>
</body>
</html>
