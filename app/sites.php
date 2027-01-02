<?php
declare(strict_types=1);

// Pub websites at craic.online/{slug}: the admin makes them, the admin and the pub's approved owner fill them in,
// and the pub pays £10 a month by card through Stripe. A site is on show while it's live and paid up (with a week's
// grace if a payment fails), or if the admin has marked it free. Used by public/api/index.php.
//
// Stripe is called directly over HTTPS (no SDK). The secret key and the webhook signing secret live in
// data/stripe.json (saved from /setup-payments/, readable only by the server) and are never sent to a browser.
// We keep Stripe's customer and subscription ids and the payer's email; card details stay with Stripe.

const SITE_PRICE_PENCE = 1000;
const SITE_GRACE_DAYS = 7;
const STRIPE_VERSION = '2025-03-31.basil';
const SITE_THEMES = [
    'green' => ['Bottle green', '#0b3d2e', '#c8a24a'],
    'navy' => ['Navy', '#14213d', '#e0b354'],
    'red' => ['Claret', '#5c1a1b', '#e6c27a'],
    'black' => ['Black', '#151515', '#d4a73c'],
    'brown' => ['Mahogany', '#3e2417', '#e3b866'],
];
const SITE_FIELDS = ['headline' => 120, 'about' => 5000, 'hours' => 600, 'phone' => 40, 'email' => 120, 'booking_url' => 400,
    'menu_url' => 400, 'facebook' => 400, 'instagram' => 400];
// Words a pub's address can't be, as well as every folder on the site.
const SITE_RESERVED = ['api', 'news', 'admin', 'pay', 'site-editor', 'setup-payments', 'stripe', 'www', 'mail', 'email', 'support',
    'help', 'about', 'contact', 'login', 'signin', 'signup', 'register', 'app', 'apps', 'terms', 'privacy', 'robots', 'sitemap',
    'favicon', 'static', 'assets', 'billing', 'account', 'track', 'pubs', 'pub', 'blog', 'shop', 'store', 'craic', 'craic-track', 'for-pubs', 'video', 'img', 'css', 'js', 'vendor', 'seo', 'analytics', 'hit',
    'live', 'craic-live', 'music', 'gigs', 'band', 'bands', 'prices', 'crawl', 'passport', 'friends', 'my-pub', 'craic-gaa-27', 'setup-gigs', 'setup-mail', 'postcards', 'setup-postcards', 'uploads', 'media', 'pages', 'site-links'];

/* ---------- helpers ---------- */

function site_base(): string
{
    return rtrim((string)cfg('base_url'), '/');
}

function site_url(string $slug): string
{
    return site_base() . '/' . $slug;
}

function site_slugify(string $s): string
{
    $s = str_replace(["'", '’', '‘'], '', $s); // Aherne's -> ahernes
    $s = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s), '-'));
    return rtrim(substr($s, 0, 70), '-');
}

/** Why a web address can't be used, or null if it's fine. */
function site_slug_problem(string $slug, int $id = 0): ?string
{
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,68}[a-z0-9])?$/', $slug) || str_contains($slug, '--')) return 'Use lower-case letters, numbers and single dashes, like the-dubliner-manchester.';
    if (strlen($slug) < 4) return 'Make the web address at least 4 characters.';
    if (in_array($slug, SITE_RESERVED, true) || file_exists(__DIR__ . '/../public/' . $slug)) return 'That address is already used by part of craic.online.';
    if (q("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'pages'")->fetchColumn() && q('SELECT 1 FROM pages WHERE slug = ?', [$slug])->fetchColumn()) return 'A page on craic.online already uses that address.';
    $row = q('SELECT id FROM pub_sites WHERE slug = ?', [$slug])->fetch();
    if ($row && (int)$row['id'] !== $id) return 'Another pub already has that address.';
    return null;
}

/** The pub's town, or failing that its area (Dublin, Munster, Madrid...). */
function site_area(array $pub): string
{
    $homes = ['manchester' => 'Manchester', 'antrim' => 'Antrim', 'ni' => 'Northern Ireland', 'dublin' => 'Dublin', 'leinster' => 'Leinster',
        'munster' => 'Munster', 'connacht' => 'Connacht', 'ulster' => 'Ulster', 'london' => 'London', 'scotland' => 'Scotland', 'wales' => 'Wales'];
    $region = (string)($pub['region'] ?? '');
    return trim((string)($pub['town'] ?? '')) ?: ($homes[$region] ?? (abroad_areas()[$region]['label'] ?? ''));
}

/** pub name + town, made unique: the-dubliner-manchester, the-dubliner-manchester-2, ... */
function site_suggest_slug(array $pub): string
{
    $town = site_area($pub);
    $base = site_slugify($pub['name'] . ($town && stripos($pub['name'], $town) === false ? ' ' . $town : '')) ?: 'pub';
    if (strlen($base) < 4) $base .= '-pub';
    for ($i = 1; ; $i++) {
        $try = $i === 1 ? $base : "$base-$i";
        if (!site_slug_problem($try)) return $try;
    }
}

function site_paid(array $s): bool
{
    return $s['paid_until'] && (int)$s['paid_until'] + SITE_GRACE_DAYS * 86400 >= now();
}

/** On show to everyone: live, and paid up or free. */
function site_visible(array $s): bool
{
    return $s['status'] === 'live' && ($s['free'] || site_paid($s));
}

function site_pay_key(int $id): string
{
    return substr(hash_hmac('sha256', "site-pay|$id", server_secret()), 0, 32);
}

function site_pay_link(int $id): string
{
    return site_base() . '/pay/?s=' . $id . '&k=' . site_pay_key($id);
}

function site_hero_url(?string $file, bool $thumb = false): ?string
{
    return $file ? '/api/photos/' . ($thumb ? 't-' : '') . $file : null;
}

function site_get(int $id): array
{
    $s = q('SELECT * FROM pub_sites WHERE id = ?', [$id])->fetch();
    if (!$s) fail('Not found.', 404);
    return $s;
}

