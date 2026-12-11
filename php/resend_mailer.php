<?php
/**
 * Resend transactional email helper for Bumperchat and 3WordID.
 *
 * Standalone: plain PHP + curl, no Composer and no third-party libraries.
 * Talks to the official Resend REST API:
 *   POST https://api.resend.com/emails
 *   Authorization: Bearer <RESEND_API_KEY>
 *   Content-Type: application/json
 *   { "from": "Name <noreply@example.com>", "to": ["user@example.com"],
 *     "subject": "...", "text": "...", "html": "...", "reply_to": "..." }
 *
 * Why php/resend_mailer.php and resend_mailer_* names: php/mailer.php already
 * exists. It is the SMTP mailer used by password reset and already defines
 * mailer_configured() and mailer_send(): bool. Reusing those names would clash
 * with it, so this helper uses its own file and the resend_mailer_ prefix.
 *
 * Settings live only in the gitignored login/config.php (see
 * login/resend.example.php). Never commit real values:
 *   define('RESEND_API_KEY', 're_...');
 *   define('MAIL_FROM', 'noreply@bumperchat.com');   // or RESEND_FROM
 *   define('MAIL_FROM_NAME', 'Bumperchat');          // optional
 *
 * Usage from any page that loads login/config.php:
 *   require_once __DIR__ . '/../php/resend_mailer.php';
 *   $r = resend_mailer_send('user@example.com', 'Subject', "Plain text body");
 *   if (!$r['ok']) { ... $r['error'] ... }
 *   // options: 'html', 'from', 'from_name', 'reply_to', 'timeout'
 *
 * The API key and the recipient address are never logged or put in error texts.
 */

const RESEND_MAILER_ENDPOINT = 'https://api.resend.com/emails';

/** API key from login/config.php, or '' when not set. */
function resend_mailer_api_key(): string
{
    return defined('RESEND_API_KEY') ? trim((string) RESEND_API_KEY) : '';
}

/** Sender address: MAIL_FROM, else RESEND_FROM, else ''. */
function resend_mailer_from_address(): string
{
    foreach (['MAIL_FROM', 'RESEND_FROM'] as $name) {
        if (defined($name) && trim((string) constant($name)) !== '') {
            return trim((string) constant($name));
        }
    }
    return '';
}

/** True when RESEND_API_KEY and MAIL_FROM (or RESEND_FROM) are defined and non-empty. */
function resend_mailer_configured(): bool
{
    return resend_mailer_api_key() !== '' && resend_mailer_from_address() !== '';
}

function resend_mailer_has_crlf($value): bool
{
    return is_string($value) && preg_match('/[\r\n]/', $value) === 1;
}

/**
 * "Name <email>" when a name is given, otherwise just the address.
 * Quotes the name when it contains characters that are special in a header.
 */
function resend_mailer_format_from(string $address, string $name = ''): string
{
    $address = trim($address);
    $name = trim($name);
    if ($name === '') {
        return $address;
    }
    if (preg_match('/[",<>@\\\\;:]/u', $name)) {
        $name = '"' . addcslashes($name, '"\\') . '"';
    }
    return $name . ' <' . $address . '>';
}

/**
 * Validate input and build the JSON body for Resend.
 * Returns ['ok' => bool, 'payload' => ?array, 'error' => ?string].
 * Pure: makes no network call, so tests can check every case.
 */
function resend_mailer_build_payload(string $to, string $subject, string $text_body, array $opts = []): array
{
    $fail = static function (string $error): array {
        return ['ok' => false, 'payload' => null, 'error' => $error];
    };

    $to = trim($to);
    if ($to === '' || resend_mailer_has_crlf($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return $fail('invalid recipient address');
    }

    if (resend_mailer_has_crlf($subject)) {
        return $fail('invalid subject');
    }
    $subject = trim($subject);
    if ($subject === '') {
        return $fail('empty subject');
    }

    $from = isset($opts['from']) && trim((string) $opts['from']) !== ''
        ? trim((string) $opts['from'])
        : resend_mailer_from_address();
    $from_name = array_key_exists('from_name', $opts)
        ? (string) $opts['from_name']
        : (defined('MAIL_FROM_NAME') ? (string) MAIL_FROM_NAME : '');
    if (resend_mailer_has_crlf($from) || resend_mailer_has_crlf($from_name)) {
        return $fail('invalid sender');
    }
    // Allow a caller to pass "Name <email>" as 'from' directly.
    if (preg_match('/^(.*)<([^<>]+)>$/', $from, $m)) {
        $from = trim($m[2]);
        if (!array_key_exists('from_name', $opts) && trim($m[1]) !== '') {
            $from_name = trim($m[1], " \t\"");
        }
    }
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return $fail('invalid or missing sender address');
    }

    $reply_to = isset($opts['reply_to']) ? trim((string) $opts['reply_to']) : '';
    if ($reply_to !== '' && (resend_mailer_has_crlf($opts['reply_to']) || !filter_var($reply_to, FILTER_VALIDATE_EMAIL))) {
        return $fail('invalid reply-to address');
    }

    $html = isset($opts['html']) ? (string) $opts['html'] : '';
    if ($text_body === '' && $html === '') {
        return $fail('empty body');
    }

    $payload = [
        'from' => resend_mailer_format_from($from, $from_name),
        'to' => [$to],
        'subject' => $subject,
    ];
    if ($text_body !== '') {
        $payload['text'] = $text_body;
    }
    if ($html !== '') {
        $payload['html'] = $html;
    }
    if ($reply_to !== '') {
        $payload['reply_to'] = $reply_to;
    }
    return ['ok' => true, 'payload' => $payload, 'error' => null];
}

