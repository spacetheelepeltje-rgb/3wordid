<?php
/**
 * Resend email helper (php/resend_mailer.php): configuration, payload building,
 * validation, mocked Resend responses, and send_3wid_list_email() routing.
 * No network calls: every HTTP request goes to a fake transport.
 * Run from the repo root:  php tools/test_mailer.php
 *
 * Constants cannot be undefined again, so configuration cases run in subprocesses.
 */
$fail = 0;
function expect($label, $got, $want) {
    global $fail;
    if ($got !== $want) {
        echo "FAIL $label: got " . var_export($got, true) . ", expected " . var_export($want, true) . "\n";
        $fail++;
    } else {
        echo "ok   $label\n";
    }
}

$case = $argv[1] ?? '';
$root = dirname(__DIR__);

function fake_transport($status, $body, &$calls, $error = '') {
    return function ($url, $headers, $json, $timeout) use ($status, $body, &$calls, $error) {
        $calls[] = ['url' => $url, 'headers' => $headers, 'json' => $json, 'timeout' => $timeout];
        return ['status' => $status, 'body' => $body, 'error' => $error];
    };
}

if ($case === '') {
    // --- configuration cases in subprocesses ---
    foreach ([
        'none' => false,
        'key_only' => false,
        'from_only' => false,
        'empty' => false,
        'mail_from' => true,
        'resend_from' => true,
    ] as $c => $want) {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . " -d display_errors=0 " . escapeshellarg(__FILE__) . ' cfg_' . $c . " 2>/dev/null", $out);
        expect("mailer configured ($c)", trim(implode('', $out)), $want ? 'true' : 'false');
    }

    require_once $root . '/php/resend_mailer.php';
    define('RESEND_API_KEY', 're_test_secret_key_123');
    define('MAIL_FROM', 'noreply@example.com');
    define('MAIL_FROM_NAME', 'Bumperchat');

    // --- payload building ---
    $b = resend_mailer_build_payload('user@example.com', 'Hello', "Line 1\nLine 2");
    expect('plain text payload ok', $b['ok'], true);
    expect('plain text payload', $b['payload'], [
        'from' => 'Bumperchat <noreply@example.com>',
        'to' => ['user@example.com'],
        'subject' => 'Hello',
        'text' => "Line 1\nLine 2",
    ]);
    $b = resend_mailer_build_payload('user@example.com', 'Hello', 'Text', ['html' => '<p>Text</p>']);
    expect('html added', $b['payload']['html'] ?? null, '<p>Text</p>');
    $b = resend_mailer_build_payload('user@example.com', 'Hello', '', ['html' => '<p>Only html</p>']);
    expect('html only: no text key', $b['ok'] && !isset($b['payload']['text']), true);
    $b = resend_mailer_build_payload('user@example.com', 'Hello', 'Text', ['from_name' => '']);
    expect('empty from_name gives bare address', $b['payload']['from'], 'noreply@example.com');
    $b = resend_mailer_build_payload('user@example.com', 'Hello', 'Text', ['from' => 'info@example.org', 'from_name' => 'Info']);
    expect('from + from_name override', $b['payload']['from'], 'Info <info@example.org>');
    $b = resend_mailer_build_payload('user@example.com', 'Hello', 'Text', ['from' => 'Other <other@example.org>']);
    expect('"Name <email>" in from', $b['payload']['from'], 'Other <other@example.org>');
    $b = resend_mailer_build_payload('user@example.com', 'Hello', 'Text', ['from_name' => 'Doe, Jane']);
    expect('special chars in from_name are quoted', $b['payload']['from'], '"Doe, Jane" <noreply@example.com>');
    $b = resend_mailer_build_payload('user@example.com', 'Hello', 'Text', ['reply_to' => 'help@example.com']);
    expect('reply_to added', $b['payload']['reply_to'] ?? null, 'help@example.com');
    $b = resend_mailer_build_payload('user@example.com', 'Jouw 3WordID-lijst — café', 'Tekst');
    expect('UTF-8 subject kept as is', $b['payload']['subject'], 'Jouw 3WordID-lijst — café');

    // --- validation ---
    foreach ([
        'not-an-email' => ['not-an-email', 'S', []],
        'empty recipient' => ['', 'S', []],
        'CRLF in recipient' => ["user@example.com\r\nBcc: x@example.com", 'S', []],
        'CRLF in subject' => ['user@example.com', "S\r\nBcc: x@example.com", []],
        'CRLF in from' => ['user@example.com', 'S', ['from' => "a@example.com\nX: y"]],
        'CRLF in from_name' => ['user@example.com', 'S', ['from_name' => "A\r\nBcc: x"]],
        'CRLF in reply_to' => ['user@example.com', 'S', ['reply_to' => "a@example.com\r\nBcc: x"]],
        'invalid reply_to' => ['user@example.com', 'S', ['reply_to' => 'nope']],
        'invalid from' => ['user@example.com', 'S', ['from' => 'nope']],
        'empty subject' => ['user@example.com', '  ', []],
        'empty body' => ['user@example.com', 'S', []],
    ] as $label => [$to, $subject, $opts]) {
        $body = $label === 'empty body' ? '' : 'Body';
        $calls = [];
        $opts['transport'] = fake_transport(200, '{"id":"x"}', $calls);
        $r = resend_mailer_send($to, $subject, $body, $opts);
        expect("rejected: $label", [$r['ok'], count($calls)], [false, 0]);
    }

    // --- mocked success ---
    $calls = [];
    $r = resend_mailer_send('user@example.com', 'Hello', 'Body', [
        'transport' => fake_transport(200, '{"id":"49a3999c-0ce1-4ea6-ab68-afcd6dc2e794"}', $calls),
    ]);
    expect('200 OK -> ok + id', $r, ['ok' => true, 'id' => '49a3999c-0ce1-4ea6-ab68-afcd6dc2e794', 'error' => null]);
    expect('one request', count($calls), 1);
    expect('endpoint', $calls[0]['url'] ?? '', 'https://api.resend.com/emails');
    expect('bearer header', in_array('Authorization: Bearer re_test_secret_key_123', $calls[0]['headers'] ?? [], true), true);
    expect('json content type', in_array('Content-Type: application/json', $calls[0]['headers'] ?? [], true), true);
    expect('default timeout 10s', $calls[0]['timeout'] ?? 0, 10);
    expect('request body is the payload', json_decode($calls[0]['json'] ?? '', true), [
        'from' => 'Bumperchat <noreply@example.com>', 'to' => ['user@example.com'], 'subject' => 'Hello', 'text' => 'Body',
    ]);
    $calls = [];
    resend_mailer_send('user@example.com', 'Hello', 'Body', ['timeout' => 3, 'transport' => fake_transport(200, '{"id":"a"}', $calls)]);
    expect('custom timeout', $calls[0]['timeout'] ?? 0, 3);

    // --- mocked errors ---
    foreach ([
        401 => '{"statusCode":401,"message":"API key is invalid re_test_secret_key_123","name":"validation_error"}',
        403 => '{"statusCode":403,"message":"The bumperchat.com domain is not verified.","name":"validation_error"}',
        422 => '{"statusCode":422,"message":"Invalid `to` field: user@example.com","name":"validation_error"}',
        429 => '{"statusCode":429,"message":"Too many requests.","name":"rate_limit_exceeded"}',
        500 => 'Internal Server Error',
    ] as $status => $body) {
        $calls = [];
        $r = resend_mailer_send('user@example.com', 'Hello', 'Body', ['transport' => fake_transport($status, $body, $calls)]);
        $err = (string) $r['error'];
        expect("HTTP $status -> not ok", [$r['ok'], $r['id']], [false, null]);
        expect("HTTP $status -> error names status", strpos($err, 'HTTP ' . $status) !== false, true);
        expect("HTTP $status -> no API key in error", stripos($err, 're_test_secret') === false, true);
        expect("HTTP $status -> no recipient in error", stripos($err, 'user@example.com') === false, true);
    }
    $calls = [];
    $r = resend_mailer_send('user@example.com', 'Hello', 'Body', ['transport' => fake_transport(0, '', $calls, 'network error (curl 28)')]);
    expect('network error -> not ok', [$r['ok'], $r['error']], [false, 'network error (curl 28)']);
    $src = file_get_contents($root . '/php/resend_mailer.php');
    expect('curl verifies SSL peer', strpos($src, 'CURLOPT_SSL_VERIFYPEER => true') !== false, true);
    expect('helper never logs', strpos($src, 'error_log') === false, true);

    // --- SMTP mailer untouched ---
    require_once $root . '/php/mailer.php';
    expect('existing SMTP mailer_send still returns bool', mailer_send('user@example.com', 'S', 'B'), false);

    // --- send_3wid_list_email routing ---
    foreach (['route_resend', 'route_resend_fail', 'route_none'] as $c) {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . " -d display_errors=0 " . escapeshellarg(__FILE__) . ' ' . $c . " 2>/dev/null", $out);
        echo implode("\n", $out) . "\n";
        foreach ($out as $line) {
            if (strpos($line, 'FAIL') === 0) {
                $fail++;
            }
        }
    }

    echo $fail === 0 ? "all ok\n" : "$fail failed\n";
    exit($fail === 0 ? 0 : 1);
}