/** The site as the editor and the admin list see it. Billing ids stay on the server. */
function site_out(array $s, bool $admin): array
{
    $pub = pubs_by_id()[$s['pub_id']] ?? ['name' => $s['pub_id'], 'town' => null];
    $o = [
        'id' => (int)$s['id'], 'pubId' => $s['pub_id'], 'pubName' => $pub['name'], 'town' => $pub['town'] ?? null,
        'slug' => $s['slug'], 'url' => site_url($s['slug']), 'status' => $s['status'], 'free' => (bool)$s['free'],
        'theme' => $s['theme'], 'hero' => site_hero_url($s['hero']), 'heroThumb' => site_hero_url($s['hero'], true),
        'visible' => site_visible($s), 'paid' => (bool)site_paid($s),
        'paidUntil' => $s['paid_until'] ? (int)$s['paid_until'] : null, 'subStatus' => $s['sub_status'],
        'hasBilling' => (bool)$s['stripe_customer'], 'billingEmail' => $s['billing_email'],
        'updated' => (int)$s['updated_at'], 'created' => (int)$s['created_at'],
        'pubWebsite' => pub_website($s['pub_id']),
    ];
    foreach (SITE_FIELDS as $f => $_) $o[lcfirst(str_replace('_', '', ucwords($f, '_')))] = $s[$f];
    if ($admin) $o['payLink'] = site_pay_link((int)$s['id']);
    return $o;
}

function site_can_edit(?array $u, array $s): bool
{
    return $u && can_manage((int)$u['id'], $s['pub_id']);
}

/* ---------- Stripe ---------- */

function stripe_ready(): bool
{
    $st = cfg('stripe');
    return is_array($st) && !empty($st['secret_key']) && !empty($st['webhook_secret']);
}

/** Calls Stripe's API. Returns the decoded reply; on an error, fails the request with a plain message (and logs Stripe's). */
function stripe_api(string $method, string $path, array $params = [], ?string $key = null, bool $soft = false): ?array
{
    $key = $key ?? (cfg('stripe')['secret_key'] ?? '');
    if ($key === '') fail('Card payments aren\'t set up yet.', 503);
    // stripe_api_base in config.php is only for local tests against a fake Stripe.
    $url = rtrim((string)cfg('stripe_api_base', 'https://api.stripe.com'), '/') . '/v1/' . ltrim($path, '/');
    $body = http_build_query($params, '', '&', PHP_QUERY_RFC1738);
    if ($method === 'GET' && $body !== '') { $url .= '?' . $body; $body = ''; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Stripe-Version: ' . STRIPE_VERSION, 'Content-Type: application/x-www-form-urlencoded'],
    ]);
    if ($method !== 'GET') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $res = is_string($raw) ? json_decode($raw, true) : null;
    if ($code >= 200 && $code < 300 && is_array($res)) return $res;
    // Stripe's error message only (never the key), so problems can be traced in the PHP log.
    error_log('Stripe ' . $method . ' ' . preg_replace('/\?.*/', '', $path) . ' failed (' . $code . '): ' . ($res['error']['message'] ?? 'no reply'));
    if ($soft) return null;
    if ($code === 401) fail('Stripe didn\'t accept the secret key.', 502);
    $why = trim((string)($res['error']['message'] ?? ''));
    if ($code >= 400 && $code < 500 && $why !== '') {
        // Admins see Stripe's own reason (it never holds the key); pubs see a plain message.
        $me = current_user();
        if ($me && function_exists('is_admin') && is_admin($me)) fail('Stripe turned this down: ' . mb_substr($why, 0, 400), 502);
        fail('The card payment service turned this down. Email support@craic.online and we\'ll sort it.', 502);
    }
    fail('Couldn\'t reach the card payment service. Try again in a minute.', 502);
}

/**
 * Checks a webhook's Stripe-Signature header: an HMAC-SHA256 of "timestamp.body" with the signing secret,
 * made within the last 5 minutes. Returns true only if one of the v1 signatures matches.
 */
function stripe_signature_ok(string $payload, string $header, string $secret, int $tolerance = 300): bool
{
    if ($secret === '' || $header === '') return false;
    $t = null;
    $sigs = [];
    foreach (explode(',', $header) as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 't' && ctype_digit($v)) $t = (int)$v;
        if ($k === 'v1') $sigs[] = $v;
    }
    if ($t === null || !$sigs || abs(time() - $t) > $tolerance) return false;
    $want = hash_hmac('sha256', $t . '.' . $payload, $secret);
    foreach ($sigs as $s) if (hash_equals($want, $s)) return true;
    return false;
}

/** Copies a subscription's state from Stripe onto its site. Returns [site before, site after] or null. */
function stripe_sync_subscription(string $subId): ?array
{
    if (!preg_match('/^sub_\w+$/', $subId)) return null;
    $sub = stripe_api('GET', 'subscriptions/' . $subId, [], null, true);
    if (!$sub) return null;
    $siteId = (int)($sub['metadata']['site_id'] ?? 0);
    $s = $siteId ? q('SELECT * FROM pub_sites WHERE id = ?', [$siteId])->fetch() : q('SELECT * FROM pub_sites WHERE stripe_subscription = ?', [$subId])->fetch();
    if (!$s) return null;
    $end = (int)($sub['current_period_end'] ?? ($sub['items']['data'][0]['current_period_end'] ?? 0));
    $status = (string)($sub['status'] ?? '');
    $paidUntil = $s['paid_until'];
    if (in_array($status, ['active', 'trialing'], true) && $end) $paidUntil = max((int)$paidUntil, $end);
    // A subscription cancelled straight away ends now; one cancelled at the end of the month keeps its paid month.
    if ($status === 'canceled' && !empty($sub['ended_at']) && $paidUntil) $paidUntil = min((int)$paidUntil, (int)$sub['ended_at']);
    q('UPDATE pub_sites SET stripe_subscription = ?, stripe_customer = COALESCE(?, stripe_customer), sub_status = ?, paid_until = ?, updated_at = ? WHERE id = ?',
        [$subId, is_string($sub['customer'] ?? null) ? $sub['customer'] : null, $status, $paidUntil, now(), $s['id']]);
    return [$s, q('SELECT * FROM pub_sites WHERE id = ?', [$s['id']])->fetch()];
}

