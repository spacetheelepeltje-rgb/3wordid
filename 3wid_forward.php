<?php
  require_once 'php/functions.php';
  require_once 'login/config.php';

  // Bumperchat context: "home" and "login" stay inside /bumperchat/ (see docs/BUMPERCHAT.md)
  if (($_GET['from'] ?? $_POST['from'] ?? '') === 'bumperchat') { bumperchat_ctx_remember(); }
  if (bumperchat_active()) { $main_url = 'bumperchat/index.php'; }
  
  $threewords="";
  
  $client_ip = get_client_ip();

  if(isset($_POST["threewords"])) {
	  $threewords = trim($_POST["threewords"]);
	} elseif(isset($_GET["threewords"])) {
		 $threewords = $_GET["threewords"]; 
	} else { 
	     header('location:' . $main_url); 
	     die('sent do mainurl'); 
	     
	}
	
  if(trim($threewords)=="") {
		error_log('empty threewords from ip ' . $client_ip);	
		header('location:' . $main_url); 
		die('sent do mainurl');   
   }
	
   $valid = 1;

   if(strlen($threewords) > 80)  {
	   $valid = 0;
   }

   $threewords = preg_replace('/\s+/x', ' ', $threewords); 

   $exploded = explode(' ',$threewords);

   if(count($exploded) != 3)  {
	   $valid = 0;
	   //error_log('wrong 3wordid ' . $threewords);
	   // Bumperchat: a plate written with dashes ("V-74-DSX") is read as a plate by the plate chat.
	   if (((($_POST['from'] ?? $_GET['from'] ?? '') === 'bumperchat') || bumperchat_active())
	       && function_exists('bumperchat_chat_target') && bumperchat_chat_target($threewords)['ok']) {
	        header('Location: bumperchat/plate_chat.php?plate=' . rawurlencode($threewords));
	        exit;
	   }
	   header('location:' . $main_url); 
	   die('sent do mainurl');   
   }

   $word_row = db_3wordid_get_threeword($threewords);
   usage_note_wid($word_row); // usage logging: a Bumperchat plate counts for Bumperchat

   if($word_row == NULL || $word_row['id']==0) {
        $from_bc = (($_POST['from'] ?? $_GET['from'] ?? '') === 'bumperchat') || bumperchat_active();
        $looks_like_plate = function_exists('car_plate_pattern') && car_plate_pattern($threewords);
        if ($from_bc || $looks_like_plate) {
            // Bumperchat visitors and members: straight to the chat for that plate.
            header('Location: bumperchat/plate_chat.php?words=' . rawurlencode(trim(preg_replace('/\s+/u', ' ', $threewords))));
            exit;
        }
	    error_log('threewords ' . $threewords . ' not found. ip ' . $client_ip);
		header('location:' . $main_url);
		die('sent do mainurl');
   }

   if((int)$word_row['enabled'] !== 1) {
		header('location:3wid_inactive.php?threewords=' . rawurlencode($word_row['threeword']));
		die('switched off');
   }
   
   // Bumperchat: a plate always opens the chat for that plate (visitors included), where the
   // message is typed and sent. No registration or login in between. Only a Bumperchat link
   // (from=bumperchat) or a Bumperchat plate does this: a normal 3wordID opened in a browser
   // that visited Bumperchat keeps its own link-through, message form or notification page.
   $bc_param = (($_POST['from'] ?? $_GET['from'] ?? '') === 'bumperchat');
   if ($bc_param || (bumperchat_active() && bumperchat_is_plate_row($word_row))) {
        header('Location: bumperchat/plate_chat.php?words=' . rawurlencode(strtolower(trim($word_row['threeword']))));
        exit;
   }

   db_3wordid_update_views($word_row['id']);
   

   if(isset($word_row['enabled'])) {
	   if($word_row == NULL) {
			$location = 'location:' . $main_url . '?threewords=' . $threewords;
			header($location);
			die('no match for threeword');   
		}
		
	   if($word_row["emailform"]==1) {
			//error_log('linkthruflag:' . $word_row["linkthruflag"]);
			$location = 'location:3wid_messageform_ext.php?threeword=' . $threewords;
			header($location);
			die('sent do' . $location);
	   }	

	   if($word_row["linkthruflag"]==1) {
			//error_log('linkthruflag:' . $word_row["linkthruflag"]);
			$location = 'location:' . $word_row["linkthru"];
			header($location);
			die('sent do' . $location);
	   }
   
			$location = "location:3wid_notification.php?id=" . $word_row["id"];
		
			header($location);
			die('sent do' . $location);
	   }
   
       error_log('could not forward ip ' . $ip . ' data ' . json_encode($_REQUEST)); 
	   header('location:' . $main_url);  
   

	
?>
