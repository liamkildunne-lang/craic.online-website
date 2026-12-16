<?php
declare(strict_types=1);

// The website offer: an email to pubs with no website, pointing to /for-pubs/, where they can say they're interested.
// Written and sent from the admin page's Pubs tab. Nothing goes out unless the admin presses Send there; it's queued
// and sent a few a minute by deploy/send-emails.php. Only to a pub's own public business email (never an owner's
// Craic Track account), never twice in 60 days, never to a pub that said no, and every email has a one-click
// "don't email us again" link that marks the pub Do not contact.

const OFFER_PER_MINUTE = 3;
const OFFER_GAP_DAYS = 60;
const OFFER_DEFAULT = [
    'subject' => 'A website for {pub}, for £10 a month',
    'body' => "Hello {pub},\n\n"
        . "{pub} is on Craic Track, our free app and website for finding Irish pubs, live music and the craic. People are finding you there, but there's no website for them to go to next.\n\n"
        . "We'd like to make you one, at **{address}**. It would have your opening hours, photos, menu and booking links, plus what's on, the match and your trad nights, kept up to date for you from Craic Track.\n\n"
        . "It's £10 a month. We set it all up, there's no contract, and you can cancel any time.\n\n"
        . "See what you'd get, and let us know if you're interested:\n{link}\n\n"
        . "Thanks,\nThe Craic Online team",
];

function setting(string $key, $default = null)
{
    $v = q('SELECT value FROM settings WHERE key = ?', [$key])->fetchColumn();
    return $v === false ? $default : json_decode($v, true);
}

function set_setting(string $key, $value): void
{
    q('INSERT INTO settings (key, value, updated_at) VALUES (?, ?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
        [$key, json_encode($value, JSON_UNESCAPED_UNICODE), now()]);
}

function offer_template(): array
{
    return (array)setting('offer', OFFER_DEFAULT) + OFFER_DEFAULT;
}

function offer_sig(string $pid): string
{
    return substr(hash_hmac('sha256', "offer|$pid", server_secret()), 0, 24);
}

function offer_link(string $pid): string
{
    return site_base() . '/for-pubs/?p=' . rawurlencode($pid) . '&k=' . offer_sig($pid) . '&utm_source=offer-email';
}

function offer_stop_link(string $pid): string
{
    return site_base() . '/api/offer-stop?p=' . rawurlencode($pid) . '&k=' . offer_sig($pid);
}

/** The pub's public business email (from the imported contacts or typed in by the admin), or null. */
function offer_email(string $pid): ?string
{
    $e = q('SELECT email FROM pub_contacts WHERE pub_id = ?', [$pid])->fetchColumn();
    return $e && filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
}

/** Why this pub shouldn't get the offer now, or null if it can. */
function offer_blocked(array $row): ?string
{
    if (!$row['email']) return 'no email';
    if ($row['website'] || $row['site']) return 'has a website';
    if (in_array($row['outreach'], ['not_interested', 'signed_up', 'do_not_contact'], true)) return 'said no or signed up';
    $last = q("SELECT MAX(COALESCE(sent_at, queued_at)) FROM offer_sends WHERE pub_id = ? AND status IN ('queued', 'sent')", [$row['id']])->fetchColumn();
    if ($last && (int)$last > now() - OFFER_GAP_DAYS * 86400) return 'emailed recently';
    return null;
}

