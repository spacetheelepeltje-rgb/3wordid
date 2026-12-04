<?php

  require_once 'php/functions.php';
  require_once 'login/config.php';
  
  $data = current_user_from_session($conn);
 
	if ($data == NULL) {
    header('Location: ' . (bumperchat_active() ? 'bumperchat/login.php?next=chat.php' : 'login/options.php?message=' . rawurlencode(t_plain('common.login_required'))));
    exit;
	}
  
 
  
  if(isset($_GET['wid_id'])) {  
    $threeword_id = $_GET['wid_id'];  
  } else {
    //header('location:' . $main_url);
  }
  
  if(isset($_GET['threeword'])) {  
    $threeword = $_GET['threeword'];  
  } else {
    //header('location:' . $main_url);
  }

  //error_log('list messages 3wid ' . $threeword_id . ' ' . json_encode($data));
  
  $threeword_id = isset($threeword_id) ? (int) $threeword_id : 0;

  // Only the owner of this 3WordID may read its messages
  $owned_3wid = db_3wordid_owned_by($threeword_id, $data['id']);
  usage_note_wid($owned_3wid); // usage logging: a Bumperchat plate counts for Bumperchat
  if (!$owned_3wid) {
    error_log('list messages: user ' . $data['id'] . ' does not own 3wid ' . $threeword_id);
    header('location:' . bumperchat_or('3wid_list.php', 'chat.php'));
    exit;
  }

  // use the name from the database, not from the link
  $threeword = $owned_3wid['threeword'];

  // Bumperchat-billed plates whose trial or paid year has ended: owner is sent to pay.
  // Messages are kept. Visitors can still send; only the owner's chat access is paused.
  if (function_exists('plate_billing_requires_payment') && plate_billing_requires_payment($owned_3wid)) {
    header('Location: bumperchat/pay.php?words=' . rawurlencode((string) $threeword));
    exit;
  }

  $action_token = get_action_token();

  $messages = db_3wordid_list_messages($threeword_id);

  //error_log('messages found ' . json_encode($messages));

  // Messages I sent from this 3WordID (the other half of each conversation)
  $sent_rows = db_3wordid_list_sent($threeword_id, $data['id']);

  $pending_groups = [];
  if (function_exists('pending_conversations_for_sender')) {
      $pending_groups = pending_conversations_for_sender((int) $data['id'], (int) $threeword_id);
  }

  if($messages == NULL && !$sent_rows && !$pending_groups) {
    header('location:' . bumperchat_or('3wid_list.php', 'chat.php')); 
    die(t_plain('lm.none')); 
  }
 
  require_once 'php/chat.php';

  // Message times: only available when the messages table has a creation_date column
  $all_ids = array_merge(array_column((array) $messages, 'id'), array_column($sent_rows, 'id'));
  $dates = db_3wordid_message_dates($all_ids);
  // Read receipts: only when the messages table has a read_at column
  $reads = db_3wordid_message_reads($all_ids);

  // Conversations, one per partner 3WordID, both directions, newest first (see php/chat.php)
  $conversations = chat_conversations((array) $messages, $dates, $sent_rows, $reads);
  if ($pending_groups && function_exists('pending_merge_conversations')) {
      $conversations = pending_merge_conversations($conversations, $pending_groups);
  }
  // Senders who turned "Show my photo in chats" on (the owner here is always logged in)
  $photo_ids = db_3wordid_photo_ids(array_column($conversations, 'wid'));

  // Open conversation: the key must be one of the owner's own conversations
  $with = isset($_GET['with']) ? (string) $_GET['with'] : '';
  $open = ($with !== '' && isset($conversations[$with])) ? $conversations[$with] : null;

  // Opening a conversation marks the messages sent to me in it as read (this 3WordID is mine)
  if ($open !== null && $open['unread'] > 0) {
      if (!empty($open['deleted'])) {
          // Sender 3WordID or account is gone: nothing to match on, mark exactly the messages shown
          $unread_ids = array();
          foreach ($open['items'] as $it) {
              if (!$it['mine'] && $it['read_at'] === null) { $unread_ids[] = (int) $it['id']; }
          }
          db_3wordid_mark_read_ids($threeword_id, $unread_ids);
      } else {
          db_3wordid_mark_read($threeword_id, $open['visitor'] ? CHAT_VISITOR_WID : $open['wid']);
      }
  }

  // The reply just sent from the composer below (3wid_messageform_process.php), once
  $just_sent = false;
  if ($open !== null && !empty($_SESSION['chat_conv_sent']) && $_SESSION['chat_conv_sent'] === $threeword_id . '|' . $open['key']) {
      $just_sent = true;
  }
  unset($_SESSION['chat_conv_sent']);
  // A note from the process script (recipient gone, etc.), once
  $conv_error = '';
  if ($open !== null && !empty($_SESSION['chat_error']) && in_array($_SESSION['chat_error'], array('chat.err_visitor', 'chat.err_recipient', 'chat.err_inactive', 'chat.err_empty', 'chat.err_rate_pair', 'chat.err_rate_recipient', 'chat.err_closed_in', 'chat.err_closed_out', 'pending.limit_reached', 'pending.err_schema', 'pending.err_csrf'), true)) {
      $conv_error = $_SESSION['chat_error'];
      unset($_SESSION['chat_error']);
  }
  if ($open !== null && $conv_error === '' && !empty($_SESSION['pending_error'])) {
      $conv_error = (string) $_SESSION['pending_error'];
      unset($_SESSION['pending_error']);
  }

  // What was typed when a message was held back (rate limit), put back in the box once
  $draft = (string) ($_SESSION['chat_draft'] ?? '');
  unset($_SESSION['chat_draft']);

  $base_url = '3wid_list_messages.php?wid_id=' . (int) $threeword_id;
  $threeword_safe = chat_e($threeword);
  $total = count($conversations);
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo t('lm.title'); ?></title>
    <link rel="icon" type="image/x-icon" href="img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo chat_asset('css/chat.css'); ?>">
