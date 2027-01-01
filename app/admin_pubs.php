<?php
declare(strict_types=1);

// The admin's list of every pub: contact details, who owns it on Craic Track, whether it has a website (its own,
// or one on craic.online), and how selling it a website is going. Used by public/api/index.php.
//
// Contact details (email, phone, website, Facebook, Instagram) come from OpenStreetMap and Overture Maps, imported
// on the admin page from a file, plus anything the admin types in. They're kept in the database, not in the public
// pubs.json, so the list of pub emails isn't handed to anyone who downloads the map.

const OUTREACH = [
    'contacted' => 'Contacted', 'interested' => 'Interested', 'not_interested' => 'Not interested',
    'signed_up' => 'Signed up', 'do_not_contact' => 'Do not contact',
];
const HOME_AREAS = [
    'manchester' => 'Greater Manchester', 'antrim' => 'Co. Antrim', 'ni' => 'Northern Ireland', 'dublin' => 'Dublin', 'leinster' => 'Leinster',
    'munster' => 'Munster', 'connacht' => 'Connacht', 'ulster' => 'Donegal, Cavan & Monaghan', 'london' => 'London', 'northwest' => 'North West England',
    'yorkshire' => 'Yorkshire', 'northeast' => 'North East England', 'westmids' => 'West Midlands', 'eastmids' => 'East Midlands', 'east' => 'East of England',
    'southeast' => 'South East England', 'southwest' => 'South West England', 'wales' => 'Wales', 'scotland' => 'Scotland',
];

function region_label(string $r): string
{
    return HOME_AREAS[$r] ?? (abroad_areas()[$r]['label'] ?? $r);
}

/** The country a pub's area is in, for grouping the area list. */
function region_country(string $r): string
{
    if (in_array($r, ['dublin', 'leinster', 'munster', 'connacht', 'ulster'], true)) return 'Ireland';
    if (in_array($r, ['antrim', 'ni'], true)) return 'Northern Ireland';
    if (isset(HOME_AREAS[$r])) return in_array($r, ['scotland', 'wales'], true) ? HOME_AREAS[$r] : 'England';
    $a = abroad_areas()[$r] ?? null;
    return $a ? ($a['country'] ?? $a['label']) : 'Elsewhere';
}

function clean_web(?string $v): ?string
{
    $v = trim((string)$v);
    if ($v === '') return null;
    if (!preg_match('#^https?://#i', $v)) $v = 'https://' . $v;
    return filter_var($v, FILTER_VALIDATE_URL) && preg_match('#^https?://[^\s/]+\.[^\s/]+#i', $v) ? mb_substr($v, 0, 400) : null;
}