/** [subject, text, html] for one pub. */
function offer_render(array $pub, ?array $tpl = null): array
{
    $tpl ??= offer_template();
    $pid = $pub['id'];
    $vars = [
        '{pub}' => $pub['name'], '{town}' => $pub['town'] ?: site_area($pub),
        '{address}' => 'craic.online/' . site_suggest_slug($pub), '{link}' => offer_link($pid),
    ];
    $subject = strtr($tpl['subject'], $vars);
    $body = strtr($tpl['body'], $vars);
    $stop = offer_stop_link($pid);
    $why = "We're writing because this is the email address listed publicly for {$pub['name']}. If you'd rather not hear from us, use this link and we won't email you again:";
    $text = preg_replace('/\*\*(.+?)\*\*/s', '$1', $body) . "\n\n--\n$why\n$stop\nCraic Online · " . cfg('support_email') . "\n";
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $html = '<!doctype html><html><body style="margin:0;background:#f5ebd7;font-family:Arial,Helvetica,sans-serif;color:#1a1410">'
        . '<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px">'
        . '<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:12px;overflow:hidden">'
        . '<tr><td style="background:#0b3d2e;color:#fff;padding:18px 24px;font-size:20px;font-weight:bold;font-family:Georgia,serif">craic<span style="color:#e2bf45">.</span>online</td></tr>'
        . '<tr><td style="padding:24px 24px 10px">' . campaign_body_html($body, '') . '</td></tr>'
        . '<tr><td style="padding:0 24px 22px"><a href="' . $h(offer_link($pid)) . '" style="background:#c9a227;color:#1a1410;text-decoration:none;font-weight:bold;padding:12px 20px;border-radius:8px;display:inline-block">See what you\'d get</a></td></tr>'
        . '<tr><td style="padding:14px 24px;background:#f5ebd7;font-size:12px;line-height:1.5;color:#6b5e4e">' . $h($why)
        . ' <a href="' . $h($stop) . '" style="color:#6b5e4e">Don\'t email us again</a>.<br>Craic Online · ' . $h(cfg('support_email')) . '</td></tr>'
        . '</table></td></tr></table></body></html>';
    return [$subject, $text, $html];
}

function offer_send_one(array $pub, string $to): bool
{
    [$subject, $text, $html] = offer_render($pub);
    $stop = offer_stop_link($pub['id']);
    return send_mail($to, $subject, $text, $html, cfg('support_email'), [
        "List-Unsubscribe: <$stop>, <mailto:" . cfg('support_email') . '?subject=Unsubscribe>',
        'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
    ]);
}

/** Sends the next few queued offers. Run every minute by cron. */
function offer_run(): int
{
    if (!mail_ready()) return 0;
    $rows = q("SELECT * FROM offer_sends WHERE status = 'queued' ORDER BY id LIMIT ?", [OFFER_PER_MINUTE])->fetchAll();
    $all = pubs_by_id();
    foreach ($rows as $r) {
        // Checked again now: they may have said no, or got a website, since it was queued.
        $o = q('SELECT status FROM pub_outreach WHERE pub_id = ?', [$r['pub_id']])->fetchColumn();
        $pub = $all[$r['pub_id']] ?? null;
        $ok = $pub && !in_array($o, ['not_interested', 'signed_up', 'do_not_contact'], true) && offer_email($r['pub_id']) === $r['email'];
        $status = !$ok ? 'skipped' : (offer_send_one($pub, $r['email']) ? 'sent' : 'failed');
        q('UPDATE offer_sends SET status = ?, sent_at = ? WHERE id = ?', [$status, now(), $r['id']]);
        if ($status === 'sent') {
            q("INSERT INTO pub_outreach (pub_id, status, note, updated_at) VALUES (?, 'contacted', ?, ?)
               ON CONFLICT(pub_id) DO UPDATE SET status = CASE WHEN pub_outreach.status IS NULL THEN 'contacted' ELSE pub_outreach.status END,
               note = TRIM(COALESCE(pub_outreach.note, '') || char(10) || excluded.note), updated_at = excluded.updated_at",
                [$r['pub_id'], 'Website offer emailed ' . date('j M Y'), now()]);
        }
    }
    return count($rows);
}

