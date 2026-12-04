<?php

  require_once 'php/functions.php';
  require_once 'login/config.php';
  require_once 'php/chat.php';

  error_log('messageform process page');
/*
 * 
 * CREATE TABLE 3wordid_messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255),
    message TEXT,
    creation_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    terms INT CHECK (terms IN (0, 1)),
    ip_address VARCHAR(100),
    status VARCHAR(100),
    UNIQUE (id)
);

*/	 

	// Login comes from the session only (no csrf_token login any more)
	$data = current_user_from_session(get_db_conn());
	
    //error_log('veriables ' . json_encode($_POST) . ' session ' . json_encode($_SESSION));
  
	if($data == NULL) {
	   header('location:' . $main_url);
	   exit;
    } 

	// Consent is given once at signup (3wid_privacy_consent.php); no message without it
	if ((int) ($data['privacy_consent'] ?? 0) !== 1) {
	   header('Location: 3wid_privacy_consent.php');
	   exit;
	}

	// The form must come from our own message page (CSRF protection)
	if (!check_action_token($_POST['action_token'] ?? '')) {
	   error_log('messageform process: missing or wrong action token for user ' . $data['id']);
	   header('location:' . bumperchat_or('3wid_list.php', 'chat.php') . '?message=' . rawurlencode(t_plain('mp.session')));
	   exit;
	}
	  
   $message = trim((string) ($_POST["message"] ?? ''));
 
   // Same form as stored ("Red  Blue Dog" finds "red blue dog")
   $threeword = chat_normalize_words($_POST["threeword"] ?? '');
   // Bumperchat chat view: a licence plate typed as "AB-123-C" becomes its three words (same formatter / validator as the claim flow)
   if (bumperchat_active() && $threeword !== '' && bumperchat_normalize_words($threeword) === '') {
       $plate_words = bumperchat_plate_input_to_words((string) ($_POST["threeword"] ?? ''), (string) ($_POST['country'] ?? ''));
       if ($plate_words !== '') { $threeword = $plate_words; }
   }
   
   
   $from_id = (int) ($_POST["from_id"] ?? 0);

   // Sent from the composer inside a conversation: go back there, not to the message form
   $to_conversation = (($_POST['return'] ?? '') === 'conv');

   // There is no subject field: the title is always the start of the message
   // (a "title" sent by an old, cached form is ignored)
   $title = chat_title_from_message($message);
   
   // The form no longer has its own checkbox: the user's privacy consent (checked above) counts
   $terms = 1;
   
   // message send to a three word id. The user of the ID is known. It has to show up in the ID's message row.
   
   //$new = db_3wordid_mailform_select($id, $email,'unread');
   
   //error_log('message is ' . $message);

   $threeword_data =  db_3wordid_get_threeword($threeword);
   usage_note_wid($threeword_data); // usage logging: a message to a Bumperchat plate counts for Bumperchat

   // The 3WordID to send from has to be one of the user's own
   if(!db_3wordid_owned_by($from_id, $data['id'])) {
	   error_log('messageform process: user ' . $data['id'] . ' tried to send from 3wid ' . $from_id);
	   header('location:' . bumperchat_or('3wid_list.php', 'chat.php') . '?message=' . rawurlencode(t_plain('mp.session')));
	   exit;
   }

   // Unknown recipient, or the placeholder used for anonymous visitors (they have no
   // account, so a reply would never reach them): back to the form with a clear note
   // Also: a switched-off 3WordID, or an empty message.
   // There is no "one message until a reply" limit here: members can chat back and forth.
   // (same rule as the live check in 3wid_recipient_check.php: chat_recipient_error())
   $error = chat_recipient_error($threeword_data);
   // Open / closed chats (php/car_chat.php): a closed chat only talks to 3WordIDs of the same account
   if ($error === '') {
	   $error = chat_access_error(db_3wordid_get($from_id) ?: null, $threeword_data);
   }
   if ($error === '' && $message === '') {
	   $error = 'chat.err_empty';
   }
   if ($error === 'chat.err_recipient' || $error === 'chat.err_inactive' || $error === 'chat.err_closed_in' || $error === 'chat.err_closed_out') {
	   // Keep what was typed, so a typo in the three words doesn't lose the message
	   $_SESSION['chat_draft'] = $message;
   }
   // Unregistered but plate-like 3WordID: offer the pending-message form.
   if ($error === 'chat.err_recipient' && $threeword !== '' && function_exists('car_plate_pattern') && car_plate_pattern($threeword)) {
	   $_SESSION['chat_draft'] = $message;
	   header('Location: bumperchat/pending_send.php?words=' . rawurlencode($threeword) . '&from_id=' . $from_id);
	   exit;
   }
   if ($error === '') {
	   // Spam protection: too many messages in a short time (limits in php/functions.php)
	   $error = db_3wordid_message_rate_error((int) $threeword_data['id'], $from_id);
	   if ($error !== '') {
		   // Keep what was typed, so nothing is lost while waiting
		   $_SESSION['chat_draft'] = $message;
	   }
   }
   $conv_url = ($threeword_data && !chat_is_visitor_wid($threeword_data))
	   ? '3wid_list_messages.php?wid_id=' . $from_id . '&with=' . rawurlencode('w' . (int) $threeword_data['id'])
	   : '3wid_list_messages.php?wid_id=' . $from_id;
   if ($error !== '') {
	   $_SESSION['chat_error'] = $error;
	   $form_url = '3wid_messageform.php?threeword_id=' . $from_id;
	   if (strpos($error, 'chat.err_rate') === 0) {
		   $form_url .= '&threeword=' . rawurlencode($threeword_data['threeword']); // stay with the same recipient
	   } elseif (in_array($error, array('chat.err_recipient', 'chat.err_inactive', 'chat.err_closed_in', 'chat.err_closed_out'), true) && $threeword !== '') {
		   $form_url .= '&threeword=' . rawurlencode(chat_substr($threeword, 0, 80)); // put the words back to correct them
	   }
	   header('location:' . ($to_conversation ? $conv_url : $form_url));
	   exit;
   }

   if($threeword_data) { // valid recipient
		
	try {
		
		error_log('inserting');

	  
	   
	   //error_log(json_encode($_POST));
	   //error_log('inserting mailform message for 3wordid ' . $id . ' message ' . $mailmessage . ' email ' . $email . ' terms ' . $terms);
       //  ($from_id,$to_3wordid,$to_user_id,$title,$message, $terms)
	   // Call the function
	   $insert_result = db_3wordid_messageform_insert($data['id'],$threeword_data['id'],$from_id,$threeword_data['user_id'],$title,$message, $terms);
	   
	   //db_3wordid_update_google_csrf($data['id'],$_SESSION["csrf_token"]);
	   db_3wordid_set_csrf_token($data['id'],$_SESSION["csrf_token"]);
	   
	   //error_log('messages form process csrf_token ' . $_SESSION["csrf_token"]);
		
	   if ($to_conversation) {
		   // Back to the same conversation, scrolled to the newest message
		   $_SESSION['chat_conv_sent'] = $from_id . '|w' . (int) $threeword_data['id'];
		   header('location:' . $conv_url);
		   exit;
	   }

	   // Show the sent message as a chat bubble on the message page (read once there)
	   $_SESSION['chat_sent'] = array('to' => $threeword_data['threeword'], 'title' => (string) $title, 'message' => (string) $message, 'time' => time());
	   header('location:3wid_messageform.php?threeword_id=' . $from_id . '&threeword=' . rawurlencode($threeword_data['threeword']));
	   
	} catch (Exception $e) {
		error_log("Error: " . $e->getMessage());
	}	

} else {
		
		//header('location:' . $main_url . '?message=You can only send new messages when the old one has been read');
}

?>
