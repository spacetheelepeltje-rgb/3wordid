<?php
// Bumperchat "My chats": the conversation list of the logged-in Bumperchat user. Same look and
// structure as the list view of 3wid_list_messages.php (chat top bar, conversation rows, compose
// icon), kept in its own page so Bumperchat and 3wordID never get mixed up.
//   - one row per conversation; a row opens the conversation (3wid_list_messages.php, shared);
//   - per own plate: the Bumperchat billing pills (free trial days / paid until / payment due)
//     and the "Pay with iDEAL" button; the rows of an expired plate lead to pay.php;
//   - the compose icon opens compose.php (plate entry). There is no "My chats" icon here.
// bumperchat/chat.php is only a redirect to this page (old links keep working).

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/plate_billing.php';
require_once __DIR__ . '/../php/chat.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

$user = current_user_from_session($conn);
if (!$user) {
    header('Location: login.php?next=list_messages.php');
    exit;
}
// Bumperchat accounts are switched on automatically: record the privacy consent that this
// page used to require (no separate consent page for a plate chat).
if ((int) ($user['privacy_consent'] ?? 0) !== 1) {
    bumperchat_activate_user($conn, (int) $user['id']);
    $user['privacy_consent'] = 1;
}

// Only for accounts that already claimed a licence plate. An account created on Bumperchat
// through "Create account" has no plate yet and still sees its (empty) chats here.
if (function_exists('bumperchat_user_has_plate') && !bumperchat_user_has_plate($user)
    && !bumperchat_signup_is_bumperchat($user)) {
    bumperchat_set_notice('bc.first_register_plate');
    header('Location: claim.php');
    exit;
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
 * First name of the owner of the other plate in a conversation (google_users.first_name),
 * '' when the plate has no owner, the owner gave no name, or it is one of the viewer's own
 * accounts. Looked up once per owner.
 */
function bc_partner_first_name(int $owner_id, array $own_user_ids): string
{
    static $cache = [];
    if ($owner_id < 1 || in_array($owner_id, array_map('intval', $own_user_ids), true)) {
        return '';
    }
    if (!array_key_exists($owner_id, $cache)) {
        $cache[$owner_id] = '';
        try {
            $conn = get_db_conn();
            if ($conn && !$conn->connect_error) {
                $stmt = $conn->prepare('SELECT first_name FROM google_users WHERE id = ? LIMIT 1');
                if ($stmt) {
                    $stmt->bind_param('i', $owner_id);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    $cache[$owner_id] = trim((string) ($row['first_name'] ?? ''));
                }
                $conn->close();
            }
        } catch (Throwable $e) {
            $cache[$owner_id] = '';
        }
    }
    return $cache[$owner_id];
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
    $label = !empty($c['visitor']) ? t('chat.visitors') : chat_e(bumperchat_plate_label((string) $c['name']));
    $preview = $pending_status === 'expired' && ($last['message'] ?? '') === '' ? t_plain('pending.expired_preview') : chat_preview($last['message'] ?? '');
    $show_title = empty($last['mine']) && !chat_title_redundant($last['title'] ?? '', $last['message'] ?? '');
    $partner = (!empty($c['visitor']) || !empty($c['deleted']) || $is_pending || empty($c['wid'])) ? null : (db_3wordid_get((int) $c['wid']) ?: null);
    $cr_car = $partner ? sender_list_badges($partner, $own_user_ids) : '';
    // the first name of the other plate's owner, when they gave one (helps to remember who it is)
    $partner_name = $partner ? bc_partner_first_name((int) ($partner['user_id'] ?? 0), $own_user_ids) : '';
    $cr_person = $partner_name !== '' ? '<span class="cr-person" style="flex:0 100 auto;min-width:3em;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:14px;color:#5f6b7a">' . bc_e($partner_name) . '</span>' : '';
    $avatar = (!empty($c['visitor']) || !empty($c['deleted'])) ? chat_visitor_avatar() : chat_avatar_for($c['name'], $c['wid'], $photo_ids);
    $unread = (int) ($c['unread'] ?? 0);
    $out = '<li class="cr-item"><a class="chat-row' . ($unread > 0 ? ' unread' : '') . '" href="' . chat_e($href) . '">'
        . $avatar
        . '<span class="cr-main"><span class="cr-top"><span class="cr-who"><span class="cr-name"' . ($cr_person !== '' ? ' style="flex-shrink:0"' : '') . '>' . $label . '</span>' . $cr_person . $cr_car;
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

// Plate-only accounts (and Bumperchat logins) live here; this page never links to the main-site list.
bumperchat_mark_session(bumperchat_session_words());

$rows = db_3wordid_list((int) $user['id']);

// The plate they came for (claim.php), and where it stands. Own plate: nothing to say.
$wanted = bumperchat_session_words();
$wanted_state = '';
if ($wanted !== '') {
    $mine = false;
    foreach ($rows as $r) {
        if (strtolower(trim($r['threeword'])) === $wanted) { $mine = true; break; }
    }
    if (!$mine) {
        $wanted_state = db_3wordid_exists_status($wanted) !== null ? 'taken' : 'free';
    }
}

// One group per own plate: its billing pills and its conversations (newest first)
$bc_groups = [];
$bc_partner_wids = [];
$total = 0;
foreach ($rows as $r) {
    $convs = bc_plate_conversations((int) $r['id'], (int) $user['id']);
    $bc_groups[] = ['row' => $r, 'conversations' => $convs];
    $total += count($convs);
    foreach ($convs as $c) {
        if (!empty($c['wid'])) { $bc_partner_wids[] = (int) $c['wid']; }
    }
}
$bc_photo_ids = db_3wordid_photo_ids($bc_partner_wids);
// Pending messages sent from a plate that is not listed here (e.g. removed since) stay reachable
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
    $total += count($bc_other_pending);
}

$single = count($rows) === 1 ? (string) $rows[0]['threeword'] : '';
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('bc.chat_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <?php echo lang_head_tags(); ?>
    <link rel="stylesheet" href="<?php echo chat_asset('../css/chat.css'); ?>">
    <link rel="stylesheet" href="../css/bumperchat.css?v=19">
</head>
<body class="chat-body bc-lm">
<?php
  // No "My chats" icon here: this is My chats. The compose icon starts a new message.
  echo chat_topbar(array(
      // "Log out" instead of "Back to the homepage", keeping the back chevron
      'back'    => array('logout.php', t_plain('bc.logout'), t_plain('bc.logout')),
      'avatar'  => $single !== '' ? chat_avatar($single) : '',
      'name'    => $single !== '' ? bc_e($single) : t('bc.chat_h1'),
      // the name given at sign-up (when there is one) in front of the conversation count, under the plate
      'sub'     => ($single !== '' && account_holder_name($user) !== '' ? bc_e(account_holder_name($user)) . ' · ' : '') . t_n('chat.conversations', $total),
      'actions' => bumperchat_settings_button() . chat_tb_button('compose.php', 'compose', t_plain('chat.new_message')),
  ));
?>
<div class="chat-app">

    <main class="chat-scroll plain">
        <?php if ($wanted_state !== ''): ?>
        <div class="bc-lm-note">
            <p><?php echo t_raw('bc.wanted_' . $wanted_state . '_p', ['words' => bc_e($wanted)]); ?></p>
            <?php if ($wanted_state === 'taken'): ?>
                <a class="bc-lm-btn" href="<?php echo bc_e(bumperchat_plate_chat_url($wanted)); ?>"><?php echo t('bc.send_message'); ?></a>
                <?php echo bumperchat_dispute_link($wanted); ?>
            <?php else: ?>
                <a class="bc-lm-btn" href="claim.php?words=<?php echo rawurlencode($wanted); ?>"><?php echo t('bc.claim_now'); ?></a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php foreach ($bc_groups as $g):
            $r = $g['row'];
            $convs = $g['conversations'];
            $bill = plate_access_state($r);
            $days = plate_days_remaining($r);
            $expired = $bill === 'expired';
            $pay_href = 'pay.php?words=' . rawurlencode($r['threeword']);
            $pills = ((int) $r['enabled'] !== 1) || ($bill === 'trial' && $days !== null) || ($bill === 'paid' && !empty($r['paid_until'])) || $expired;
            if ($pills || count($rows) > 1): ?>
        <div class="bc-lm-head">
            <?php if (count($rows) > 1): ?><span class="bc-lm-plate"><?php echo bc_e(bumperchat_plate_label((string) $r['threeword'])); ?></span><?php endif; ?>
            <?php if ((int) $r['enabled'] !== 1): ?><span class="bc-lm-pill"><?php echo t('bc.off'); ?></span><?php endif; ?>
            <?php if ($bill === 'trial' && $days !== null): ?><span class="bc-lm-pill is-trial"><?php echo t('bc.trial_days', ['n' => (int) $days]); ?></span><?php endif; ?>
            <?php if ($bill === 'paid' && !empty($r['paid_until'])): ?><span class="bc-lm-pill"><?php echo t('bc.paid_until', ['date' => bc_e(substr((string) $r['paid_until'], 0, 10))]); ?></span><?php endif; ?>
            <?php if ($expired): ?>
                <span class="bc-lm-pill is-due"><?php echo t('bc.expired_h'); ?></span>
                <a class="bc-lm-btn" href="<?php echo bc_e($pay_href); ?>"><?php echo t('bc.pay_now'); ?></a>
            <?php endif; ?>
        </div>
            <?php endif; ?>
            <?php if ($convs): ?>
        <ul class="chat-list">
            <?php foreach ($convs as $c):
                // Expired plate: the owner is sent to pay (as 3wid_list_messages.php does), messages are kept
                $href = $expired ? $pay_href : bc_conversation_href((int) $r['id'], $c);
                echo bc_conversation_row($c, $href, $bc_photo_ids, [(int) $user['id']]);
            endforeach; ?>
        </ul>
            <?php endif; ?>
        <?php endforeach; ?>

        <?php if ($bc_other_pending): ?>
        <ul class="chat-list">
            <?php foreach ($bc_other_pending as $c) {
                echo bc_conversation_row($c, bc_conversation_href(0, $c), $bc_photo_ids, [(int) $user['id']]);
            } ?>
        </ul>
        <?php endif; ?>

        <?php if ($total === 0): ?>
        <p class="bc-lm-empty"><?php echo t('bc.no_messages'); ?></p>
        <?php endif; ?>
    </main>
</div>
<script src="<?php echo chat_asset('../js/chat.js'); ?>"></script>
</body>
</html>