</head>
<body class="chat-body">
<?php if ($open === null): ?>
    <?php echo chat_topbar(array(
        'back'    => chat_back_home(true),
        'avatar'  => chat_avatar($threeword),
        'name'    => $threeword_safe,
        'sub'     => t_n('chat.conversations', $total),
        'actions' => chat_tb_button('3wid_messageform.php?threeword_id=' . (int) $threeword_id, 'compose', t_plain('chat.new_message'))
                   . chat_list_button(),
    )); ?>
<div class="chat-app">

    <main class="chat-scroll plain">
        <ul class="chat-list">
        <?php foreach ($conversations as $c):
            $last = $c['items'][count($c['items']) - 1];
            $is_pending = !empty($c['pending']);
            $pending_status = (string) ($c['pending_status'] ?? '');
            $label = $c['visitor'] ? t('chat.visitors') : chat_e($c['name']);
            $preview = $pending_status === 'expired' && ($last['message'] ?? '') === '' ? t_plain('pending.expired_preview') : chat_preview($last['message']);
            $show_title = !$last['mine'] && !chat_title_redundant($last['title'], $last['message']);
            // sender: make + colour (car chat) and the organization name of its account, never for your own
            $cr_car = ($c['visitor'] || !empty($c['deleted']) || $is_pending || empty($c['wid'])) ? '' : sender_list_badges(db_3wordid_get((int) $c['wid']) ?: null, array((int) $data['id']));
        ?>
            <li class="cr-item">
                <a class="chat-row<?php echo $c['unread'] > 0 ? ' unread' : ''; ?>" href="<?php echo chat_e($base_url . '&with=' . rawurlencode($c['key'])); ?>">
                    <?php echo ($c['visitor'] || !empty($c['deleted'])) ? chat_visitor_avatar() : chat_avatar_for($c['name'], $c['wid'], $photo_ids); ?>
                    <span class="cr-main">
                        <span class="cr-top">
                            <span class="cr-who"><span class="cr-name"><?php echo $label; ?></span><?php echo $cr_car; ?><?php if ($pending_status !== ''): ?><span class="cr-status is-<?php echo chat_e($pending_status); ?>"><?php echo t('pending.status_' . $pending_status); ?></span><?php endif; ?></span>
                            <span class="cr-time"><?php echo chat_e(chat_time_label($last['sent_at'])); ?></span>
                        </span>
                        <span class="cr-bottom">
                            <span class="cr-preview"><?php if ($last['mine']): ?><span class="cr-you"><?php echo t('chat.you_prefix'); ?></span> <?php endif; ?><?php if ($show_title): ?><b><?php echo chat_e(chat_preview($last['title'], 40)); ?></b> <?php endif; ?><?php echo chat_e($preview); ?></span>
                            <?php if ($c['unread'] > 0): ?><span class="cr-unread" role="img" title="<?php echo t_n('chat.unread', $c['unread']); ?>" aria-label="<?php echo t_n('chat.unread', $c['unread']); ?>"></span><?php endif; ?>
                        </span>
                    </span>
                </a>
                <?php if (!$is_pending) {
                    // Bin: delete the whole conversation without opening it (same POST as the top bar bin in a conversation)
                    echo chat_row_delete_form((int) $threeword_id, $c['key'], $action_token,
                        t_plain('chat.delete_conversation_with', ['name' => $c['visitor'] ? t_plain('chat.visitors') : (string) $c['name']]),
                        t_plain('chat.confirm_delete_conversation'));
                } ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </main>

