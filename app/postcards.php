<?php
declare(strict_types=1);

// The postcard shop, craic.online/postcards/: the seven pub postcards sold as one set, paid for by card through Stripe
// (see stripe_api in app/sites.php). The price, postage, stock and seller's details are set on /setup-postcards/, and
// nothing can be bought until the admin opens the shop there. Until then, and when it sells out, the page takes email
// addresses from people who'd like to know when there are sets to buy.
// Used by public/api/index.php: /api/postcards/... (everyone) and /api/admin/postcards/... (admins).

const POSTCARDS_MAX_QTY = 5;
const POSTCARDS_HOLD = 1860;      // seconds someone has to pay, while their sets are kept for them (Stripe's shortest is 30 minutes)
const POSTCARDS_DEFAULT = ['open' => false, 'price' => null, 'postage' => null, 'stock' => 0, 'soldBefore' => 0,
    'about' => 'Seven A6 postcards (148 x 105 mm), one of each pub.', 'dispatch' => 'Posted within 3 working days by Royal Mail 2nd Class.', 'seller' => ''];

function postcards_settings(): array
{
    $s = setting('postcards', []);
    return array_intersect_key((is_array($s) ? $s : []) + POSTCARDS_DEFAULT, POSTCARDS_DEFAULT);
}

function postcards_sold(): int
{
    return (int)q("SELECT COALESCE(SUM(qty), 0) FROM postcard_orders WHERE status IN ('paid', 'posted')")->fetchColumn();
}

/** Sets left to sell, before taking off the ones being paid for right now. 'soldBefore' is how many had sold when the admin last typed the stock in. */
function postcards_stock(array $s): int
{
    return max(0, (int)$s['stock'] - (postcards_sold() - (int)$s['soldBefore']));
}

function postcards_left(array $s): int
{
    $held = (int)q("SELECT COALESCE(SUM(qty), 0) FROM postcard_orders WHERE status = 'pending' AND created_at > ?", [now() - POSTCARDS_HOLD - 60])->fetchColumn();
    return max(0, postcards_stock($s) - $held);
}

/** What still has to be filled in before the shop can open. */
function postcards_missing(array $s): array
{
    $m = [];
    if (!$s['price']) $m[] = 'a price';
    if ($s['postage'] === null) $m[] = 'the postage (0 for free)';
    if (trim($s['seller']) === '') $m[] = 'the seller\'s name and address';
    if (trim($s['about']) === '') $m[] = 'what\'s in the set';
    if (trim($s['dispatch']) === '') $m[] = 'when it\'s posted';
    return $m;
}

/** With a Stripe test key no money is taken, so only an admin can buy: otherwise anyone could order cards for nothing. */
function postcards_open(array $s): bool
{
    if (!$s['open'] || postcards_missing($s) || !stripe_ready()) return false;
    if ((cfg('stripe')['mode'] ?? '') === 'live') return true;
    $u = current_user();
    return $u && is_admin($u);
}

function postcards_money(int $pence): string
{
    return '£' . number_format($pence / 100, 2);
}

/* ---------- /api/postcards/... ---------- */