/** Every pub on the list with what we know about it, as rows for the admin table. */
function admin_pub_rows(): array
{
    $contacts = [];
    foreach (q('SELECT * FROM pub_contacts') as $c) $contacts[$c['pub_id']] = $c;
    $outreach = [];
    foreach (q('SELECT * FROM pub_outreach') as $o) $outreach[$o['pub_id']] = $o;
    $sites = [];
    foreach (q('SELECT * FROM pub_sites') as $s) $sites[$s['pub_id']] = $s;
    $owners = [];
    foreach (q("SELECT c.pub_id, u.name, u.email FROM claims c JOIN users u ON u.id = c.user_id WHERE c.status = 'approved' AND c.pub_id IS NOT NULL") as $o) $owners[$o['pub_id']][] = $o;
    $ratings = q('SELECT pub_id, COUNT(*) n FROM ratings GROUP BY pub_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $hidden = hidden_pubs();
    $rows = [];
    $cache = pub_cache();
    foreach ($cache['live'] as $p) {
        $c = $contacts[$p['id']] ?? null;
        // An empty string the admin saved means "checked: there isn't one", so the map's value doesn't come back.
        $pick = fn($field, $fallback) => $c !== null && $c[$field] !== null ? ($c[$field] === '' ? null : $c[$field]) : ($fallback ?: null);
        $s = $sites[$p['id']] ?? null;
        $o = $outreach[$p['id']] ?? null;
        $rows[] = [
            'id' => $p['id'], 'name' => $p['name'], 'town' => $p['town'] ?: null, 'address' => $p['address'] ?: null,
            'region' => $p['region'], 'area' => region_label($p['region']), 'country' => region_country($p['region']),
            'website' => $pick('website', $p['website'] ?? null), 'phone' => $pick('phone', $p['phone'] ?? null),
            'email' => $pick('email', null), 'facebook' => $pick('facebook', null), 'instagram' => $pick('instagram', null),
            'contactSource' => $c['source'] ?? null,
            'owners' => array_map(fn($x) => ['name' => $x['name'], 'email' => $x['email']], $owners[$p['id']] ?? []),
            'site' => $s ? ['id' => (int)$s['id'], 'url' => site_url($s['slug']), 'visible' => site_visible($s), 'status' => $s['status']] : null,
            'outreach' => $o['status'] ?? null, 'note' => $o['note'] ?? null, 'outreachAt' => $o ? (int)$o['updated_at'] : null,
            'ratings' => (int)($ratings[$p['id']] ?? 0), 'hidden' => isset($hidden[$p['id']]),
            'lat' => $p['lat'], 'lon' => $p['lon'], 'mapPhone' => $p['phone'] ?? null, 'mapWebsite' => $p['website'] ?? null,
            'honorary' => !empty($p['honorary']), 'added' => isset($cache['added'][$p['id']]), 'edited' => isset($cache['edits'][$p['id']]),
            'checked' => !str_starts_with((string)($p['note'] ?? ''), 'Listed as an Irish pub in'),
        ];
    }
    return $rows;
}

/** The effective website of one pub (the admin's answer first, then the map's). */
function pub_website(string $pid): ?string
{
    $c = q('SELECT website FROM pub_contacts WHERE pub_id = ?', [$pid])->fetchColumn();
    if ($c !== false && $c !== null) return $c === '' ? null : $c;
    return (pubs_by_id()[$pid]['website'] ?? null) ?: null;
}

function admin_pub_filter(array $rows, array $f): array
{
    $words = array_filter(explode(' ', mb_strtolower(trim((string)($f['q'] ?? '')))));
    $yes = fn($k) => ($f[$k] ?? '') === 'yes';
    $no = fn($k) => ($f[$k] ?? '') === 'no';
    $out = [];
    foreach ($rows as $r) {
        if (($f['id'] ?? '') !== '' && $r['id'] !== $f['id']) continue;
        $list = $f['list'] ?? '';
        if (in_array($list, ['honorary', 'added', 'edited', 'hidden'], true) && !$r[$list]) continue;
        if ($words) {
            $hay = mb_strtolower($r['name'] . ' ' . $r['town'] . ' ' . $r['address'] . ' ' . $r['area'] . ' ' . $r['email']);
            foreach ($words as $w) if (!str_contains($hay, $w)) continue 2;
        }
        if (($f['country'] ?? '') !== '' && $r['country'] !== $f['country']) continue;
        if (($f['region'] ?? '') !== '' && $r['region'] !== $f['region']) continue;
        $email = $r['email'] || $r['owners'];
        foreach (['website' => (bool)$r['website'], 'email' => $email, 'phone' => (bool)$r['phone'], 'owner' => (bool)$r['owners'], 'site' => (bool)$r['site']] as $k => $has) {
            if (($yes($k) && !$has) || ($no($k) && $has)) continue 2;
        }
        $os = $f['outreach'] ?? '';
        if ($os === 'none' && $r['outreach']) continue;
        if ($os === 'any' && !$r['outreach']) continue;
        if ($os !== '' && $os !== 'none' && $os !== 'any' && $r['outreach'] !== $os) continue;
        // "Prospects": no website of its own or on craic.online, an email to write to, and not told us to stop.
        if (!empty($f['prospects']) && ($r['website'] || $r['site'] || !$email || in_array($r['outreach'], ['not_interested', 'signed_up', 'do_not_contact'], true))) continue;
        $out[] = $r;
    }
    $sort = $f['sort'] ?? 'name';
    usort($out, match ($sort) {
        'area' => fn($a, $b) => [$a['country'], $a['area'], $a['town'], $a['name']] <=> [$b['country'], $b['area'], $b['town'], $b['name']],
        'ratings' => fn($a, $b) => $b['ratings'] <=> $a['ratings'] ?: strcasecmp($a['name'], $b['name']),
        'outreach' => fn($a, $b) => ($b['outreachAt'] ?? 0) <=> ($a['outreachAt'] ?? 0) ?: strcasecmp($a['name'], $b['name']),
        default => fn($a, $b) => strcasecmp(ltrim(preg_replace('/^the\s+/i', '', $a['name'])), ltrim(preg_replace('/^the\s+/i', '', $b['name']))),
    });
    return $out;
}

/** /api/admin/pubs : the list (filtered, a page at a time, or all of it as a spreadsheet), and changes to one pub. */
function admin_pubs(array $u, string $method, array $parts): void
{
    $pid = (string)($parts[2] ?? '');
    admin_pub_details($u, $method, $pid, (string)($parts[3] ?? ''));
    if ($method === 'GET' && $pid === '') {
        $rows = admin_pub_rows();
        $list = admin_pub_filter($rows, $_GET);
        if (($_GET['format'] ?? '') === 'csv') {
            audit('pubs-exported', $u, null, ['rows' => count($list), 'filter' => array_intersect_key($_GET, array_flip(['q', 'country', 'region', 'website', 'email', 'phone', 'owner', 'site', 'outreach', 'prospects']))]);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="craic-pubs-' . date('Y-m-d') . '.csv"');
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF"); // so Excel reads the accents right
            // Nothing from pub data can start a spreadsheet formula: phone numbers like +353 get a leading space, anything else a '.
            $cell = fn($v) => !is_string($v) ? $v : (preg_match('/^\+[0-9 ()-]+$/', $v) ? ' ' . $v : (preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v));
            fputcsv($f, ['Pub', 'Town', 'Area', 'Country', 'Address', 'Email', 'Owner on Craic Track', 'Owner email', 'Phone', 'Website', 'Facebook', 'Instagram', 'Craic Online site', 'Status', 'Note', 'Ratings', 'Craic Track link'], ',', '"', '');
            foreach ($list as $r) {
                fputcsv($f, array_map($cell, [$r['name'], $r['town'], $r['area'], $r['country'], $r['address'], $r['email'],
                    implode('; ', array_column($r['owners'], 'name')), implode('; ', array_column($r['owners'], 'email')),
                    $r['phone'], $r['website'], $r['facebook'], $r['instagram'], $r['site']['url'] ?? '', OUTREACH[$r['outreach']] ?? '', $r['note'],
                    $r['ratings'], site_base() . '/track/?pub=' . rawurlencode($r['id'])]), ',', '"', '');
            }
            fclose($f);
            exit;
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $per = 50;
        $count = fn($fn) => count(array_filter($rows, $fn));
        $countries = [];
        foreach ($rows as $r) {
            $countries[$r['country']]['n'] = ($countries[$r['country']]['n'] ?? 0) + 1;
            $countries[$r['country']]['areas'][$r['region']] = $r['area'];
        }
        ksort($countries);
        foreach ($countries as &$c) asort($c['areas']);
        unset($c);
        out([
            'pubs' => array_slice($list, ($page - 1) * $per, $per), 'total' => count($list), 'page' => $page, 'pages' => max(1, (int)ceil(count($list) / $per)),
            'stats' => [
                'all' => count($rows),
                'honorary' => $count(fn($r) => $r['honorary']),
                'added' => $count(fn($r) => $r['added']),
                'website' => $count(fn($r) => $r['website']),
                'email' => $count(fn($r) => $r['email'] || $r['owners']),
                'noWebsite' => $count(fn($r) => !$r['website']),
                'prospects' => count(admin_pub_filter($rows, ['prospects' => 1])),
                'sites' => $count(fn($r) => $r['site']),
                'owners' => $count(fn($r) => $r['owners']),
                'contacted' => $count(fn($r) => $r['outreach']),
            ],
            'areas' => HOME_AREAS + array_map(fn($a) => $a['label'] . (!empty($a['country']) ? ', ' . $a['country'] : ''), abroad_areas()),
            'countries' => $countries, 'outreach' => OUTREACH,
            'contacts' => q('SELECT COUNT(*) n, MAX(updated_at) at FROM pub_contacts WHERE source <> ?', ['admin'])->fetch(),
        ]);
    }
    if ($method === 'POST' && $pid === 'import') {
        // A contacts file made from OpenStreetMap and Overture Maps: {"pubId": {"email": ..., "website": ..., ...}}
        $raw = (string)file_get_contents('php://input', false, null, 0, 20_000_001);
        $data = json_decode($raw, true);
        if (!is_array($data) || !$data) fail('That isn\'t a contacts file.');
        $known = pub_ids();
        $n = 0;
        db()->beginTransaction();
        foreach ($data as $id => $c) {
            if (!is_string($id) || !isset($known[$id]) || !is_array($c)) continue;
            $email = trim((string)($c['email'] ?? ''));
            $email = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : null;
            $phone = trim((string)($c['phone'] ?? ''));
            $phone = $phone !== '' && preg_match('/^[0-9+() .\/-]{6,40}$/', $phone) ? $phone : null;
            $vals = [$email, clean_web($c['website'] ?? null), $phone, clean_web($c['facebook'] ?? null), clean_web($c['instagram'] ?? null)];
            if (!array_filter($vals)) continue;
            // Never overwrite what the admin typed in by hand.
            q("INSERT INTO pub_contacts (pub_id, email, website, phone, facebook, instagram, source, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
               ON CONFLICT(pub_id) DO UPDATE SET email = excluded.email, website = excluded.website, phone = excluded.phone, facebook = excluded.facebook,
               instagram = excluded.instagram, source = excluded.source, updated_at = excluded.updated_at WHERE pub_contacts.source <> 'admin'",
                [$id, ...$vals, mb_substr((string)($c['source'] ?? 'import'), 0, 40), now()]);
            $n++;
        }
        db()->commit();
        audit('pub-contacts-imported', $u, null, ['pubs' => $n]);
        out(['ok' => true, 'imported' => $n]);
    }
    if ($pid === '' || !isset(pub_ids()[$pid])) fail('Unknown pub.', 404);
    $b = body();
    if ($method === 'POST' && ($parts[3] ?? '') === 'outreach') {
        $status = (string)($b['status'] ?? '');
        $note = trim(mb_substr(str_replace("\r", '', (string)($b['note'] ?? '')), 0, 1000));
        if ($status === '' && $note === '') q('DELETE FROM pub_outreach WHERE pub_id = ?', [$pid]);
        else {
            if ($status !== '' && !isset(OUTREACH[$status])) fail('Pick a status from the list.');
            q('INSERT INTO pub_outreach (pub_id, status, note, updated_by, updated_at) VALUES (?, ?, ?, ?, ?)
               ON CONFLICT(pub_id) DO UPDATE SET status = excluded.status, note = excluded.note, updated_by = excluded.updated_by, updated_at = excluded.updated_at',
                [$pid, $status ?: null, $note ?: null, $u['id'], now()]);
        }
        audit('pub-outreach', $u, $pid, ['status' => $status]);
        out(['ok' => true]);
    }
    if ($method === 'POST') {
        // Contact details typed in by the admin. A blank box means "there isn't one".
        $email = trim((string)($b['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address doesn\'t look right.');
        $phone = trim((string)($b['phone'] ?? ''));
        if ($phone !== '' && !preg_match('/^[0-9+() .\/-]{6,40}$/', $phone)) fail('That phone number doesn\'t look right.');
        $web = [];
        foreach (['website', 'facebook', 'instagram'] as $k) {
            $v = trim((string)($b[$k] ?? ''));
            $web[$k] = $v === '' ? '' : clean_web($v);
            if ($web[$k] === null) fail("The $k link doesn't look right.");
        }
        q("INSERT INTO pub_contacts (pub_id, email, website, phone, facebook, instagram, source, updated_at) VALUES (?, ?, ?, ?, ?, ?, 'admin', ?)
           ON CONFLICT(pub_id) DO UPDATE SET email = excluded.email, website = excluded.website, phone = excluded.phone, facebook = excluded.facebook,
           instagram = excluded.instagram, source = 'admin', updated_at = excluded.updated_at",
            [$pid, mb_strtolower($email), $web['website'], $phone, $web['facebook'], $web['instagram'], now()]);
        audit('pub-contacts-changed', $u, $pid);
        $row = array_values(array_filter(admin_pub_rows(), fn($r) => $r['id'] === $pid))[0];
        out(['pub' => $row]);
    }
    fail('Not found.', 404);
}

/** /api/admin/settings : how the site is set up, in one place. */
/** Plain checks for the Security card in Settings: nothing here is a secret itself. */
function admin_security(): array
{
    $dir = dirname((string)cfg('db_path'));
    $files = [];
    foreach (['secret.key', 'mail.json', 'stripe.json'] as $f) {
        if (is_file("$dir/$f")) $files[$f] = (fileperms("$dir/$f") & 0077) === 0;
    }
    $public = realpath(__DIR__ . '/../public');
    $c = fn($sql, $a = []) => (int)q($sql, $a)->fetchColumn();
    return [
        'https' => str_starts_with((string)cfg('base_url'), 'https://'),
        'files' => $files,
        'dataPrivate' => $public && !str_starts_with((string)realpath($dir), $public),
        'failed24h' => $c("SELECT COUNT(*) FROM audit_log WHERE action = 'login-failed' AND at >= ?", [now() - 86400]),
        'failed7d' => $c("SELECT COUNT(*) FROM audit_log WHERE action = 'login-failed' AND at >= ?", [now() - 7 * 86400]),
        'adminLogins' => array_map(fn($r) => ['who' => $r['who'], 'at' => (int)$r['at']],
            q("SELECT who, at FROM audit_log WHERE action = 'login' AND LOWER(who) IN (" . implode(',', array_fill(0, count((array)cfg('admin_emails', ['support@craic.online'])), '?')) . ") ORDER BY at DESC LIMIT 5",
                array_map('strtolower', (array)cfg('admin_emails', ['support@craic.online'])))->fetchAll()),
    ];
}

function admin_settings(): void
{
    $st = cfg('stripe');
    $app = json_decode((string)@file_get_contents(__DIR__ . '/../public/app-version.json'), true) ?: [];
    $c = fn($sql, $a = []) => (int)q($sql, $a)->fetchColumn();
    $tours = is_file(tours_dir() . '/tours.json') ? json_decode((string)file_get_contents(tours_dir() . '/tours.json'), true) : null;
    out([
        'email' => ['ready' => mail_ready(), 'from' => cfg('mail')['from_email'] ?? null, 'support' => cfg('support_email')],
        'payments' => ['ready' => stripe_ready(), 'mode' => $st['mode'] ?? null, 'account' => $st['account'] ?? null, 'since' => $st['at'] ?? null,
            'price' => SITE_PRICE_PENCE / 100, 'graceDays' => SITE_GRACE_DAYS],
        'gigs' => ['ticketmaster' => (bool)tours_key('ticketmaster'), 'skiddle' => (bool)tours_key('skiddle'), 'acts' => count(tours_acts()['acts'] ?? []),
            'gigs' => is_array($tours) ? count($tours['gigs'] ?? $tours['events'] ?? []) : 0, 'updated' => is_array($tours) ? ($tours['updated'] ?? $tours['at'] ?? null) : null],
        'app' => $app,
        'admins' => (array)cfg('admin_emails', ['support@craic.online']),
        'counts' => [
            'users' => $c('SELECT COUNT(*) FROM users'), 'pubs' => count(pub_ids()), 'owners' => $c("SELECT COUNT(DISTINCT pub_id) FROM claims WHERE status = 'approved'"),
            'pendingClaims' => $c("SELECT COUNT(*) FROM claims WHERE status = 'pending'"), 'sites' => $c('SELECT COUNT(*) FROM pub_sites'),
            'news' => $c('SELECT COUNT(*) FROM news_posts WHERE published_at IS NOT NULL'), 'contacts' => $c("SELECT COUNT(*) FROM pub_contacts WHERE email IS NOT NULL AND email <> ''"),
        ],
        'security' => admin_security(),
        'server' => ['php' => PHP_VERSION, 'database' => round((float)@filesize(cfg('db_path')) / 1048576, 1), 'time' => date('j M Y H:i T')],
    ]);
}
