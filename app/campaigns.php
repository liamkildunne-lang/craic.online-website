<?php
declare(strict_types=1);

/**
 * Marketing emails written on /admin/ ("Send an email"). They only go to people who ticked yes to emails and
 * have confirmed their address. Every one has a one-click unsubscribe link (also in the List-Unsubscribe header,
 * which Gmail and Outlook show as an "Unsubscribe" button). They're queued and sent a few a minute by
 * deploy/send-emails.php, so the mail provider doesn't block the account for sending too fast.
 */

const CAMPAIGN_PER_MINUTE_DEFAULT = 4;

function unsub_sig(int $uid): string
{
    return substr(hash_hmac('sha256', "unsub:$uid", server_secret()), 0, 32);
}
function unsub_url(int $uid): string
{
    return rtrim(cfg('base_url'), '/') . "/api/unsubscribe?u=$uid&s=" . unsub_sig($uid);
}

/** Who a new email goes to: said yes to emails, and confirmed their email address. */
function campaign_audience_sql(): string
{
    return 'FROM users WHERE marketing_opt_in = 1 AND verified_at IS NOT NULL';
}

/** Checks what was typed on the admin page. Returns [subject, body, buttonText, buttonUrl] or an error message. */
function campaign_clean(array $b): array|string
{
    $subject = trim(preg_replace('/\s+/', ' ', (string)($b['subject'] ?? '')));
    $body = trim(str_replace("\r", '', (string)($b['body'] ?? '')));
    $bt = trim((string)($b['buttonText'] ?? ''));
    $bu = trim((string)($b['buttonUrl'] ?? ''));
    if (mb_strlen($subject) < 3) return 'Write a subject line.';
    if (mb_strlen($subject) > 120) return 'Keep the subject under 120 characters.';
    if (mb_strlen($body) < 10) return 'Write the email.';
    if (mb_strlen($body) > 10000) return 'That email is very long. Keep it under 10,000 characters.';
    if (($bt === '') !== ($bu === '')) return 'For a button, fill in both its words and where it goes (or leave both empty).';
    if (mb_strlen($bt) > 40) return 'Keep the button words short.';
    if ($bu !== '' && !preg_match('#^https://[^\s<>"]+$#i', $bu)) return 'The button link must start with https://';
    return [$subject, $body, $bt ?: null, $bu ?: null];
}

/** The email body as HTML: blank lines make paragraphs, **words** are bold, web addresses become links, {name} is their first name. */
function campaign_body_html(string $body, string $first): string
{
    $paras = preg_split('/\n\s*\n/', $body);
    $out = '';
    foreach ($paras as $p) {
        $h = htmlspecialchars(trim($p), ENT_QUOTES, 'UTF-8');
        $h = str_replace('{name}', htmlspecialchars($first, ENT_QUOTES, 'UTF-8'), $h);
        $h = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $h);
        $h = preg_replace('#(https?://[^\s<]+[^\s<.,;:!?)])#i', '<a href="$1" style="color:#1f6b4f">$1</a>', $h);
        $out .= '<p style="font-size:15px;line-height:1.55;margin:0 0 14px">' . nl2br($h, false) . '</p>';
    }
    return $out;
}