if (strpos($case, 'cfg_') === 0) {
    $c = substr($case, 4);
    if ($c === 'key_only' || $c === 'mail_from' || $c === 'resend_from') {
        define('RESEND_API_KEY', 're_x');
    }
    if ($c === 'from_only' || $c === 'mail_from') {
        define('MAIL_FROM', 'noreply@example.com');
    }
    if ($c === 'resend_from') {
        define('RESEND_FROM', 'noreply@example.com');
    }
    if ($c === 'empty') {
        define('RESEND_API_KEY', '  ');
        define('MAIL_FROM', '');
    }
    require_once $root . '/php/resend_mailer.php';
    echo resend_mailer_configured() ? 'true' : 'false';
    exit;
}

if (strpos($case, 'route_') === 0) {
    if ($case !== 'route_none') {
        define('RESEND_API_KEY', 're_route_key');
        define('MAIL_FROM', 'noreply@example.com');
    }
    require $root . '/php/functions.php';
    $calls = [];
    $status = $case === 'route_resend_fail' ? 422 : 200;
    $GLOBALS['resend_mailer_test_transport'] = fake_transport($status, $status === 200 ? '{"id":"abc"}' : '{"message":"bad"}', $calls);
    $rows = [['threeword' => 'red blue fox', 'linkthruflag' => 0, 'linkthru' => '', 'notification' => '', 'enabled' => 1]];
    $configured = email_sending_configured();
    $sent = send_3wid_list_email('owner@example.com', $rows);
    if ($case === 'route_resend') {
        expect('route: email_sending_configured true with Resend only', $configured, true);
        expect('route: list email sent through Resend', [$sent, count($calls)], [true, 1]);
        $p = json_decode($calls[0]['json'] ?? '', true);
        expect('route: recipient', $p['to'] ?? null, ['owner@example.com']);
        expect('route: sender name 3WordID', $p['from'] ?? null, '3WordID <noreply@example.com>');
        expect('route: body lists the 3WordID', strpos($p['text'] ?? '', 'red blue fox') !== false, true);
        expect('route: subject not MIME-encoded', strpos($p['subject'] ?? '', '=?') === false, true);
    } elseif ($case === 'route_resend_fail') {
        expect('route: Resend error -> false, no mail() fallback', [$sent, count($calls)], [false, 1]);
    } else {
        expect('route: nothing configured -> hidden, not sent', [$configured, $sent, count($calls)], [false, false, 0]);
    }
    exit;
}
