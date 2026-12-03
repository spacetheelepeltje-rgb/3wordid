<?php
/**
 * Small outgoing-mail helper for 3WordID.
 *
 * There is no Composer or PHPMailer in this repo, so this talks SMTP itself
 * (EHLO, optional STARTTLS or SMTPS, AUTH LOGIN, plain-text UTF-8 body).
 * Settings live only in the gitignored login/config.php — see
 * login/smtp.example.php for placeholders. Never commit real values.
 *
 *   define('SMTP_HOST', 'smtp.example.com');
 *   define('SMTP_PORT', 587);
 *   define('SMTP_USER', 'user@example.com');
 *   define('SMTP_PASS', 'your-password');
 *   define('SMTP_FROM', 'noreply@3wordid.com');
 *   define('SMTP_ENCRYPTION', 'tls'); // tls (587), ssl (465), or none
 *   define('SMTP_FROM_NAME', '3WordID'); // optional
 *
 * If SMTP is not configured, mailer_send() logs that and returns false.
 * It does not fall back to PHP mail() (reset mail should not disappear into
 * a local queue with no way to see it). Recipients, subjects and bodies are
 * never written to the log.
 */

function mailer_configured(): bool
{
    foreach (['SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM'] as $name) {
        if (!defined($name) || trim((string) constant($name)) === '') {
            return false;
        }
    }
    $from = trim((string) SMTP_FROM);
    return (bool) filter_var($from, FILTER_VALIDATE_EMAIL);
}

/** tls, ssl, or none. Defaults from the port when SMTP_ENCRYPTION is not set. */
function mailer_encryption(): string
{
    if (defined('SMTP_ENCRYPTION')) {
        $enc = strtolower(trim((string) SMTP_ENCRYPTION));
        if ($enc === 'starttls') {
            $enc = 'tls';
        }
        if (in_array($enc, ['tls', 'ssl', 'none'], true)) {
            return $enc;
        }
    }
    if (!defined('SMTP_PORT')) {
        return 'tls';
    }
    $port = (int) SMTP_PORT;
    if ($port === 465) {
        return 'ssl';
    }
    if ($port === 587) {
        return 'tls';
    }
    return 'none';
}

function mailer_from_address(): string
{
    return defined('SMTP_FROM') ? trim((string) SMTP_FROM) : '';
}

function mailer_from_header(): string
{
    $addr = mailer_from_address();
    $name = defined('SMTP_FROM_NAME') ? trim((string) SMTP_FROM_NAME) : '3WordID';
    if ($name === '') {
        return $addr;
    }
    if (preg_match('/[^\x20-\x7E]/', $name)) {
        $name = '=?UTF-8?B?' . base64_encode($name) . '?=';
    }
    return $name . ' <' . $addr . '>';
}

/**
 * Send a plain-text UTF-8 message. Returns true only when the SMTP server
 * accepted it. Never logs the recipient or the body.
 */
function mailer_send(string $to, string $subject, string $body): bool
{
    $to = strtolower(trim($to));
    if (!mailer_configured() || !filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
        if (!mailer_configured()) {
            error_log('mailer: SMTP is not configured; message not sent');
        }
        return false;
    }
    $subject = str_replace(["\r", "\n"], '', $subject);
    if ($subject === '') {
        return false;
    }
    if (preg_match('/[^\x20-\x7E]/', $subject)) {
        $subject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    }
    $body = str_replace("\r\n", "\n", $body);
    $body = str_replace("\n", "\r\n", $body);
    $from = mailer_from_address();
    $headers = 'From: ' . mailer_from_header() . "\r\n"
        . 'Reply-To: ' . $from . "\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . 'Content-Transfer-Encoding: 8bit';
    $data = 'To: ' . $to . "\r\nSubject: " . $subject . "\r\n" . $headers . "\r\n\r\n" . $body;
    try {
        return mailer_smtp_send($from, $to, $data);
    } catch (Throwable $e) {
        error_log('mailer: send failed');
        return false;
    }
}

/** @return resource|false */
function mailer_smtp_connect()
{
    $host = trim((string) SMTP_HOST);
    $port = (int) SMTP_PORT;
    $enc = mailer_encryption();
    if ($host === '' || $port < 1) {
        return false;
    }
    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!is_resource($fp)) {
        error_log('mailer: could not connect');
        return false;
    }
    stream_set_timeout($fp, 15);
    return $fp;
}

function mailer_smtp_read($fp): string
{
    $out = '';
    while (($line = fgets($fp, 2048)) !== false) {
        $out .= $line;
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    return $out;
}

function mailer_smtp_cmd($fp, string $cmd, string $ok_prefix): bool
{
    fwrite($fp, $cmd . "\r\n");
    $resp = mailer_smtp_read($fp);
    return $resp !== '' && strpos($resp, $ok_prefix) === 0;
}

function mailer_smtp_send(string $from, string $to, string $data): bool
{
    $fp = mailer_smtp_connect();
    if (!is_resource($fp)) {
        return false;
    }
    $ok = false;
    try {
        $greet = mailer_smtp_read($fp);
        if (strpos($greet, '2') !== 0) {
            return false;
        }
        $ehlo = '3wordid.com';
        if (!mailer_smtp_cmd($fp, 'EHLO ' . $ehlo, '2')) {
            return false;
        }
        if (mailer_encryption() === 'tls') {
            if (!mailer_smtp_cmd($fp, 'STARTTLS', '2')) {
                return false;
            }
            $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            if (!@stream_socket_enable_crypto($fp, true, $crypto)) {
                error_log('mailer: STARTTLS failed');
                return false;
            }
            if (!mailer_smtp_cmd($fp, 'EHLO ' . $ehlo, '2')) {
                return false;
            }
        }
        if (!mailer_smtp_cmd($fp, 'AUTH LOGIN', '3')) {
            return false;
        }
        if (!mailer_smtp_cmd($fp, base64_encode((string) SMTP_USER), '3')) {
            return false;
        }
        if (!mailer_smtp_cmd($fp, base64_encode((string) SMTP_PASS), '2')) {
            return false;
        }
        if (!mailer_smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', '2')) {
            return false;
        }
        if (!mailer_smtp_cmd($fp, 'RCPT TO:<' . $to . '>', '2')) {
            return false;
        }
        if (!mailer_smtp_cmd($fp, 'DATA', '3')) {
            return false;
        }
        $payload = preg_replace('/^\./m', '..', $data);
        fwrite($fp, $payload . "\r\n.\r\n");
        $resp = mailer_smtp_read($fp);
        $ok = ($resp !== '' && strpos($resp, '2') === 0);
        mailer_smtp_cmd($fp, 'QUIT', '2');
    } finally {
        fclose($fp);
    }
    return $ok;
}
