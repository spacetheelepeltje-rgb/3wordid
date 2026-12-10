<?php
// Old "Register for a reply" page. "Create account" in a visitor plate chat now goes through the
// claim flow (claim.php: the visitor's OWN plate first, then Google, password only, or email +
// password in claim_register.php). Old links and bookmarks end up there with the draft kept.

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

if (bumperchat_outbox_get() === null) {
    header('Location: index.php');
    exit;
}
$user = current_user_from_session($conn);
if ($user) {
    $url = bumperchat_outbox_deliver_after_login($user);
    header('Location: ' . ($url !== '' ? $url : 'list_messages.php'));
    exit;
}
bumperchat_outbox_start_create();
header('Location: claim.php');
exit;
