<?php
// Old address of "My chats". The list now lives in list_messages.php (same look as the
// 3wordID list, in its own Bumperchat page); this keeps bookmarks, emails and the shared
// 3wordID pages that still send a Bumperchat session to bumperchat/chat.php working.

$qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Location: list_messages.php' . ($qs !== '' ? '?' . $qs : ''));
exit;