function offer_counts(): array
{
    $c = ['queued' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
    foreach (q('SELECT status, COUNT(*) n FROM offer_sends GROUP BY status') as $r) $c[$r['status']] = (int)$r['n'];
    return $c;
}

/** /api/admin/offer : the email (GET, POST save), preview, a test to the admin, and queueing / stopping the send. */
function admin_offer(array $u, string $method, array $parts): void
{
    $sub = $parts[2] ?? '';
    $sample = function (): array {
        $pid = (string)($_GET['pub'] ?? (body()['pubId'] ?? ''));
        $pub = pubs_by_id()[$pid] ?? null;
        if (!$pub) fail('Pick a pub to try it with.', 404);
        return $pub;
    };
    if ($method === 'GET' && $sub === '') {
        out(['offer' => offer_template(), 'isDefault' => setting('offer') === null, 'counts' => offer_counts(), 'emailReady' => mail_ready(),
            'perHour' => OFFER_PER_MINUTE * 60, 'gapDays' => OFFER_GAP_DAYS]);
    }
    if ($method === 'GET' && $sub === 'preview') {
        [$subject, , $html] = offer_render($sample());
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'");
        echo str_replace('<body ', '<body data-subject="' . htmlspecialchars($subject, ENT_QUOTES) . '" ', $html);
        exit;
    }
    if ($method === 'POST' && $sub === '') {
        $b = body();
        if (!empty($b['reset'])) { q("DELETE FROM settings WHERE key = 'offer'"); out(['offer' => offer_template(), 'isDefault' => true]); }
        $subject = trim(preg_replace('/\s+/', ' ', (string)($b['subject'] ?? '')));
        $text = trim(str_replace("\r", '', (string)($b['body'] ?? '')));
        if (mb_strlen($subject) < 3 || mb_strlen($subject) > 120) fail('Write a subject line, under 120 characters.');
        if (mb_strlen($text) < 20 || mb_strlen($text) > 5000) fail('Write the email, under 5,000 characters.');
        if (!str_contains($text, '{link}')) fail('Put {link} in the email: it\'s the link to the offer page.');
        set_setting('offer', ['subject' => $subject, 'body' => $text]);
        audit('offer-saved', $u);
        out(['offer' => offer_template(), 'isDefault' => false]);
    }
    if ($method === 'POST' && $sub === 'test') {
        if (!mail_ready()) fail('Email isn\'t connected.', 503);
        if (rate_limited('offer-test:' . $u['id'], 10, 3600)) fail('That\'s a lot of tests. Try again in an hour.', 429);
        $ok = offer_send_one($sample(), $u['email']);
        audit('offer-test-sent', $u);
        if (!$ok) fail('The test didn\'t send. Check the email settings.', 502);
        out(['ok' => true, 'sentTo' => $u['email']]);
    }
    if ($method === 'POST' && $sub === 'send') {
        // Queue the offer for the pubs in the Pubs tab's current filter that can have it. confirm must match the count.
        if (!mail_ready()) fail('Email isn\'t connected.', 503);
        $f = (array)(body()['filter'] ?? []);
        $rows = admin_pub_filter(admin_pub_rows(), $f);
        $go = [];
        $seen = [];
        foreach ($rows as $r) {
            if (offer_blocked($r)) continue;
            $e = mb_strtolower($r['email']);
            if (isset($seen[$e])) continue; // one email per address, even if it's listed for two pubs
            $seen[$e] = true;
            $go[] = [$r['id'], $e];
        }
        if (!empty(body()['dryRun'])) out(['wouldSend' => count($go), 'matching' => count($rows)]);
        if ((int)(body()['confirm'] ?? -1) !== count($go)) fail('The number of pubs has changed. Check it and try again.', 409);
        if (!$go) fail('None of these pubs can get the offer.');
        db()->beginTransaction();
        foreach ($go as [$pid, $e]) q('INSERT INTO offer_sends (pub_id, email, queued_at) VALUES (?, ?, ?)', [$pid, $e, now()]);
        db()->commit();
        audit('offer-queued', $u, null, ['pubs' => count($go)]);
        out(['queued' => count($go), 'counts' => offer_counts()]);
    }
    if ($method === 'POST' && $sub === 'stop') {
        $n = q("UPDATE offer_sends SET status = 'skipped' WHERE status = 'queued'")->rowCount();
        audit('offer-stopped', $u, null, ['unsent' => $n]);
        out(['stopped' => $n, 'counts' => offer_counts()]);
    }
    fail('Not found.', 404);
}

/* ---------- public: the offer page and the stop link ---------- */

function offer_route(string $method, array $parts): void
{
    $sub = $parts[1] ?? '';
    $pid = (string)($_GET['p'] ?? '');
    if ($method === 'GET' && $sub === 'pub') {
        // The offer page, opened from the email: the pub's name and the address it would get.
        $pub = pubs_by_id()[$pid] ?? null;
        if (!$pub || !hash_equals(offer_sig($pid), (string)($_GET['k'] ?? ''))) out(['pub' => null, 'price' => SITE_PRICE_PENCE / 100]);
        out(['pub' => ['name' => $pub['name'], 'town' => $pub['town'] ?: site_area($pub), 'address' => 'craic.online/' . site_suggest_slug($pub)], 'price' => SITE_PRICE_PENCE / 100]);
    }
    if ($method === 'GET' && $sub === '') out(['price' => SITE_PRICE_PENCE / 100]);
    if ($method === 'POST' && $sub === 'interest') {
        if (rate_limited('offer-interest:' . client_ip(), 5, 3600)) fail('Thanks, we\'ve got that. We\'ll be in touch.', 429);
        $b = body();
        $name = clean_text($b['name'] ?? '', 80, 'name');
        $pubName = clean_text($b['pubName'] ?? '', 120, 'pub name');
        $email = trim((string)($b['email'] ?? ''));
        $phone = clean_text($b['phone'] ?? '', 40, 'phone number');
        $msg = trim(mb_substr(str_replace("\r", '', (string)($b['message'] ?? '')), 0, 1000));
        if (!$name) fail('Tell us your name.');
        if (!$pubName) fail('Tell us the pub\'s name.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address doesn\'t look right.');
        $pid = (string)($b['p'] ?? '');
        $signed = isset(pub_ids()[$pid]) && hash_equals(offer_sig($pid), (string)($b['k'] ?? ''));
        if ($signed) {
            q("INSERT INTO pub_outreach (pub_id, status, note, updated_at) VALUES (?, 'interested', ?, ?)
               ON CONFLICT(pub_id) DO UPDATE SET status = 'interested', note = TRIM(COALESCE(pub_outreach.note, '') || char(10) || excluded.note), updated_at = excluded.updated_at",
                [$pid, "Interested via the offer page, " . date('j M Y') . ": $name, $email" . ($phone ? ", $phone" : ''), now()]);
        }
        audit('offer-interest', null, $signed ? $pid : null, ['pub' => $pubName]);
        $text = "$name is interested in a craic.online website for $pubName.\n\nEmail: $email\nPhone: " . ($phone ?: '-') . "\nMessage: " . ($msg ?: '-')
            . ($signed ? "\n\nThey came from the offer email, and the pub is marked Interested on the Pubs tab." : '');
        if (mail_ready()) send_mail(cfg('support_email'), "Website interest: $pubName", $text,
            email_html("Website interest: $pubName", "$name ($email, " . ($phone ?: 'no phone') . ") is interested in a website for $pubName. " . ($msg ? "They said: $msg" : ''), 'Pubs tab', site_base() . '/admin/#pubs'), $email);
        out(['ok' => true]);
    }
    fail('Not found.', 404);
}

/** GET shows a page with a button; POST (the button, or an email app's one-click unsubscribe) marks the pub Do not contact. */
function offer_stop(string $method): void
{
    $pid = (string)($_GET['p'] ?? '');
    $ok = isset(pubs_by_id()[$pid]) && hash_equals(offer_sig($pid), (string)($_GET['k'] ?? ''));
    header('Content-Type: text/html; charset=utf-8');
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $page = fn($title, $body) => print('<!doctype html><html lang="en-IE"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . $h($title) . '</title><link rel="stylesheet" href="/css/site.css"></head><body><main class="wrap"><div class="auth"><div class="card"><h2>' . $h($title) . '</h2>' . $body . '</div></div></main></body></html>');
    if (!$ok) { http_response_code(400); $page('Link not complete', '<p>Copy the whole link from the email, or email support@craic.online and we\'ll stop.</p>'); exit; }
    $name = pubs_by_id()[$pid]['name'];
    if ($method === 'POST') {
        q("INSERT INTO pub_outreach (pub_id, status, note, updated_at) VALUES (?, 'do_not_contact', ?, ?)
           ON CONFLICT(pub_id) DO UPDATE SET status = 'do_not_contact', note = TRIM(COALESCE(pub_outreach.note, '') || char(10) || excluded.note), updated_at = excluded.updated_at",
            [$pid, 'Asked not to be emailed, ' . date('j M Y'), now()]);
        q("UPDATE offer_sends SET status = 'skipped' WHERE pub_id = ? AND status = 'queued'", [$pid]);
        audit('offer-stop', null, $pid);
        $page('Done', '<p>We won\'t email ' . $h($name) . ' again. Sorry to bother you.</p>');
        exit;
    }
    $page('Stop emails to ' . $name, '<p>Press the button and we won\'t email ' . $h($name) . ' about websites again.</p>'
        . '<form method="post" action="/api/offer-stop?p=' . $h(rawurlencode($pid)) . '&amp;k=' . $h(offer_sig($pid)) . '"><button class="btn green" type="submit">Don\'t email us again</button></form>');
    exit;
}