function site_mail(?string $to, string $subject, string $text, string $btn, string $url): void
{
    if (!$to || !mail_ready()) return;
    send_mail($to, $subject, "$text\n\n$btn: $url\n", email_html($subject, $text, $btn, $url));
}

/** POST /api/stripe-webhook : Stripe tells us about payments. Signed by Stripe, so it skips the X-Craic check. */
function stripe_webhook(): void
{
    $payload = (string)file_get_contents('php://input', false, null, 0, 500_000);
    $secret = (string)(cfg('stripe')['webhook_secret'] ?? '');
    if (!stripe_signature_ok($payload, (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $secret)) fail('Bad signature.', 400);
    $ev = json_decode($payload, true);
    if (!is_array($ev) || !preg_match('/^evt_\w+$/', (string)($ev['id'] ?? ''))) fail('Bad event.', 400);
    if (q('SELECT 1 FROM stripe_events WHERE id = ?', [$ev['id']])->fetch()) out(['ok' => true, 'repeat' => true]);
    $o = $ev['data']['object'] ?? [];
    $type = (string)($ev['type'] ?? '');
    $subOf = function (array $o): ?string {
        foreach ([$o['subscription'] ?? null, $o['parent']['subscription_details']['subscription'] ?? null] as $v) {
            if (is_string($v) && $v !== '') return $v;
            if (is_array($v) && isset($v['id'])) return (string)$v['id'];
        }
        return null;
    };

    if ($type === 'checkout.session.completed' && ($o['metadata']['kind'] ?? '') === 'postcards') {
        postcards_paid($o);
    } elseif ($type === 'checkout.session.completed' && ($o['mode'] ?? '') === 'subscription') {
        $siteId = (int)($o['metadata']['site_id'] ?? $o['client_reference_id'] ?? 0);
        if ($siteId && ($s = q('SELECT * FROM pub_sites WHERE id = ?', [$siteId])->fetch())) {
            $email = $o['customer_details']['email'] ?? null;
            q('UPDATE pub_sites SET stripe_customer = ?, billing_email = COALESCE(?, billing_email), updated_at = ? WHERE id = ?',
                [is_string($o['customer'] ?? null) ? $o['customer'] : $s['stripe_customer'], $email, now(), $siteId]);
            $r = ($sid = $subOf($o)) ? stripe_sync_subscription($sid) : null;
            $after = $r[1] ?? q('SELECT * FROM pub_sites WHERE id = ?', [$siteId])->fetch();
            $name = pubs_by_id()[$after['pub_id']]['name'] ?? 'Your pub';
            audit('site-paid', null, $after['pub_id'], ['site' => $siteId, 'by' => 'stripe']);
            site_mail($after['billing_email'], "Thanks: $name's website is paid for",
                "Thanks for paying for $name's website on craic.online. It's £10 a month, taken automatically; you can change your card or cancel at any time from the Your pub page."
                . ($after['status'] === 'live' ? ' Your website is live.' : ' We\'ll let you know when it goes live.'),
                'See the website', site_url($after['slug']));
            site_mail(cfg('support_email'), "Pub website paid: $name", "$name has paid for its website (" . site_url($after['slug']) . ').'
                . ($after['status'] !== 'live' ? ' It is still a draft: set it live on the admin page.' : ''), 'Pub websites', site_base() . '/admin/#sites');
        }
    } elseif (in_array($type, ['invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.updated', 'customer.subscription.deleted', 'customer.subscription.created'], true)) {
        $sid = str_starts_with($type, 'customer.subscription') ? (string)($o['id'] ?? '') : $subOf($o);
        if ($sid && ($r = stripe_sync_subscription($sid)) && $type === 'customer.subscription.deleted') {
            $name = pubs_by_id()[$r[1]['pub_id']]['name'] ?? 'A pub';
            audit('site-cancelled', null, $r[1]['pub_id'], ['site' => (int)$r[1]['id'], 'by' => 'stripe']);
            site_mail(cfg('support_email'), "Pub website cancelled: $name", "The monthly payment for $name's website has been cancelled. "
                . ($r[1]['free'] ? 'It\'s marked free, so it stays up.' : 'It goes offline when its paid month runs out.'), 'Pub websites', site_base() . '/admin/#sites');
        }
    } elseif ($type === 'invoice.payment_failed') {
        $sid = $subOf($o);
        $r = $sid ? stripe_sync_subscription($sid) : null;
        if ($r) {
            $s = $r[1];
            $name = pubs_by_id()[$s['pub_id']]['name'] ?? 'your pub';
            audit('site-payment-failed', null, $s['pub_id'], ['site' => (int)$s['id']]);
            $text = "We couldn't take this month's £10 for $name's website on craic.online. Stripe will try the card again over the next few days. "
                . 'To keep the website up, check the card or change it from the Your pub page. If it isn\'t paid within ' . SITE_GRACE_DAYS . ' days of the due date, the website goes offline until it is.';
            site_mail($o['customer_email'] ?? $s['billing_email'], "Payment problem: $name's website", $text, 'Change the card', site_pay_link((int)$s['id']));
            site_mail(cfg('support_email'), "Pub website payment failed: $name", "A payment for $name's website failed.", 'Pub websites', site_base() . '/admin/#sites');
        }
    }
    q('INSERT OR IGNORE INTO stripe_events (id, at) VALUES (?, ?)', [$ev['id'], now()]);
    q('DELETE FROM stripe_events WHERE at < ?', [now() - 90 * 86400]);
    out(['ok' => true]);
}

/** A Stripe Checkout page for the £10 monthly payment. Returns its URL. */
function site_checkout(array $s, ?array $u): string
{
    if (!stripe_ready()) fail('Card payments aren\'t set up yet. Email support@craic.online.', 503);
    if ($s['free']) fail('This website is free: there\'s nothing to pay.');
    if ($s['stripe_subscription'] && in_array($s['sub_status'], ['active', 'trialing', 'past_due', 'unpaid', 'incomplete'], true)) {
        fail('This website already has a monthly payment set up. Use "Change card or cancel" instead.', 409);
    }
    $id = (int)$s['id'];
    $pub = pubs_by_id()[$s['pub_id']] ?? ['name' => 'Pub'];
    $back = site_pay_link($id);
    $p = [
        'mode' => 'subscription',
        'client_reference_id' => (string)$id,
        'metadata' => ['site_id' => (string)$id, 'pub_id' => $s['pub_id']],
        'subscription_data' => ['metadata' => ['site_id' => (string)$id, 'pub_id' => $s['pub_id']], 'description' => 'Website for ' . $pub['name'] . ': ' . site_url($s['slug'])],
        'line_items' => [[
            'quantity' => 1,
            'price_data' => [
                'currency' => 'gbp', 'unit_amount' => SITE_PRICE_PENCE, 'recurring' => ['interval' => 'month'],
                // the advertised price is what the pub pays: any VAT Stripe works out comes out of it, not on top
                'tax_behavior' => 'inclusive',
                'product_data' => ['name' => 'Pub website: ' . mb_substr($pub['name'], 0, 80), 'description' => site_url($s['slug']),
                    // Stripe's "Website Hosting" tax code: needed when Managed Payments is on, harmless when it's off
                    'tax_code' => 'txcd_10701100'],
            ],
        ]],
        'success_url' => $back . '&paid=1',
        'cancel_url' => $back,
        'billing_address_collection' => 'auto',
    ];
    if ($s['stripe_customer']) $p['customer'] = $s['stripe_customer'];
    elseif ($s['billing_email'] || ($u['email'] ?? null)) $p['customer_email'] = $s['billing_email'] ?: $u['email'];
    $res = stripe_api('POST', 'checkout/sessions', $p);
    audit('site-checkout', $u, $s['pub_id'], ['site' => $id]);
    return (string)$res['url'];
}

/** Stripe's own page where the pub changes its card, sees receipts or cancels. Returns its URL. */
function site_portal(array $s, ?array $u): string
{
    if (!stripe_ready()) fail('Card payments aren\'t set up yet.', 503);
    if (!$s['stripe_customer']) fail('There\'s no card on file for this website yet.', 404);
    $res = stripe_api('POST', 'billing_portal/sessions', ['customer' => $s['stripe_customer'], 'return_url' => site_pay_link((int)$s['id'])]);
    audit('site-billing-opened', $u, $s['pub_id'], ['site' => (int)$s['id']]);
    return (string)$res['url'];
}

/* ---------- API: /api/sites/..., /api/admin/sites/..., /api/payments-setup ---------- */

function sites_route(string $method, array $parts): void
{
    $u = current_user();
    $first = $parts[1] ?? '';

    // GET /api/sites?pub={id} : the pub's website for its owner (My Pub page), or null
    if ($first === '' && $method === 'GET') {
        $u = need_user();
        $pid = (string)($_GET['pub'] ?? '');
        if (!can_manage((int)$u['id'], $pid)) fail('Only the pub\'s approved owner can see this.', 403);
        $s = q('SELECT * FROM pub_sites WHERE pub_id = ?', [$pid])->fetch();
        out(['site' => $s ? site_out($s, is_admin($u)) : null, 'payments' => stripe_ready(), 'price' => SITE_PRICE_PENCE / 100]);
    }

    // POST /api/sites/request {pubId} : an owner asks for a website
    if ($first === 'request' && $method === 'POST') {
        $u = need_user(true);
        $pid = (string)(body()['pubId'] ?? '');
        if (!is_owner((int)$u['id'], $pid)) fail('Only the pub\'s approved owner can ask for its website.', 403);
        if (rate_limited('site-request:' . $u['id'], 3, 86400)) fail('We\'ve got your request. We\'ll be in touch soon.', 429);
        $name = pubs_by_id()[$pid]['name'] ?? $pid;
        audit('site-requested', $u, $pid);
        site_mail(cfg('support_email'), "Website request: $name", "{$u['name']} ({$u['email']}) would like a craic.online website for $name.", 'Pub websites', site_base() . '/admin/#sites');
        out(['ok' => true]);
    }

    $id = (int)$first;
    $s = site_get($id);
    $sub = $parts[2] ?? '';

    // GET /api/sites/{id}/pay?k= : what the payment page shows (anyone with the signed link, or the pub)
    if ($sub === 'pay' && $method === 'GET') {
        if (!hash_equals(site_pay_key($id), (string)($_GET['k'] ?? '')) && !site_can_edit($u, $s)) fail('That payment link isn\'t complete. Copy the whole link.', 403);
        $pub = pubs_by_id()[$s['pub_id']] ?? ['name' => $s['pub_id']];
        out(['site' => ['id' => $id, 'pubName' => $pub['name'], 'town' => $pub['town'] ?? null, 'url' => site_url($s['slug']), 'free' => (bool)$s['free'],
            'paid' => (bool)site_paid($s), 'paidUntil' => $s['paid_until'] ? (int)$s['paid_until'] : null, 'subStatus' => $s['sub_status'],
            'hasBilling' => (bool)$s['stripe_customer'], 'visible' => site_visible($s), 'canEdit' => site_can_edit($u, $s)],
            'payments' => stripe_ready(), 'price' => SITE_PRICE_PENCE / 100]);
    }
    // POST /api/sites/{id}/checkout {k?} and /portal {k?}
    if (($sub === 'checkout' || $sub === 'portal') && $method === 'POST') {
        $k = (string)(body()['k'] ?? '');
        if (!hash_equals(site_pay_key($id), $k) && !site_can_edit($u, $s)) fail('That payment link isn\'t complete. Copy the whole link.', 403);
        if (rate_limited('site-pay:' . client_ip(), 20, 3600)) fail('Too many tries. Wait a while and try again.', 429);
        out(['url' => $sub === 'checkout' ? site_checkout($s, $u) : site_portal($s, $u)]);
    }

    // Everything below is the editor: the admin, or the pub's approved owner.
    if (!$u) fail('Sign in first.', 401);
    if (!site_can_edit($u, $s)) fail('Only the pub\'s approved owner or the admin can change this website.', 403);
    $admin = is_admin($u);

    if ($sub === '' && $method === 'GET') out(['site' => site_out($s, $admin), 'admin' => $admin, 'themes' => array_map(fn($t) => ['name' => $t[0], 'color' => $t[1]], SITE_THEMES), 'payments' => stripe_ready()]);

    if ($sub === 'hero' && $method === 'POST') {
        $raw = (string)file_get_contents('php://input', false, null, 0, 3_000_001);
        $file = null;
        if ($raw !== '') [$file] = save_photo($raw, 'p' . (int)$u['id']);
        if ($s['hero']) delete_photo_files($s['hero']);
        q('UPDATE pub_sites SET hero = ?, updated_at = ? WHERE id = ?', [$file, now(), $id]);
        audit('site-photo', $u, $s['pub_id'], ['site' => $id, 'removed' => $file === null]);
        out(['site' => site_out(site_get($id), $admin)]);
    }

    if ($sub === '' && $method === 'POST') {
        $b = body();
        $vals = [];
        foreach (SITE_FIELDS as $f => $max) {
            $key = lcfirst(str_replace('_', '', ucwords($f, '_')));
            $v = trim(str_replace("\r", '', (string)($b[$key] ?? '')));
            // About and opening hours keep their lines; the rest are one line.
            if (!in_array($f, ['about', 'hours'], true)) $v = trim((string)preg_replace('/\s+/u', ' ', $v));
            if (mb_strlen($v) > $max) fail('Keep the ' . str_replace('_', ' ', $f) . " under $max characters.");
            if ($v !== '' && str_ends_with($f, '_url') || ($v !== '' && in_array($f, ['facebook', 'instagram'], true))) {
                if (!preg_match('#^https?://#i', $v)) $v = 'https://' . $v;
                if (!filter_var($v, FILTER_VALIDATE_URL) || !preg_match('#^https?://[^\s/]+\.[^\s/]+#i', $v)) fail('The ' . str_replace(['_url', '_'], ['', ' '], $f) . ' link doesn\'t look right.');
            }
            if ($f === 'email' && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) fail('That email address doesn\'t look right.');
            if ($f === 'phone' && $v !== '' && !preg_match('/^[0-9+() .-]{6,40}$/', $v)) fail('That phone number doesn\'t look right.');
            $vals[$f] = $v === '' ? null : $v;
        }
        $theme = (string)($b['theme'] ?? $s['theme']);
        if (!isset(SITE_THEMES[$theme])) $theme = 'green';
        $sets = implode(', ', array_map(fn($f) => "$f = ?", array_keys($vals)));
        q("UPDATE pub_sites SET $sets, theme = ?, updated_at = ? WHERE id = ?", [...array_values($vals), $theme, now(), $id]);
        audit('site-saved', $u, $s['pub_id'], ['site' => $id]);
        out(['site' => site_out(site_get($id), $admin)]);
    }
    fail('Not found.', 404);
}

/** /api/admin/sites : list, create, change the address / status / free, delete. */
function admin_sites(array $u, string $method, array $parts): void
{
    $id = (int)($parts[2] ?? 0);
    if ($method === 'GET' && !$id) {
        if (isset($_GET['suggest'])) {
            $pid = (string)$_GET['suggest'];
            $pub = pubs_by_id()[$pid] ?? null;
            if (!$pub) fail('Unknown pub.', 404);
            out(['slug' => site_suggest_slug($pub), 'taken' => (bool)q('SELECT 1 FROM pub_sites WHERE pub_id = ?', [$pid])->fetch(), 'website' => pub_website($pid)]);
        }
        $st = cfg('stripe');
        out(['sites' => array_map(fn($s) => site_out($s, true), q('SELECT * FROM pub_sites ORDER BY created_at DESC')->fetchAll()),
            'payments' => stripe_ready(), 'mode' => is_array($st) ? ($st['mode'] ?? null) : null]);
    }
    if ($method === 'POST' && !$id) {
        $b = body();
        $pid = (string)($b['pubId'] ?? '');
        check_pub($pid);
        if (q('SELECT 1 FROM pub_sites WHERE pub_id = ?', [$pid])->fetch()) fail('That pub already has a website.', 409);
        // Only for pubs without a website of their own. If the one on the map is wrong or dead, clear it on the Pubs tab first.
        if ($own = pub_website($pid)) fail("That pub already has its own website ($own). If that's wrong or the site is dead, clear it on the Pubs tab first.", 409);
        $slug = strtolower(trim((string)($b['slug'] ?? ''))) ?: site_suggest_slug(pubs_by_id()[$pid]);
        if ($err = site_slug_problem($slug)) fail($err);
        $pub = pubs_by_id()[$pid];
        q('INSERT INTO pub_sites (pub_id, slug, phone, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$pid, $slug, $pub['phone'] ?? null, $u['id'], now(), now()]);
        $sid = (int)db()->lastInsertId();
        audit('site-created', $u, $pid, ['site' => $sid, 'slug' => $slug]);
        out(['site' => site_out(site_get($sid), true)]);
    }
    $s = site_get($id);
    if ($method === 'POST') {
        $b = body();
        $slug = array_key_exists('slug', $b) ? strtolower(trim((string)$b['slug'])) : $s['slug'];
        if ($slug !== $s['slug'] && ($err = site_slug_problem($slug, $id))) fail($err);
        $status = (string)($b['status'] ?? $s['status']);
        if (!in_array($status, ['draft', 'live'], true)) fail('Status is draft or live.');
        $free = array_key_exists('free', $b) ? (int)(bool)$b['free'] : (int)$s['free'];
        q('UPDATE pub_sites SET slug = ?, status = ?, free = ?, updated_at = ? WHERE id = ?', [$slug, $status, $free, now(), $id]);
        audit('site-settings', $u, $s['pub_id'], ['site' => $id, 'slug' => $slug, 'status' => $status, 'free' => (bool)$free]);
        out(['site' => site_out(site_get($id), true)]);
    }
    if ($method === 'DELETE') {
        // Stop the monthly payment first, so nobody pays for a website that's gone.
        if ($s['stripe_subscription'] && !in_array($s['sub_status'], ['canceled', 'incomplete_expired'], true)) {
            if (!stripe_ready()) fail('Payments aren\'t connected, so the monthly payment can\'t be stopped from here. Cancel it in Stripe first.', 409);
            $r = stripe_api('DELETE', 'subscriptions/' . $s['stripe_subscription'], [], null, true);
            if (!$r) fail('Stripe didn\'t cancel the monthly payment, so the website was kept. Cancel it in Stripe, then try again.', 502);
        }
        q('DELETE FROM pub_sites WHERE id = ?', [$id]);
        if ($s['hero']) delete_photo_files($s['hero']);
        audit('site-deleted', $u, $s['pub_id'], ['slug' => $s['slug']]);
        out(['ok' => true]);
    }
    fail('Not found.', 404);
}

/**
 * /api/payments-setup (admin only). GET: is Stripe connected. POST {key}: check the secret key with Stripe, make the
 * webhook (so Stripe tells the site about payments) and save both to data/stripe.json. DELETE: disconnect.
 */
function payments_setup(array $u, string $method): void
{
    $file = dirname(cfg('db_path')) . '/stripe.json';
    $st = cfg('stripe');
    $hook = site_base() . '/api/stripe-webhook';
    if ($method === 'GET') {
        out(['connected' => stripe_ready(), 'mode' => $st['mode'] ?? null, 'account' => $st['account'] ?? null,
            'keyEnds' => isset($st['secret_key']) ? substr($st['secret_key'], -4) : null, 'webhook' => $hook, 'since' => $st['at'] ?? null]);
    }
    if ($method === 'DELETE') {
        if (!empty($st['webhook_id'])) stripe_api('DELETE', 'webhook_endpoints/' . $st['webhook_id'], [], null, true);
        @unlink($file);
        audit('payments-disconnected', $u);
        out(['ok' => true]);
    }
    if ($method !== 'POST') fail('Not found.', 404);
    if (rate_limited('payments-setup:' . $u['id'], 10, 3600)) fail('Too many tries. Wait an hour and try again.', 429);
    $key = trim((string)(body()['key'] ?? ''));
    if (!preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]{20,250}$/', $key)) fail('That doesn\'t look like a Stripe secret key. It starts sk_live_ (or sk_test_ for testing).');
    $mode = str_contains($key, '_live_') ? 'live' : 'test';
    $acct = stripe_api('GET', 'account', [], $key);
    // Replace any webhook this site made before, then make a fresh one that sends just the events we use.
    $old = stripe_api('GET', 'webhook_endpoints', ['limit' => 100], $key, true);
    foreach (($old['data'] ?? []) as $w) if (($w['url'] ?? '') === $hook) stripe_api('DELETE', 'webhook_endpoints/' . $w['id'], [], $key, true);
    $w = stripe_api('POST', 'webhook_endpoints', [
        'url' => $hook, 'api_version' => STRIPE_VERSION, 'description' => 'craic.online pub websites',
        'enabled_events' => ['checkout.session.completed', 'invoice.paid', 'invoice.payment_failed', 'customer.subscription.created',
            'customer.subscription.updated', 'customer.subscription.deleted'],
    ], $key);
    if (empty($w['secret'])) fail('Stripe made the webhook but didn\'t return its secret. Try again.', 502);
    $save = ['secret_key' => $key, 'webhook_secret' => $w['secret'], 'webhook_id' => $w['id'], 'mode' => $mode,
        'account' => $acct['settings']['dashboard']['display_name'] ?? ($acct['business_profile']['name'] ?? null), 'at' => now()];
    $old = umask(0077);
    $ok = file_put_contents($file, json_encode($save, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    umask($old);
    if ($ok === false) fail('Couldn\'t save the settings on the server.', 500);
    @chmod($file, 0600);
    audit('payments-connected', $u, null, ['mode' => $mode]);
    out(['connected' => true, 'mode' => $mode, 'account' => $save['account'], 'keyEnds' => substr($key, -4), 'webhook' => $hook]);
}

/* ---------- the pub's website: craic.online/{slug} ---------- */

function site_page(string $path): void
{
    $slug = trim($path, '/');
    $s = preg_match('/^[a-z0-9-]{1,80}$/', $slug) ? q('SELECT * FROM pub_sites WHERE slug = ?', [$slug])->fetch() : null;
    // Not a pub's website: maybe a page made on Admin -> Pages.
    if (!$s && preg_match('/^[a-z0-9-]{1,80}$/', $slug) && function_exists('page_view')) {
        if ($path !== '/' . $slug) { header('Location: /' . $slug, true, 301); return; }
        if (page_view($slug)) return;
    }
    if (!$s) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/../public/404.html');
        return;
    }
    // One address per site: no trailing slash.
    if ($path !== '/' . $slug) { header('Location: /' . $slug, true, 301); return; }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    $u = current_user();
    $editor = site_can_edit($u, $s);
    $pub = pubs_by_id()[$s['pub_id']] ?? null;
    $retired = !isset(pub_ids()[$s['pub_id']]);
    if (!$pub || (!site_visible($s) && !$editor) || ($retired && !$editor)) {
        site_resting($s, $pub);
        return;
    }
    echo site_html($s, $pub, $editor);
}

/** What visitors see while a site isn't on show: a pointer to the pub on Craic Track. */
function site_resting(array $s, ?array $pub): void
{
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $name = $pub['name'] ?? 'This pub';
    echo '<!doctype html><html lang="en-IE"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $h($name) . '</title><meta name="robots" content="noindex"><link rel="icon" href="/img/brand/craic-online-icon.png">'
        . '<link rel="stylesheet" href="/css/pubsite.css"></head><body class="ps theme-green"><main class="ps-rest">'
        . '<h1>' . $h($name) . '</h1><p>This website isn\'t up at the moment.</p>'
        . ($pub && isset(pub_ids()[$s['pub_id']]) ? '<p><a class="ps-btn" href="/track/?pub=' . $h(rawurlencode($s['pub_id'])) . '">See ' . $h($name) . ' on Craic Track</a></p>' : '')
        . '<p class="ps-small"><a href="/">craic.online</a> · <a href="mailto:support@craic.online">Is this your pub?</a></p></main></body></html>';
}

function site_html(array $s, array $pub, bool $editor): string
{
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $pid = $s['pub_id'];
    $name = $pub['name'];
    $url = site_url($s['slug']);
    $town = site_area($pub);
    [, $c1, $c2] = SITE_THEMES[$s['theme']] ?? SITE_THEMES['green'];

    $cover = q('SELECT p.file FROM pub_covers c JOIN photos p ON p.id = c.photo_id WHERE c.pub_id = ?', [$pid])->fetchColumn() ?: null;
    $heroFile = $s['hero'] ?: $cover;
    $photos = q('SELECT file, caption FROM photos WHERE pub_id = ? ORDER BY created_at DESC LIMIT 12', [$pid])->fetchAll();
    $events = q('SELECT e.*, p.file FROM events e LEFT JOIN photos p ON p.id = e.photo_id WHERE e.pub_id = ? AND e.day >= ? ORDER BY e.day, e.time LIMIT 12', [$pid, date('Y-m-d')])->fetchAll();
    $regulars = q('SELECT * FROM regulars WHERE pub_id = ? AND checked_at >= ? ORDER BY dow, time IS NULL, time', [$pid, fresh_since()])->fetchAll();
    $sports = q('SELECT sport FROM pub_sports WHERE pub_id = ? ORDER BY sport', [$pid])->fetchAll(PDO::FETCH_COLUMN);
    $drinks = q('SELECT drink FROM pub_drinks WHERE pub_id = ? ORDER BY drink', [$pid])->fetchAll(PDO::FETCH_COLUMN);
    $agg = q('SELECT COUNT(*) n, AVG(pint) pint, AVG(atmosphere) atm, AVG(food_staff) fs, AVG(craic) cr FROM ratings WHERE pub_id = ?', [$pid])->fetch();
    $nRatings = (int)$agg['n'];
    $pct = $nRatings ? (int)round(((float)$agg['pint'] + $agg['atm'] + $agg['fs'] + $agg['cr']) / 4 * 10) : null;
    $reviews = q("SELECT u.name, r.comment, r.at FROM ratings r JOIN users u ON u.id = r.user_id WHERE r.pub_id = ? AND r.comment IS NOT NULL AND r.comment <> '' ORDER BY r.at DESC LIMIT 3", [$pid])->fetchAll();

    $phone = $s['phone'] ?: ($pub['phone'] ?? null);
    $maps = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($pub['lat'] . ',' . $pub['lon']);
    $desc = $s['headline'] ?: ($s['about'] ? mb_substr(trim((string)preg_replace('/\s+/', ' ', preg_replace('/[#*>\[\]()]/', '', $s['about']))), 0, 180) : "$name, $town: what's on, opening hours and how to find us.");
    $img = $heroFile ? site_base() . '/api/photos/' . $heroFile : site_base() . '/img/brand/share.jpg';
    $dayName = fn($d) => date('D j M', strtotime($d . 'T12:00'));
    $ext = ' target="_blank" rel="noopener"';

    $btns = '<a class="ps-btn" href="' . $h($maps) . '"' . $ext . '>Directions</a>'
        . ($phone ? '<a class="ps-btn" href="tel:' . $h(preg_replace('/[^0-9+]/', '', $phone)) . '">Call</a>' : '')
        . ($s['booking_url'] ? '<a class="ps-btn gold" href="' . $h($s['booking_url']) . '"' . $ext . '>Book a table</a>' : '')
        . ($s['menu_url'] ? '<a class="ps-btn" href="' . $h($s['menu_url']) . '"' . $ext . '>Menu</a>' : '');

    $sec = [];
    if ($s['about']) $sec[] = '<section class="ps-sec" id="about"><h2>About us</h2><div class="ps-about">' . news_html($s['about']) . '</div></section>';

    $whatson = '';
    if ($events) {
        $whatson .= '<h3>Coming up</h3><ul class="ps-events">' . implode('', array_map(fn($e) => '<li><span class="ps-when">' . $h($dayName($e['day'])) . ($e['time'] ? '<br>' . $h(substr($e['time'], 0, 5)) : '') . '</span>'
            . '<span><strong>' . $h($e['title']) . '</strong><span class="ps-kind">' . $h(EVENT_KINDS[$e['kind']] ?? '') . '</span>'
            . ($e['details'] ? '<br><span class="ps-muted">' . $h($e['details']) . '</span>' : '') . '</span></li>', $events)) . '</ul>';
    }
    if ($regulars) {
        $whatson .= '<h3>Every week</h3><ul class="ps-weekly">' . implode('', array_map(fn($r) => '<li><span class="ps-when">' . $h(DAYS[(int)$r['dow']] ?? '') . ($r['time'] ? ' ' . $h(substr($r['time'], 0, 5)) : '') . '</span>'
            . '<span><strong>' . $h($r['title']) . '</strong>' . ($r['details'] ? ' <span class="ps-muted">' . $h($r['details']) . '</span>' : '') . '</span></li>', $regulars)) . '</ul>';
    }
    if ($sports) $whatson .= '<h3>Sport on the TV</h3><p class="ps-tags">' . implode('', array_map(fn($x) => '<span>' . $h(SPORTS[$x] ?? $x) . '</span>', $sports)) . '</p>';
    $food = pub_food($pid);
    if ($food && $food['serves']) $sec[] = '<section class="ps-sec" id="food"><h2>Food</h2><p>' . $h($food['note'] ?: 'We serve food.') . '</p></section>';
    if ($whatson) $sec[] = '<section class="ps-sec" id="whats-on"><h2>What\'s on</h2>' . $whatson . '</section>';

    $side = '';
    if ($s['hours']) $side .= '<div class="ps-card"><h2>Opening hours</h2><ul class="ps-hours">' . implode('', array_map(function ($line) use ($h) {
        $bits = preg_split('/\s*[:|–]\s+|\s{2,}/u', $line, 2);
        return count($bits) === 2 ? '<li><span>' . $h($bits[0]) . '</span><span>' . $h($bits[1]) . '</span></li>' : '<li><span>' . $h($line) . '</span></li>';
    }, array_values(array_filter(array_map('trim', explode("\n", $s['hours'])))))) . '</ul></div>';
    elseif (!empty($pub['hours'])) $side .= '<div class="ps-card"><h2>Opening hours</h2><p>' . $h($pub['hours']) . '</p></div>';
    $side .= '<div class="ps-card"><h2>Find us</h2><p>' . $h($pub['address'] ?? $town) . '</p>'
        . '<div class="ps-map" id="ps-map" data-lat="' . $h($pub['lat']) . '" data-lon="' . $h($pub['lon']) . '" data-name="' . $h($name) . '"></div>'
        . '<p class="ps-contact">' . ($phone ? '<a href="tel:' . $h(preg_replace('/[^0-9+]/', '', $phone)) . '">' . $h($phone) . '</a><br>' : '')
        . ($s['email'] ? '<a href="mailto:' . $h($s['email']) . '">' . $h($s['email']) . '</a>' : '') . '</p>'
        . (($s['facebook'] || $s['instagram']) ? '<p class="ps-social">' . ($s['facebook'] ? '<a href="' . $h($s['facebook']) . '"' . $ext . '>Facebook</a>' : '')
            . ($s['instagram'] ? '<a href="' . $h($s['instagram']) . '"' . $ext . '>Instagram</a>' : '') . '</p>' : '')
        . '</div>';
    if ($drinks || $pct !== null) {
        $side .= '<div class="ps-card"><h2>At the bar</h2>'
            . ($pct !== null ? '<p class="ps-score"><strong>' . $pct . '%</strong> from ' . $nRatings . ' rating' . ($nRatings === 1 ? '' : 's') . ' on Craic Track</p>' : '')
            . ($drinks ? '<p class="ps-tags">' . implode('', array_map(fn($d) => '<span>' . $h($d) . '</span>', $drinks)) . '</p>' : '') . '</div>';
    }

    if ($photos) {
        $sec[] = '<section class="ps-sec" id="photos"><h2>Photos</h2><div class="ps-gallery">' . implode('', array_map(fn($p) => '<a href="/api/photos/' . $h($p['file']) . '"' . $ext . '>'
            . '<img src="/api/photos/t-' . $h($p['file']) . '" alt="' . $h($p['caption'] ?: $name) . '" loading="lazy"></a>', $photos)) . '</div></section>';
    }
    if ($reviews) {
        $sec[] = '<section class="ps-sec" id="reviews"><h2>What people say</h2>' . implode('', array_map(fn($r) => '<blockquote class="ps-quote"><p>' . $h($r['comment']) . '</p><cite>'
            . $h(explode(' ', trim($r['name']))[0]) . ', on Craic Track</cite></blockquote>', $reviews)) . '</section>';
    }
    $sec[] = '<section class="ps-sec">' . share_html($url, $name) . '</section>';

    $banner = '';
    if ($editor) {
        $state = site_visible($s) ? 'This website is live.' : ($s['status'] !== 'live' ? 'Draft: only you can see this.' : 'Not on show: the monthly payment is due.');
        $banner = '<div class="ps-editbar">' . $h($state) . ' <a href="/site-editor/?id=' . (int)$s['id'] . '">Change the website</a>'
            . (!site_visible($s) && $s['status'] === 'live' ? ' · <a href="' . $h(site_pay_link((int)$s['id'])) . '">Pay</a>' : '') . '</div>';
    }
    $noindex = !site_visible($s);
    $ld = ['@context' => 'https://schema.org', '@type' => 'BarOrPub', 'name' => $name, 'url' => $url, 'image' => $img,
        'address' => $pub['address'] ?? null, 'telephone' => $phone, 'geo' => ['@type' => 'GeoCoordinates', 'latitude' => $pub['lat'], 'longitude' => $pub['lon']]];
    if ($pct !== null) $ld['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => round($pct / 10, 1), 'bestRating' => 10, 'ratingCount' => $nRatings];

    return '<!doctype html><html lang="en-IE"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $h($name . ($town ? ", $town" : '')) . '</title>'
        . ($noindex ? '<meta name="robots" content="noindex">' : '')
        . '<meta name="description" content="' . $h($desc) . '"><link rel="canonical" href="' . $h($url) . '">'
        . '<meta property="og:type" content="website"><meta property="og:site_name" content="' . $h($name) . '"><meta property="og:title" content="' . $h($name) . '">'
        . '<meta property="og:description" content="' . $h($desc) . '"><meta property="og:url" content="' . $h($url) . '"><meta property="og:image" content="' . $h($img) . '">'
        . '<meta name="twitter:card" content="' . ($heroFile ? 'summary_large_image' : 'summary') . '"><meta name="theme-color" content="' . $c1 . '">'
        . '<link rel="icon" href="/img/brand/craic-online-icon.png"><link rel="stylesheet" href="/vendor/leaflet/leaflet.css"><link rel="stylesheet" href="/css/pubsite.css">'
        . '<script type="application/ld+json">' . json_encode(array_filter($ld, fn($v) => $v !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>'
        . '</head><body class="ps" style="--ps-main:' . $c1 . ';--ps-gold:' . $c2 . '">' . $banner
        . '<header class="ps-hero' . ($heroFile ? ' has-photo' : '') . '"' . ($heroFile ? ' style="background-image:url(/api/photos/' . $h($heroFile) . ')"' : '') . '><div class="ps-hero-in">'
        . '<p class="ps-town">' . $h($town) . '</p><h1>' . $h($name) . '</h1>'
        . ($s['headline'] ? '<p class="ps-headline">' . $h($s['headline']) . '</p>' : '')
        . '<div class="ps-btns">' . $btns . '</div></div></header>'
        . '<main class="ps-main"><div class="ps-col">' . implode('', $sec) . '</div><aside class="ps-side">' . $side . '</aside></main>'
        . '<footer class="ps-foot"><p><a href="/track/?pub=' . $h(rawurlencode($pid)) . '">' . $h($name) . ' on Craic Track</a></p>'
        . '<p class="ps-small">Website by <a href="/">Craic Online</a></p></footer>'
        . '<script src="/vendor/leaflet/leaflet.js"></script><script type="module" src="/js/share.js"></script><script src="/js/pubsite.js"></script></body></html>';
}
