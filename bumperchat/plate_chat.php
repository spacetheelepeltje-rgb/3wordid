<?php
// Visitor plate chat: the chat for one licence plate, opened straight from the start-page
// search box ("Send a message"). No login needed to get here or to type a message.
//
// Send, visitor not logged in: above the composer appears
//   [Create account]  Click send again to send anonymously
//   - send pressed again: the message goes to the plate as the anonymous visitor (registered plate:
//     normal chat message; unregistered plate: pending_messages, delivered when claimed).
//   - create account: the typed message is kept in the session (outbox); the visitor enters
//     their OWN plate and signs up (claim.php -> claim_register.php: Google, password only, or
//     email + password); the message is then sent from the new account and the visitor lands
//     on My chats (list_messages.php).
// Logged-in users send straight away, from their own 3WordID when they have one.
// Messages this browser sent are shown as bubbles (kept in the session per plate).

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/chat.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$user = current_user_from_session($conn);
$raw = (string) ($_POST['words'] ?? $_GET['words'] ?? $_GET['threewords'] ?? $_GET['plate'] ?? '');
$target = bumperchat_chat_target($raw);
if (!$target['ok']) {
    header('Location: index.php');
    exit;
}
$words = $target['words'];
$target['display'] = bumperchat_plate_display_dashes($target); // dashes of the country, also when not typed
$self = bumperchat_plate_chat_url($words);

$claimed = db_3wordid_get_threeword($words);
$claimed = (is_array($claimed) && !empty($claimed['id'])) ? $claimed : null;
usage_note_wid($claimed);
$inactive = $claimed && (int) ($claimed['enabled'] ?? 1) !== 1;
$closed = $claimed && function_exists('chat_is_closed') && chat_is_closed($claimed)
    && !($user && (int) ($claimed['user_id'] ?? 0) === (int) $user['id']);

$error = (string) ($_SESSION['bc_plate_chat_error'] ?? '');
unset($_SESSION['bc_plate_chat_error']);
$draft = (string) ($_SESSION['chat_draft'] ?? '');
unset($_SESSION['chat_draft']);
$ask = false;
// Back from the create-account steps: the unsent draft is in the box again (and not kept twice).
$waiting = bumperchat_outbox_get();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $waiting !== null && (string) $waiting['words'] === $words) {
    if ($draft === '') {
        $draft = (string) $waiting['message'];
    }
    bumperchat_outbox_clear();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $message = trim((string) ($_POST['message'] ?? ''));
    $choice = (string) ($_POST['choice'] ?? '');
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
        $draft = $message;
    } elseif ($message === '') {
        $error = 'chat.err_empty';
    } elseif (!$user && $choice === '' && (string) ($_POST['asked'] ?? '') !== '1') {
        // Not logged in and send pressed the first time: offer "Create account" (no-JS path;
        // with JS the choice is shown before posting). Send pressed again (asked=1) sends anonymously.
        $ask = true;
        $draft = $message;
    } elseif (!$user && $choice === 'register') {
        // Create account: the draft waits in the session while the visitor enters their OWN
        // plate and signs up (claim flow); it is sent from the new account afterwards.
        bumperchat_outbox_set($target, $message, true);
        bumperchat_outbox_start_create();
        header('Location: claim.php', true, 303);
        exit;
    } else {
        // anonymous, or logged in: a draft kept for "Create account" must not go out a second time
        bumperchat_outbox_clear();
        $res = bumperchat_plate_chat_send($target, $message, $user);
        if (!empty($res['ok'])) {
            bumperchat_plate_chat_log($words, [
                'message' => $message,
                'time' => time(),
                'pending' => !empty($res['pending']),
                'anon' => bumperchat_sender_wid($user)['id'] < 1,
            ]);
            // anonymous: back to the start page with "Message sent"; logged in: stay in the chat
            header('Location: ' . ($user ? $self : 'index.php?sent=1'), true, 303);
            exit;
        }
        $error = (string) ($res['error'] ?? '');
        $draft = $message;
    }
}

$sent = bumperchat_plate_chat_log($words);
$ask_js = !$user && !$inactive && !$closed;
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo bc_e($target['display']); ?> · Bumperchat.com</title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <?php echo lang_head_tags(); ?>
    <link rel="stylesheet" href="<?php echo chat_asset('../css/chat.css'); ?>">
    <link rel="stylesheet" href="../css/bumperchat.css?v=18">