<?php else:
    $is_visitor = $open['visitor'];
    $is_deleted = !empty($open['deleted']);
    $is_pending = !empty($open['pending']);
    $pending_status = (string) ($open['pending_status'] ?? '');
    $label = $is_visitor ? t('chat.visitors') : chat_e($open['name']);
    $prev_day = null;
?>
    <?php
    // Inside a conversation "back" goes one step up: the chats of this 3WordID.
    // The list button next to the language menu goes straight to My 3WordIDs.
    echo chat_topbar(array(
        'back'    => array($base_url, t('tb.chats'), t('tb.back_chats', ['words' => $threeword])),
        'avatar'  => ($is_visitor || $is_deleted) ? chat_visitor_avatar() : chat_avatar_for($open['name'], $open['wid'], $photo_ids, '', true),
        'name'    => $label,
        // chat partner: make + colour (car chat) and organization name next to its words (not for your own)
        'badge'   => ($is_visitor || $is_deleted || $is_pending || empty($open['wid'])) ? '' : sender_topbar_badges(db_3wordid_get((int) $open['wid']) ?: null, array((int) $data['id'])),
        'sub'     => $pending_status !== '' ? t('pending.status_' . $pending_status) : t('tb.chatting_as', ['words' => $threeword]),
        'actions' => ($is_pending ? '' : chat_tb_button('3wid_chat_print.php?wid_id=' . (int) $threeword_id . '&with=' . rawurlencode($open['key']), 'print', t_plain('chat.print_title'), 'target="_blank" rel="noopener"')
                   // Delete conversation: everything in it, received and sent (3wid_message_delete.php)
                   . chat_tb_form_button('3wid_message_delete.php', array('do' => 'conversation', 'wid_id' => (int) $threeword_id, 'with' => $open['key'], 'action_token' => $action_token),
                       'trash', t_plain('chat.delete_conversation'), t_plain('chat.confirm_delete_conversation'), 'tb-del'))
                   . chat_list_button(),
    )); ?>