/** [text, html] for one person. */
function campaign_render(array $c, string $name, string $unsub): array
{
    $first = explode(' ', trim($name))[0] ?: 'there';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $text = str_replace('{name}', $first, preg_replace('/\*\*(.+?)\*\*/s', '$1', $c['body']));
    if ($c['button_url']) $text .= "\n\n{$c['button_text']}: {$c['button_url']}";
    $text .= "\n\n--\nYou're getting this because you said yes to emails from Craic Online.\nUnsubscribe: $unsub\n";
    $button = $c['button_url']
        ? '<p style="margin:6px 0 18px"><a href="' . $h($c['button_url']) . '" style="background:#c9a227;color:#1a1410;text-decoration:none;font-weight:bold;padding:12px 20px;border-radius:8px;display:inline-block">' . $h($c['button_text']) . '</a></p>'
        : '';
    $html = '<!doctype html><html><body style="margin:0;background:#f5ebd7;font-family:Arial,Helvetica,sans-serif;color:#1a1410">'
        . '<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px">'
        . '<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:12px;overflow:hidden">'
        . '<tr><td style="background:#0b3d2e;color:#fff;padding:18px 24px;font-size:20px;font-weight:bold;font-family:Georgia,serif">craic<span style="color:#e2bf45">.</span>online</td></tr>'
        . '<tr><td style="padding:24px 24px 10px">' . campaign_body_html($c['body'], $first) . $button . '</td></tr>'
        . '<tr><td style="padding:14px 24px;background:#f5ebd7;font-size:12px;line-height:1.5;color:#6b5e4e">'
        . 'You\'re getting this because you said yes to emails from Craic Online. '
        . '<a href="' . $h($unsub) . '" style="color:#6b5e4e">Unsubscribe</a> with one click, or change it on your account page.'
        . '</td></tr></table></td></tr></table></body></html>';
    return [$text, $html];
}

function campaign_send_one(array $c, array $user): bool
{
    $unsub = unsub_url((int)$user['id']);
    [$text, $html] = campaign_render($c, (string)$user['name'], $unsub);
    return send_mail($user['email'], $c['subject'], $text, $html, null, [
        "List-Unsubscribe: <$unsub>, <mailto:" . cfg('support_email') . '?subject=Unsubscribe>',
        'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
    ]);
}

/** Sends the next few queued emails. Run every minute by cron. Returns how many it tried. */
function campaign_run(?int $max = null): int
{
    if (!mail_ready()) return 0;
    $max ??= (int)cfg('campaign_per_minute', CAMPAIGN_PER_MINUTE_DEFAULT);
    $rows = q("SELECT s.campaign_id, s.user_id FROM campaign_sends s JOIN campaigns c ON c.id = s.campaign_id
               WHERE s.status = 'queued' AND c.status = 'sending' ORDER BY s.campaign_id, s.user_id LIMIT ?", [$max])->fetchAll();
    $camps = [];
    foreach ($rows as $r) {
        $cid = (int)$r['campaign_id'];
        $camps[$cid] ??= q('SELECT * FROM campaigns WHERE id = ?', [$cid])->fetch();
        // Checked again now, in case they unsubscribed or deleted their account since it was queued.
        $user = q('SELECT id, name, email FROM users WHERE id = ? AND marketing_opt_in = 1 AND verified_at IS NOT NULL', [$r['user_id']])->fetch();
        $status = !$user ? 'skipped' : (campaign_send_one($camps[$cid], $user) ? 'sent' : 'failed');
        q('UPDATE campaign_sends SET status = ?, at = ? WHERE campaign_id = ? AND user_id = ?', [$status, now(), $cid, $r['user_id']]);
    }
    // Mark finished ones done.
    foreach (q("SELECT id FROM campaigns WHERE status = 'sending'")->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        $left = (int)q("SELECT COUNT(*) FROM campaign_sends WHERE campaign_id = ? AND status = 'queued'", [$cid])->fetchColumn();
        if (!$left) {
            q("UPDATE campaigns SET status = 'done', finished_at = ? WHERE id = ?", [now(), $cid]);
            $c = campaign_counts((int)$cid);
            audit('email-campaign-finished', null, 'email #' . $cid, ['sent' => $c['sent'], 'failed' => $c['failed'], 'skipped' => $c['skipped']]);
        }
    }
    return count($rows);
}

function campaign_counts(int $cid): array
{
    $c = ['queued' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
    foreach (q('SELECT status, COUNT(*) n FROM campaign_sends WHERE campaign_id = ? GROUP BY status', [$cid]) as $r) $c[$r['status']] = (int)$r['n'];
    $c['total'] = array_sum($c);
    return $c;
}