/**
 * Default HTTP transport (curl). Returns ['status' => int, 'body' => string, 'error' => string].
 * A test transport passed as $opts['transport'] must return the same shape.
 */
function resend_mailer_http_post(string $url, array $headers, string $json, int $timeout): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => '', 'error' => 'curl extension not available'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min($timeout, 5),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch);
    curl_close($ch);
    if ($body === false || $errno !== 0) {
        // curl error text never contains the request headers.
        return ['status' => 0, 'body' => '', 'error' => 'network error (curl ' . $errno . ')'];
    }
    return ['status' => $status, 'body' => (string) $body, 'error' => ''];
}

/**
 * Send one email through Resend.
 * Returns ['ok' => bool, 'id' => ?string, 'error' => ?string].
 * $opts: 'html', 'from', 'from_name', 'reply_to', 'timeout' (seconds, default 10),
 *        'transport' (callable, tests only). Tests may also set
 *        $GLOBALS['resend_mailer_test_transport'] to intercept calls made by
 *        other code (for example send_3wid_list_email()).
 */
function resend_mailer_send(string $to, string $subject, string $text_body, array $opts = []): array
{
    $fail = static function (string $error): array {
        return ['ok' => false, 'id' => null, 'error' => $error];
    };

    $api_key = resend_mailer_api_key();
    if ($api_key === '') {
        return $fail('Resend is not configured');
    }
    if (resend_mailer_has_crlf($api_key)) {
        return $fail('Resend API key is invalid');
    }

    $built = resend_mailer_build_payload($to, $subject, $text_body, $opts);
    if (!$built['ok']) {
        return $fail((string) $built['error']);
    }
    $json = json_encode($built['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return $fail('could not encode message');
    }

    $timeout = isset($opts['timeout']) ? (int) $opts['timeout'] : 10;
    if ($timeout < 1 || $timeout > 60) {
        $timeout = 10;
    }
    $headers = [
        'Authorization: Bearer ' . $api_key,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    $transport = 'resend_mailer_http_post';
    if (isset($opts['transport']) && is_callable($opts['transport'])) {
        $transport = $opts['transport'];
    } elseif (isset($GLOBALS['resend_mailer_test_transport']) && is_callable($GLOBALS['resend_mailer_test_transport'])) {
        $transport = $GLOBALS['resend_mailer_test_transport']; // tests only
    }

    try {
        $res = $transport(RESEND_MAILER_ENDPOINT, $headers, $json, $timeout);
    } catch (Throwable $e) {
        return $fail('request failed');
    }
    if (!is_array($res)) {
        return $fail('request failed');
    }
    $status = (int) ($res['status'] ?? 0);
    $body = (string) ($res['body'] ?? '');
    if ($status === 0) {
        $err = trim((string) ($res['error'] ?? ''));
        return $fail($err !== '' ? resend_mailer_scrub($err, $api_key, $to) : 'no response from Resend');
    }

    $decoded = json_decode($body, true);
    if ($status >= 200 && $status < 300) {
        $id = is_array($decoded) && isset($decoded['id']) ? (string) $decoded['id'] : '';
        return ['ok' => true, 'id' => $id !== '' ? $id : null, 'error' => null];
    }

    $msg = '';
    if (is_array($decoded)) {
        $msg = trim((string) ($decoded['message'] ?? ''));
        $name = trim((string) ($decoded['name'] ?? ''));
        if ($name !== '' && $msg !== '') {
            $msg = $name . ': ' . $msg;
        } elseif ($name !== '') {
            $msg = $name;
        }
    }
    $error = 'Resend HTTP ' . $status . ($msg !== '' ? ' - ' . $msg : '');
    return $fail(resend_mailer_scrub($error, $api_key, $to));
}

/** Remove the API key and the recipient address from an error text. */
function resend_mailer_scrub(string $text, string $api_key, string $to): string
{
    if ($api_key !== '') {
        $text = str_replace($api_key, '[key]', $text);
    }
    $to = trim($to);
    if ($to !== '') {
        $text = str_ireplace($to, '[recipient]', $text);
    }
    return substr($text, 0, 300);
}