</head>
<body class="chat-body bc-plate-chat">
<?php
  echo chat_topbar(array(
      'back'    => array('index.php', t_plain('tb.back_home'), t_plain('tb.back_home')),
      'avatar'  => chat_avatar($target['display']),
      'name'    => bc_e($target['display']),
      // make + colour of a Dutch car (stored at registration), unless it is your own plate
      'badge'   => $claimed ? car_topbar_badge($claimed, $user ? array((int) $user['id']) : array()) : '',
      'actions' => $user ? chat_tb_button('list_messages.php', 'list', t_plain('bc.my_chats')) : '',
  ));
?>
<div class="chat-app">
    <main class="chat-scroll" data-scroll="end">
        <?php if (!$claimed): ?>
        <div class="pill-wrap"><span class="pill info" role="status"><?php echo t('bc.pending_notice'); ?></span></div>
        <?php endif; ?>
        <?php foreach ($sent as $m): ?>
        <div class="row out first">
            <div class="bubble">
                <div class="b-text"><?php echo chat_text((string) ($m['message'] ?? '')); ?></div>
                <div class="b-meta"><time><?php echo bc_e(date('H:i', (int) ($m['time'] ?? time()))); ?></time><?php echo chat_icon('tick'); ?></div>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if ($error !== ''): ?>
        <div class="pill-wrap"><span class="pill info" role="alert"><?php echo t($error); ?></span></div>
        <?php endif; ?>
        <?php if ($inactive): ?>
        <div class="pill-wrap"><span class="pill info" role="status"><?php echo t('bc.plate_chat_inactive'); ?></span></div>
        <?php elseif ($closed): ?>
        <div class="pill-wrap"><span class="pill info closed-note" role="status"><?php echo t('access.closed_note'); ?></span></div>
        <?php endif; ?>
    </main>

    <?php if (!$inactive && !$closed): ?>
    <form class="composer" id="pcForm" method="post" action="<?php echo bc_e($self); ?>" autocomplete="off">
        <div class="pc-choice" id="pcChoice"<?php echo $ask ? '' : ' hidden'; ?>>
            <button type="submit" name="choice" value="register" class="btn btn-primary pc-create"><?php echo t('bc.register_reply'); ?></button>
            <span class="pc-again"><?php echo t('bc.send_again_anon'); ?></span>
        </div>
        <input type="hidden" name="asked" id="pcAsked" value="<?php echo $ask ? '1' : ''; ?>">
        <div class="c-row">
            <div class="c-box">
                <textarea name="message" id="message" class="c-text" rows="1" maxlength="5000" placeholder="<?php echo bc_e(t_plain('chat.type_message')); ?>" aria-label="<?php echo bc_e(t_plain('msg.message_label')); ?>" autofocus><?php echo bc_e($draft); ?></textarea>
            </div>
            <button type="submit" id="pcSend" class="send" aria-label="<?php echo bc_e(t_plain('common.send')); ?>" title="<?php echo bc_e(t_plain('common.send')); ?>"><?php echo chat_icon('send'); ?></button>
        </div>
        <input type="hidden" name="words" value="<?php echo bc_e($words); ?>">
        <?php echo bumperchat_csrf_field(); ?>
    </form>
    <?php endif; ?>
</div>
<script src="<?php echo chat_asset('../js/chat.js'); ?>"></script>
<?php if ($ask_js): ?>
<script>
    // Visitor: pressing send first shows [Create account] and "Click send again to send anonymously".
    (function () {
        var form = document.getElementById('pcForm');
        var send = document.getElementById('pcSend');
        var choice = document.getElementById('pcChoice');
        var asked = document.getElementById('pcAsked');
        var text = document.getElementById('message');
        if (!form || !send || !choice || !text) return;
        form.addEventListener('submit', function (e) {
            if (e.submitter && e.submitter !== send) return; // a choice button
            if (choice.hidden) {
                e.preventDefault();
                if ((text.value || '').trim() === '') { text.focus(); return; }
                choice.hidden = false;
                if (asked) asked.value = '1'; // the next press of send goes out anonymously
            }
        });
        text.addEventListener('input', function () {
            if (!choice.hidden) {
                choice.hidden = true;
                if (asked) asked.value = '';
            }
        });
    })();
</script>
<?php endif; ?>
</body>
</html>