<div class="chat-app">

    <main class="chat-scroll" data-scroll="end" data-refresh="15">
        <?php foreach ($open['items'] as $i => $m):
            $day = chat_day_key($m['sent_at']);
            $new_day = ($day !== '' && $day !== $prev_day);
            if ($new_day):
                $prev_day = $day; ?>
        <div class="pill-wrap"><span class="pill"><?php echo chat_e(chat_day_label($m['sent_at'])); ?></span></div>
        <?php endif; ?>
        <?php
            $side = $m['mine'] ? 'out' : 'in';
            $prev_m = $i > 0 ? $open['items'][$i - 1] : null;
            $first = ($i === 0 || $new_day || $prev_m['mine'] !== $m['mine']);
        ?>
        <div class="row <?php echo $side; ?><?php echo $first ? ' first' : ''; ?>" data-id="<?php echo (int) $m['id']; ?>">
            <div class="bubble">
                <?php if (!chat_title_redundant($m['title'], $m['message']) && !$m['mine']): ?><div class="b-title"><?php echo chat_e($m['title']); ?></div><?php endif; ?>
                <div class="b-text"><?php
                    if ($is_pending && $pending_status === 'expired' && ($m['message'] ?? '') === '') {
                        echo '<em>' . t('pending.expired_body') . '</em>';
                    } else {
                        echo chat_text($m['message']);
                    }
                ?></div>
                <div class="b-meta">
                    <?php if (chat_clock($m['sent_at']) !== ''): ?><time><?php echo chat_e(chat_clock($m['sent_at'])); ?></time><?php endif; ?>
                    <?php if ($is_pending): ?>
                    <?php elseif ($m['mine']): ?>
                    <?php echo (is_string($m['read_at']) && $m['read_at'] !== '') ? chat_icon('ticks') : chat_icon('tick'); ?>
                    <?php // your own message: delete it, also after it has been read (gone for the other person too) ?>
                    <?php echo chat_del_link($m['id'], $action_token, t_plain('common.delete'), t_plain('chat.confirm_delete_own')); ?>
                    <?php else: ?>
                    <?php echo chat_del_link($m['id'], $action_token, t_plain('common.delete'), t_plain('chat.confirm_delete')); ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <footer class="chat-footer"><?php echo $footer; ?></footer>
    </main>

    <?php if ($is_pending && $pending_status === 'waiting'):
        $pending_remaining = 0;
        if (function_exists('pending_remaining') && function_exists('pending_count_toward_limit')) {
            $pending_remaining = pending_remaining(count(array_filter($open['items'], function ($it) {
                return ($it['pending_status'] ?? '') === 'waiting';
            })));
        }
    ?>
        <?php if ($conv_error !== ''): ?><p class="c-note err" role="alert"><?php echo t($conv_error); ?></p><?php endif; ?>
        <?php if ($pending_remaining > 0): ?>
    <form class="composer conv" id="3widForm"<?php echo $just_sent ? ' data-sent="1"' : ''; ?> action="bumperchat/pending_process.php" method="post">
        <input type="hidden" name="from_id" value="<?php echo (int) $threeword_id; ?>">
        <input type="hidden" name="words" value="<?php echo chat_e($open['words'] ?? ''); ?>">
        <input type="hidden" name="country" value="<?php echo chat_e($open['country'] ?? ''); ?>">
        <input type="hidden" name="region" value="<?php echo chat_e($open['region'] ?? ''); ?>">
        <input type="hidden" name="plate" value="<?php echo chat_e($open['plate'] ?? ''); ?>">
        <input type="hidden" name="return" value="conv">
        <p class="c-note"><?php echo t('pending.waiting_hint', ['n' => (string) $pending_remaining]); ?></p>
        <div class="c-row">
            <div class="c-box">
                <textarea name="message" id="message" class="c-text" rows="1" required maxlength="5000" placeholder="<?php echo t('lm.reply', ['name' => $open['name']]); ?>" aria-label="<?php echo t('msg.message_label'); ?>"><?php echo chat_e($draft); ?></textarea>
            </div>
            <button type="submit" id="submitBtn" class="send" aria-label="<?php echo t('common.send'); ?>" title="<?php echo t('common.send'); ?>"><?php echo chat_icon('send'); ?></button>
        </div>
        <input type="hidden" name="action_token" value="<?php echo chat_e($action_token); ?>">
        <?php if (function_exists('bumperchat_csrf_field')) echo bumperchat_csrf_field(); ?>
    </form>
        <?php else: ?>
    <div class="reply-bar"><p class="note" role="note"><?php echo t('pending.limit_reached'); ?></p></div>
        <?php endif; ?>
    <?php elseif ($is_pending && $pending_status === 'expired'): ?>
    <div class="reply-bar"><p class="note" role="note"><?php echo t('pending.expired_hint'); ?></p></div>
    <?php elseif ($is_deleted): ?>
    <div class="reply-bar"><p class="note" role="note"><?php echo t('chat.deleted_no_reply'); ?></p></div>
    <?php elseif (!$is_visitor): ?>
    <form class="composer conv" id="3widForm"<?php echo $just_sent ? ' data-sent="1"' : ''; ?> action="3wid_messageform_process.php" method="post">
        <?php if ($conv_error !== ''): ?><p class="c-note err" role="alert"><?php echo t($conv_error); ?></p><?php endif; ?>
        <input type="hidden" name="from_id" value="<?php echo (int) $threeword_id; ?>">
        <input type="hidden" name="threeword" value="<?php echo chat_e($open['name']); ?>">
        <input type="hidden" name="return" value="conv">
        <div class="c-row">
            <div class="c-box">
                <textarea name="message" id="message" class="c-text" rows="1" required maxlength="5000" placeholder="<?php echo t('lm.reply', ['name' => $open['name']]); ?>" aria-label="<?php echo t('msg.message_label'); ?>"><?php echo chat_e($draft); ?></textarea>
            </div>
            <button type="submit" id="submitBtn" class="send" aria-label="<?php echo t('common.send'); ?>" title="<?php echo t('common.send'); ?>"><?php echo chat_icon('send'); ?></button>
        </div>
        <input type="hidden" name="action_token" value="<?php echo chat_e($action_token); ?>">
    </form>
    <?php else: ?>
    <div class="reply-bar"><p class="note" role="note"><?php echo t('chat.no_reply'); ?></p></div>
    <?php endif; ?>
<?php endif; ?>
</div>
<script src="<?php echo chat_asset('js/chat.js'); ?>"></script>
</body>
</html>
