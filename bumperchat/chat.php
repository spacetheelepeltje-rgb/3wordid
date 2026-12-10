<?php
// Bumperchat step 4: the chats of the logged-in user, one row per 3WordID, each opening the
// existing chat (3wid_list_messages.php). No list / edit / admin pages are linked for a
// Bumperchat login (3wid_list.php sends a Bumperchat session back here).
// Also shows what happened to the three words they came for (claim.php), with the existing
// rules: digits need a paid account, Car chat is turned on with the RDW + Dutch IP check.

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/plate_billing.php';
require_once __DIR__ . '/../php/chat.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

$user = current_user_from_session($conn);
if (!$user) {
    header('Location: login.php?next=chat.php');
    exit;
}
// Bumperchat accounts are switched on automatically: record the privacy consent that this
// page used to require (no separate consent page for a plate chat).
if ((int) ($user['privacy_consent'] ?? 0) !== 1) {
    bumperchat_activate_user($conn, (int) $user['id']);
    $user['privacy_consent'] = 1;
}

// Chat view is only for accounts that already claimed a licence plate.
// An account created on Bumperchat through "Create account" has no plate yet and still sees
// its (empty) chats here, with the "message a car" box below.
if (function_exists('bumperchat_user_has_plate') && !bumperchat_user_has_plate($user)
    && !bumperchat_signup_is_bumperchat($user)) {
    bumperchat_set_notice('bc.first_register_plate');
    header('Location: claim.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/**
 * Conversations of one of the user's own 3WordIDs / plates, built exactly like the
 * conversation list of 3wid_list_messages.php (same data functions, same merge of pending).
 */
function bc_plate_conversations(int $wid_id, int $user_id): array
{
    $messages = db_3wordid_list_messages($wid_id);
    $sent_rows = db_3wordid_list_sent($wid_id, $user_id);
    $all_ids = array_merge(array_column((array) $messages, 'id'), array_column($sent_rows, 'id'));
    $conversations = chat_conversations((array) $messages, db_3wordid_message_dates($all_ids), $sent_rows, db_3wordid_message_reads($all_ids));
    if (function_exists('pending_conversations_for_sender') && function_exists('pending_merge_conversations')) {
        $pending = pending_conversations_for_sender($user_id, $wid_id);
        if ($pending) {
            $conversations = pending_merge_conversations($conversations, $pending);
        }
    }
    return $conversations;
}

/**
 * One conversation row, same markup as 3wid_list_messages.php (avatar, name, time,
 * last-message preview, unread dot), without the bin. Opens that conversation directly.
 */
function bc_conversation_row(array $c, string $href, array $photo_ids, array $own_user_ids): string
{
    $last = $c['items'][count($c['items']) - 1];
    $is_pending = !empty($c['pending']);
    $pending_status = (string) ($c['pending_status'] ?? '');
    $label = !empty($c['visitor']) ? t('chat.visitors') : chat_e($c['name']);
    $preview = $pending_status === 'expired' && ($last['message'] ?? '') === '' ? t_plain('pending.expired_preview') : chat_preview($last['message'] ?? '');
    $show_title = empty($last['mine']) && !chat_title_redundant($last['title'] ?? '', $last['message'] ?? '');
    $cr_car = (!empty($c['visitor']) || !empty($c['deleted']) || $is_pending || empty($c['wid'])) ? '' : sender_list_badges(db_3wordid_get((int) $c['wid']) ?: null, $own_user_ids);
    $avatar = (!empty($c['visitor']) || !empty($c['deleted'])) ? chat_visitor_avatar() : chat_avatar_for($c['name'], $c['wid'], $photo_ids);
    $unread = (int) ($c['unread'] ?? 0);
    $out = '<li class="cr-item"><a class="chat-row' . ($unread > 0 ? ' unread' : '') . '" href="' . chat_e($href) . '">'
        . $avatar
        . '<span class="cr-main"><span class="cr-top"><span class="cr-who"><span class="cr-name">' . $label . '</span>' . $cr_car;
    if ($pending_status !== '') {
        $out .= '<span class="cr-status is-' . chat_e($pending_status) . '">' . t('pending.status_' . $pending_status) . '</span>';
    }
    $out .= '</span><span class="cr-time">' . chat_e(chat_time_label($last['sent_at'] ?? '')) . '</span></span>'
        . '<span class="cr-bottom"><span class="cr-preview">';
    if (!empty($last['mine'])) {
        $out .= '<span class="cr-you">' . t('chat.you_prefix') . '</span> ';
    }
    if ($show_title) {
        $out .= '<b>' . chat_e(chat_preview($last['title'] ?? '', 40)) . '</b> ';
    }
    $out .= chat_e($preview) . '</span>';
    if ($unread > 0) {
        $out .= '<span class="cr-unread" role="img" title="' . t_n('chat.unread', $unread) . '" aria-label="' . t_n('chat.unread', $unread) . '"></span>';
    }
    return $out . '</span></span></a></li>';
}

/** Link that opens one conversation in 3wid_list_messages.php (pending: same rules as before). */
function bc_conversation_href(int $own_wid, array $c): string
{
    if (!empty($c['pending'])) {
        $st = (string) ($c['pending_status'] ?? 'waiting');
        $from_wid = (int) ($c['from_wid_id'] ?? 0);
        if (($st === 'delivered' || $st === 'read') && $from_wid > 0 && (int) ($c['wid'] ?? 0) > 0) {
            return '../3wid_list_messages.php?wid_id=' . $from_wid . '&with=' . rawurlencode('w' . (int) $c['wid']);
        }
        if ($from_wid > 0) {
            return '../3wid_list_messages.php?wid_id=' . $from_wid . '&with=' . rawurlencode($c['key']);
        }
        return 'pending_send.php?words=' . rawurlencode((string) ($c['words'] ?? ''));
    }
    return '../3wid_list_messages.php?wid_id=' . $own_wid . '&with=' . rawurlencode($c['key']);
}

// Plate-only accounts (and Bumperchat logins) live here; chat.php never links to the main-site list.
bumperchat_mark_session(bumperchat_session_words());

// "Message a car": same formatter / validator / country list as claim.php and pending_send.php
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
$chat_plate_error = (string) ($_SESSION['bc_chat_error'] ?? '');
unset($_SESSION['bc_chat_error']);
$rows = db_3wordid_list((int) $user['id']);
$paying = user_is_paying($user);

// The three words they came for, and where they stand
$wanted = bumperchat_session_words();
$wanted_state = '';
if ($wanted !== '') {
    $mine = false;
    foreach ($rows as $r) {
        if (strtolower(trim($r['threeword'])) === $wanted) { $mine = true; break; }
    }
    if ($mine) {
        $wanted_state = 'mine';
    } elseif (db_3wordid_exists_status($wanted) !== null) {
        $wanted_state = 'taken';
    } else {
        // Still free: claim it on the claim page (trial starts there).
        $wanted_state = 'free';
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
    <title><?php echo t('bc.chat_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/newstyle.css">
    <link rel="stylesheet" href="../css/bumperchat.css?v=15">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>

    <main class="bc-wrap">
        <div class="bc-eyebrow">Bumperchat.com</div>
        <h1 class="bc-h1"><?php echo t('bc.chat_h1'); ?></h1>

        <?php if ($wanted_state !== ''): ?>
        <div class="bc-card bc-status <?php echo $wanted_state === 'mine' ? 'is-free' : 'is-taken'; ?>">
            <h2><?php echo t('bc.wanted_' . $wanted_state . '_h', ['words' => $wanted]); ?></h2>
            <p class="bc-p"><?php echo t_raw('bc.wanted_' . $wanted_state . '_p', ['words' => bc_e($wanted)]); ?></p>
            <?php if ($wanted_state === 'taken'): ?>
                <a class="btn btn-ghost" href="../3wid_forward.php?from=bumperchat&amp;threewords=<?php echo rawurlencode($wanted); ?>"><?php echo t('bc.send_message'); ?></a>
                <?php echo bumperchat_dispute_link($wanted); ?>
            <?php elseif ($wanted_state === 'free'): ?>
                <a class="btn btn-ghost" href="claim.php?words=<?php echo rawurlencode($wanted); ?>"><?php echo t('bc.claim_now'); ?></a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php
        // One group per own plate / 3WordID: a header line with the own words and its billing
        // pills (trial days, paid until, payment due + "Pay with iDEAL"), then its conversations
        // as rows like the conversation list of 3wid_list_messages.php (newest first).
        $bc_groups = [];
        $bc_partner_wids = [];
        foreach ($rows as $r) {
            $convs = bc_plate_conversations((int) $r['id'], (int) $user['id']);
            $bc_groups[] = ['row' => $r, 'conversations' => $convs];
            foreach ($convs as $c) {
                if (!empty($c['wid'])) { $bc_partner_wids[] = (int) $c['wid']; }
            }
        }
        $bc_photo_ids = db_3wordid_photo_ids($bc_partner_wids);
        // Pending messages sent from a 3WordID that is not listed here (e.g. removed since):
        // keep them reachable in their own group, as the old "Messages to unregistered plates" card did.
        $bc_own_ids = array_map(function ($r) { return (int) $r['id']; }, $rows);
        $bc_other_pending = [];
        if (function_exists('pending_conversations_for_sender')) {
            foreach (pending_conversations_for_sender((int) $user['id']) as $k => $c) {
                if (!in_array((int) ($c['from_wid_id'] ?? 0), $bc_own_ids, true)) {
                    $bc_other_pending[$k] = $c;
                }
            }
            if ($bc_other_pending && function_exists('pending_sort_conversations')) {
                $bc_other_pending = pending_sort_conversations($bc_other_pending);
            }
        }
        ?>
        <div class="bc-card bc-chats-card">
            <h2><?php echo t('bc.your_chats'); ?></h2>
            <?php if (!$rows): ?>
                <p class="bc-p"><?php echo t('bc.no_ids'); ?></p>
            <?php else: ?>
            <?php foreach ($bc_groups as $g):
                $r = $g['row'];
                $convs = $g['conversations'];
                $bill = plate_access_state($r);
                $days = plate_days_remaining($r);
                $expired = $bill === 'expired';
                $pay_href = 'pay.php?words=' . rawurlencode($r['threeword']);
            ?>
            <section class="bc-plate-group">
                <div class="bc-plate-head">
                    <span class="bc-plate-who"><?php echo chat_avatar($r['threeword'], 'bc-plate-avatar'); ?><span class="bc-chat-name"><?php echo bc_e($r['threeword']); ?></span></span>
                    <?php if ((int) $r['enabled'] !== 1): ?><span class="bc-pill"><?php echo t('bc.off'); ?></span><?php endif; ?>
                    <?php if ($bill === 'trial' && $days !== null): ?><span class="bc-pill bc-trial"><?php echo t('bc.trial_days', ['n' => (int) $days]); ?></span><?php endif; ?>
                    <?php if ($bill === 'paid' && !empty($r['paid_until'])): ?><span class="bc-pill"><?php echo t('bc.paid_until', ['date' => bc_e(substr((string) $r['paid_until'], 0, 10))]); ?></span><?php endif; ?>
                    <?php if ($expired): ?><span class="bc-pill bc-unread"><?php echo t('bc.expired_h'); ?></span>
                        <a class="btn btn-primary bc-open" href="<?php echo bc_e($pay_href); ?>"><?php echo t('bc.pay_now'); ?></a>
                    <?php endif; ?>
                </div>
                <?php if ($convs): ?>
                <ul class="chat-list bc-conv-list">
                <?php foreach ($convs as $c):
                    // Expired plate: the owner is sent to pay (as 3wid_list_messages.php does), messages are kept
                    $href = $expired ? $pay_href : bc_conversation_href((int) $r['id'], $c);
                    echo bc_conversation_row($c, $href, $bc_photo_ids, [(int) $user['id']]);
                endforeach; ?>
                </ul>
                <?php else: ?>
                <p class="bc-meta bc-no-conv"><?php echo t('bc.no_messages'); ?></p>
                <?php endif; ?>
            </section>
            <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($bc_other_pending): ?>
            <section class="bc-plate-group">
                <div class="bc-plate-head"><span class="bc-chat-name"><?php echo t('pending.section'); ?></span></div>
                <ul class="chat-list bc-conv-list">
                <?php foreach ($bc_other_pending as $c) {
                    echo bc_conversation_row($c, bc_conversation_href(0, $c), $bc_photo_ids, [(int) $user['id']]);
                } ?>
                </ul>
            </section>
            <?php endif; ?>
        </div>

        <form class="bc-card bc-claim-form bc-chatform" method="get" action="pending_send.php" id="bcClaimForm" autocomplete="off">
            <h2><?php echo t('bc.message_car_h'); ?></h2>
            <p class="bc-p"><?php echo t('bc.message_car_p'); ?></p>
            <?php if ($chat_plate_error !== ''): ?><div class="bc-flash" role="alert"><?php echo t($chat_plate_error); ?></div><?php endif; ?>

            <div class="bc-plate-row bc-chat-plate-row">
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
                <button class="btn btn-primary bc-next" type="submit" id="bcNext"><?php echo t('bc.lookup'); ?></button>
            </div>
            <div class="bc-result" id="bcResult">
                <span class="bc-result-label"><?php echo t('bc.your_words'); ?></span>
                <output id="bcWords" class="bc-words" for="bcPlate" aria-live="polite"><?php echo t('bc.js_type_plate'); ?></output>
            </div>
            <p class="bc-suggest" id="bcSuggest" hidden></p>
            <noscript><p class="bc-meta"><?php echo t('bc.claim_nojs'); ?></p></noscript>
            <p class="bc-meta"><a href="pending_send.php"><?php echo t('pending.leave_message'); ?></a> · <a href="index.php#formats"><?php echo t('bc.how_plate'); ?></a> · <a href="help.php"><?php echo t('bc.help_link'); ?></a></p>
        </form>

    </main>

    <footer class="site-footer">
        <span><?php echo bumperchat_footer_links(); ?></span>
        <?php echo site_copyright(); ?>
    </footer>
<?php echo i18n_js([
    'bc_example'        => 'bc.js_example',
    'bc_type_plate'     => 'bc.js_type_plate',
    'bc_no_fit'         => 'bc.js_no_fit',
    'bc_plate_invalid'  => 'bc.plate_invalid',
    'bc_format_inline'  => 'bc.plate_format_inline',
    'bc_plate_prefix_hint' => 'bc.plate_prefix_hint',
    'bc_suggest'        => 'bc.suggest_country',
    'bc_choose_region'  => 'bc.choose_region_ph',
    'bc_err_region'     => 'bc.err_region',
    'bc_country_btn'    => 'bc.country_btn',
]); ?>
    <script>
    window.BC_FORMATS = <?php echo json_encode($formats, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    window.BC_LANG = <?php echo json_encode(current_lang()); ?>;
    window.BC_PENDING_FORM = true;   // validate only: the message itself is typed on the next page
    window.BC_CHAT_FORM = true;      // compact country icon + dropdown
    window.BC_COUNTRY_EXPLICIT = <?php echo json_encode($country_explicit || $plate !== ''); ?>;
    </script>
    <script src="../js/bumperchat.js?v=12"></script>
</body>
</html>