function postcards_route(string $method, array $parts): never
{
    $sub = $parts[1] ?? '';
    $s = postcards_settings();
    if ($method === 'GET' && $sub === '') {
        if (!postcards_open($s)) out(['open' => false]);
        $left = postcards_left($s);
        out(['open' => true, 'test' => (cfg('stripe')['mode'] ?? '') !== 'live', 'price' => $s['price'], 'postage' => $s['postage'], 'left' => $left,
            'max' => min($left, POSTCARDS_MAX_QTY), 'about' => $s['about'], 'dispatch' => $s['dispatch'], 'seller' => $s['seller']]);
    }
    if ($method !== 'POST') fail('Not found.', 404);
    $b = body();

    if ($sub === 'interest') {
        if (rate_limited('postcards-interest:' . client_ip(), 5, 3600)) fail('Too many tries. Try again later.', 429);
        $email = strtolower(trim((string)($b['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) fail('Enter a valid email address.');
        q('INSERT OR IGNORE INTO postcard_interest (email, at) VALUES (?, ?)', [$email, now()]);
        out(['ok' => true]);
    }

    if ($sub === 'checkout') {
        if (!postcards_open($s)) fail('The postcards aren\'t on sale at the moment.', 409);
        if (rate_limited('postcards-checkout:' . client_ip(), 10, 3600)) fail('Too many tries. Wait an hour and try again.', 429);
        $qty = (int)($b['qty'] ?? 1);
        if ($qty < 1 || $qty > POSTCARDS_MAX_QTY) fail('Choose between 1 and ' . POSTCARDS_MAX_QTY . ' sets.');
        // Check the stock and keep the sets in one go, so two people can't both get the last one.
        db()->exec('BEGIN IMMEDIATE');
        $left = postcards_left($s);
        if ($qty > $left) {
            db()->exec('ROLLBACK');
            fail($left ? "There " . ($left === 1 ? 'is only 1 set' : "are only $left sets") . ' left.' : 'Sorry, they\'ve just sold out.', 409);
        }
        $key = token();
        q('INSERT INTO postcard_orders (key, qty, price, postage, status, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$key, $qty, $s['price'], $s['postage'], 'pending', now()]);
        $id = (int)db()->lastInsertId();
        db()->exec('COMMIT');
        $page = site_base() . '/postcards/';
        $res = stripe_api('POST', 'checkout/sessions', [
            'mode' => 'payment',
            'client_reference_id' => "postcards-$id",
            'metadata' => ['kind' => 'postcards', 'order_id' => (string)$id],
            'payment_intent_data' => ['description' => "Postcards, order $id"],
            'payment_method_types' => ['card'],
            'line_items' => [[
                'quantity' => $qty,
                'price_data' => ['currency' => 'gbp', 'unit_amount' => $s['price'], 'tax_behavior' => 'inclusive',
                    'product_data' => ['name' => 'Irish pub postcards: set of seven', 'description' => mb_substr($s['about'], 0, 300),
                        'images' => [site_base() . '/img/postcards/osheas-manchester-small.webp']]],
            ]],
            'shipping_address_collection' => ['allowed_countries' => ['GB']],
            'shipping_options' => [['shipping_rate_data' => ['type' => 'fixed_amount', 'display_name' => 'UK postage',
                'fixed_amount' => ['amount' => $s['postage'], 'currency' => 'gbp'], 'tax_behavior' => 'inclusive']]],
            'expires_at' => now() + POSTCARDS_HOLD,
            'success_url' => $page . '?thanks=1',
            'cancel_url' => $page . "?back=$id&k=$key",
        ], null, true);
        if (!$res || empty($res['url'])) {
            q("UPDATE postcard_orders SET status = 'cancelled' WHERE id = ?", [$id]);
            fail('Couldn\'t open the payment page. Try again in a minute, or email ' . cfg('support_email') . '.', 502);
        }
        q('UPDATE postcard_orders SET stripe_session = ? WHERE id = ?', [$res['id'], $id]);
        out(['url' => (string)$res['url']]);
    }

    // They pressed Back on the payment page: close it, so the sets they were holding can be bought again.
    if ($sub === 'release') {
        $o = q("SELECT * FROM postcard_orders WHERE id = ? AND status = 'pending'", [(int)($b['order'] ?? 0)])->fetch();
        if ($o && $o['stripe_session'] && hash_equals($o['key'], (string)($b['k'] ?? ''))
            && stripe_api('POST', 'checkout/sessions/' . rawurlencode($o['stripe_session']) . '/expire', [], null, true)) {
            q("UPDATE postcard_orders SET status = 'cancelled' WHERE id = ? AND status = 'pending'", [$o['id']]);
        }
        out(['ok' => true]);
    }
    fail('Not found.', 404);
}

/** Stripe says an order has been paid (called from stripe_webhook, which has checked the signature). Safe to call twice. */
function postcards_paid(array $session): void
{
    if (($session['payment_status'] ?? '') !== 'paid') return;
    $id = (int)($session['metadata']['order_id'] ?? 0);
    $who = $session['customer_details'] ?? [];
    $ship = $session['collected_information']['shipping_details'] ?? ($session['shipping_details'] ?? []);
    $a = $ship['address'] ?? [];
    $name = (string)($ship['name'] ?? ($who['name'] ?? ''));
    $address = implode("\n", array_filter(array_map(fn($k) => trim((string)($a[$k] ?? '')), ['line1', 'line2', 'city', 'state', 'postal_code']), fn($v) => $v !== ''));
    $done = q("UPDATE postcard_orders SET status = 'paid', paid_at = ?, email = ?, name = ?, address = ?, total = ?, live = ?, stripe_payment = ?
               WHERE id = ? AND stripe_session = ? AND status IN ('pending', 'cancelled')",
        [now(), $who['email'] ?? null, $name, $address, (int)($session['amount_total'] ?? 0), empty($session['livemode']) ? 0 : 1,
            is_string($session['payment_intent'] ?? null) ? $session['payment_intent'] : null, $id, (string)($session['id'] ?? '')])->rowCount();
    if (!$done) return;
    $o = q('SELECT * FROM postcard_orders WHERE id = ?', [$id])->fetch();
    $s = postcards_settings();
    audit('postcards-paid', null, null, ['order' => $id, 'sets' => (int)$o['qty'], 'by' => 'stripe']);
    $sets = $o['qty'] == 1 ? '1 set' : $o['qty'] . ' sets';
    $total = postcards_money((int)$o['total']);
    site_mail($o['email'], "Thanks for your order: $sets of pub postcards",
        "Thanks! We've got your order (number $id): $sets of postcards at " . postcards_money((int)$o['price']) . ' each, plus ' . postcards_money((int)$o['postage'])
        . " postage. You paid $total. What you get: {$s['about']} They're going to $name, " . str_replace("\n", ', ', $address) . ". {$s['dispatch']} "
        . 'Changed your mind? Tell us within 14 days of them arriving (email ' . cfg('support_email') . ' and give your order number), post them back within 14 days of that, '
        . 'and we\'ll refund what you paid, including the standard postage. You pay to send them back. If anything arrives damaged, tell us and we\'ll put it right at no cost to you. '
        . 'Sold by ' . preg_replace('/\s*\n\s*/', ', ', $s['seller']) . '.',
        'See the postcards', site_base() . '/postcards/');
    site_mail(cfg('support_email'), ($o['live'] ? '' : 'TEST ') . "Postcard order $id: $sets", ($o['live'] ? '' : 'This is a test order: no money was taken. ')
        . "$name has paid $total for $sets of postcards. The address to post them to is on the postcard shop page.", 'See the order', site_base() . '/setup-postcards/');
}

/* ---------- /api/admin/postcards/... (admins only: checked in public/api/index.php) ---------- */

function admin_postcards(array $u, string $method, array $parts): never
{
    $sub = $parts[2] ?? '';
    $s = postcards_settings();
    // A year after posting an order we don't need to know who it went to.
    q("UPDATE postcard_orders SET email = NULL, name = NULL, address = NULL WHERE status IN ('posted', 'refunded') AND COALESCE(posted_at, paid_at) < ? AND address IS NOT NULL", [now() - 365 * 86400]);
    q("DELETE FROM postcard_orders WHERE status IN ('pending', 'cancelled') AND created_at < ?", [now() - 30 * 86400]);

    if ($method === 'GET' && $sub === '') {
        $orders = q("SELECT id, qty, total, status, email, name, address, live, paid_at AS paidAt, posted_at AS postedAt FROM postcard_orders
                     WHERE status IN ('paid', 'posted', 'refunded') ORDER BY status = 'paid' DESC, id DESC LIMIT 300")->fetchAll();
        out(['settings' => array_diff_key($s, ['soldBefore' => 1, 'stock' => 1]), 'stock' => postcards_stock($s), 'sold' => postcards_sold(), 'missing' => postcards_missing($s),
            'stripe' => stripe_ready() ? (cfg('stripe')['mode'] ?? 'test') : null, 'orders' => $orders,
            'interest' => q('SELECT email FROM postcard_interest ORDER BY at')->fetchAll(PDO::FETCH_COLUMN)]);
    }
    if ($method === 'DELETE' && $sub === 'interest') {
        q('DELETE FROM postcard_interest');
        audit('postcards-interest-cleared', $u);
        out(['ok' => true]);
    }
    if ($method !== 'POST') fail('Not found.', 404);
    $b = body();

    if ($sub === '') {
        $pence = function ($v, string $what, int $min): ?int {
            $v = ltrim(trim((string)$v), '£');
            if ($v === '') return null;
            if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $v)) fail("Write the $what in pounds, like 8.50.");
            $p = (int)round((float)$v * 100);
            if ($p < $min) fail("The $what has to be at least " . postcards_money($min) . '.');
            return $p;
        };
        $s['price'] = $pence($b['price'] ?? '', 'price', 100);
        $s['postage'] = $pence($b['postage'] ?? '', 'postage', 0);
        foreach (['about' => 300, 'dispatch' => 200, 'seller' => 300] as $k => $max) {
            $s[$k] = trim((string)($b[$k] ?? ''));
            if (mb_strlen($s[$k]) > $max) fail("Keep each box under $max characters.");
        }
        // Only sent if the admin typed a new number, so saving something else can't undo a sale made meanwhile.
        if (isset($b['stock'])) {
            if (!preg_match('/^\d{1,5}$/', (string)$b['stock'])) fail('Write the number of sets left as a whole number.');
            $s['stock'] = (int)$b['stock'];
            $s['soldBefore'] = postcards_sold();
        }
        $s['open'] = !empty($b['open']);
        if ($s['open'] && ($m = postcards_missing($s))) fail('Before opening the shop, fill in ' . implode(', ', $m) . '.');
        if ($s['open'] && !stripe_ready()) fail('Connect Stripe on the Card payments page before opening the shop.');
        set_setting('postcards', $s);
        audit('postcards-settings', $u, null, ['open' => $s['open'], 'price' => $s['price'], 'postage' => $s['postage'], 'stock' => postcards_stock($s)]);
        out(['ok' => true]);
    }

    if ($sub === 'orders') {
        $o = q('SELECT * FROM postcard_orders WHERE id = ?', [(int)($parts[3] ?? 0)])->fetch();
        $to = (string)($b['status'] ?? '');
        $from = ['posted' => ['paid'], 'refunded' => ['paid', 'posted']][$to] ?? null;
        if (!$o || !$from) fail('Not found.', 404);
        if (!in_array($o['status'], $from, true)) fail('That order is already marked ' . $o['status'] . '.', 409);
        q('UPDATE postcard_orders SET status = ?, posted_at = COALESCE(?, posted_at) WHERE id = ?', [$to, $to === 'posted' ? now() : null, $o['id']]);
        audit("postcards-$to", $u, null, ['order' => (int)$o['id']]);
        if ($to === 'posted') site_mail($o['email'], 'Your pub postcards are in the post', "Your order (number {$o['id']}) is on its way. Hope you like them!", 'See the pubs on the map', site_base() . '/track/');
        out(['ok' => true]);
    }
    fail('Not found.', 404);
}
