<?php
declare(strict_types=1);

/**
 * Sends an email from noreply@craic.online through the SMTP server in config.php.
 * A small built-in SMTP client (SSL on 465 or STARTTLS on 587, AUTH LOGIN), so no extra libraries are needed.
 * Returns true on success; failures are written to data/mail.log.
 */
function send_mail(string $to, string $subject, string $text, string $html, ?string $replyTo = null, array $extraHeaders = []): bool
{
    $m = cfg('mail');
    $logFile = dirname(cfg('db_path')) . '/mail.log';
    $log = function (string $line) use ($logFile) {
        @file_put_contents($logFile, '[' . date('c') . "] $line\n", FILE_APPEND);
    };

    $boundary = 'b' . bin2hex(random_bytes(12));
    $fromName = mb_encode_mimeheader($m['from_name'], 'UTF-8', 'Q');
    // Namecheap rejects mail whose Reply-To is the address it's being sent to (550), so leave it out then.
    $reply = $replyTo ?: $m['reply_to'];
    $headers = [
        'Date: ' . date('r'),
        "From: $fromName <{$m['from_email']}>",
        "To: <$to>",
        'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'Q'),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($m['from_email'], '@'), 1) . '>',
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$boundary\"",
    ];
    // e.g. List-Unsubscribe on marketing emails (header injection is impossible: newlines are stripped)
    foreach ($extraHeaders as $hdr) $headers[] = str_replace(["\r", "\n"], '', $hdr);
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text))
        . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html))
        . "--$boundary--\r\n";
    if ($reply && strcasecmp($reply, $to) !== 0 && strcasecmp($reply, $m['from_email']) !== 0) $headers[] = "Reply-To: $reply";
    $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;

    if (!empty($m['log_only'])) {
        $log("LOG ONLY to=$to subject=$subject\n$text");
        return true;
    }

    try {
        smtp_send($m, $to, $message);
        return true;
    } catch (Throwable $e) {
        $log("FAILED to=$to subject=$subject: " . $e->getMessage());
        return false;
    }
}

function smtp_send(array $m, string $to, string $message): void
{
    $host = $m['smtp_host'];
    $port = (int)$m['smtp_port'];
    $secure = $m['smtp_secure'] ?? 'ssl';
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port";
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException("connect $remote: $errstr ($errno)");
    stream_set_timeout($fp, 20);

    $read = function () use ($fp): string {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $data;
    };
    $cmd = function (?string $c, array $ok) use ($fp, $read): string {
        if ($c !== null) fwrite($fp, $c . "\r\n");
        $r = $read();
        $code = (int)substr($r, 0, 3);
        if (!in_array($code, $ok, true)) {
            $shown = $c && str_starts_with($c, 'AUTH') ? 'AUTH' : $c;
            throw new RuntimeException("SMTP '$shown' got: " . trim($r));
        }
        return $r;
    };

    $me = parse_url(cfg('base_url'), PHP_URL_HOST) ?: 'localhost';
    $cmd(null, [220]);
    $cmd("EHLO $me", [250]);
    if ($secure === 'tls') {
        $cmd('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            throw new RuntimeException('STARTTLS failed');
        }
        $cmd("EHLO $me", [250]);
    }
    $cmd('AUTH LOGIN', [334]);
    // The username and password lines are sent as 'AUTH ...' in errors, so the password never reaches mail.log.
    try {
        $cmd(base64_encode($m['smtp_user']), [334]);
        $cmd(base64_encode($m['smtp_pass']), [235]);
    } catch (RuntimeException $e) {
        throw new RuntimeException('SMTP AUTH failed: ' . preg_replace("/^SMTP '[^']*' got: /", '', $e->getMessage()));
    }
    $cmd("MAIL FROM:<{$m['from_email']}>", [250]);
    $cmd("RCPT TO:<$to>", [250, 251]);
    $cmd('DATA', [354]);
    // dot-stuffing: a line that starts with "." gets a second one
    $data = preg_replace('/^\./m', '..', $message);
    $cmd($data . "\r\n.", [250]);
    $cmd('QUIT', [221]);
    fclose($fp);
}

/** The house style for every email: a plain card with the Craic Online header and one button. */
function email_html(string $heading, string $paragraph, string $buttonText, string $buttonUrl): string
{
    $h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<!doctype html><html><body style="margin:0;background:#f5ebd7;font-family:Arial,Helvetica,sans-serif;color:#1a1410">'
        . '<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px">'
        . '<table width="480" cellpadding="0" cellspacing="0" style="max-width:480px;background:#fff;border-radius:12px;overflow:hidden">'
        . '<tr><td style="background:#0b3d2e;color:#fff;padding:18px 24px;font-size:20px;font-weight:bold;font-family:Georgia,serif">craic<span style="color:#e2bf45">.</span>online</td></tr>'
        . '<tr><td style="padding:24px"><h1 style="font-size:20px;margin:0 0 12px">' . $h($heading) . '</h1>'
        . '<p style="font-size:15px;line-height:1.5;margin:0 0 20px">' . $h($paragraph) . '</p>'
        . '<p style="margin:0 0 20px"><a href="' . $h($buttonUrl) . '" style="background:#c9a227;color:#1a1410;text-decoration:none;font-weight:bold;padding:12px 20px;border-radius:8px;display:inline-block">' . $h($buttonText) . '</a></p>'
        . '<p style="font-size:12px;color:#6b5e4e;margin:0">If the button doesn\'t work, paste this into your browser:<br>' . $h($buttonUrl) . '</p>'
        . '</td></tr><tr><td style="padding:14px 24px;background:#f5ebd7;font-size:12px;color:#6b5e4e">'
        . 'Sent by craic.online. Questions? Write to support@craic.online.</td></tr></table></td></tr></table></body></html>';
}
