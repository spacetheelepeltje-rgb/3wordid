<?php
/**
 * EXAMPLE ONLY — do not fill in a real API key here, and do not rename this
 * file to config.php. Copy the define() lines into the server-only file
 * login/config.php (gitignored) to send mail through Resend
 * (php/resend_mailer.php).
 *
 * Never commit a real Resend API key, never print one in a ticket, log or chat.
 *
 * Setup:
 *  1. Create a free account at https://resend.com.
 *  2. Resend: Domains -> Add Domain -> bumperchat.com (and 3wordid.com if you
 *     want to send from it too). Resend shows DNS records (DKIM TXT, and
 *     SPF/MX for the send subdomain).
 *  3. Yourhosting: add those DNS records exactly as shown for the domain,
 *     then click Verify in Resend.
 *  4. Resend: API Keys -> Create API Key with "Sending access". Paste it below.
 *
 * MAIL_FROM must be an address on a domain verified in Resend.
 * MAIL_FROM_NAME is optional (the name shown as sender).
 * When RESEND_API_KEY and MAIL_FROM are set, the "email my 3WordID list"
 * feature sends through Resend. The SMTP settings in login/smtp.example.php
 * keep working as before when Resend is not set up.
 */

// define('RESEND_API_KEY', 're_PASTE_YOUR_KEY_HERE');
// define('MAIL_FROM', 'noreply@bumperchat.com');
// define('MAIL_FROM_NAME', 'Bumperchat');
