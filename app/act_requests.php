<?php
declare(strict_types=1);

/** Artists people ask us to add, from the Artists page of Craic Live. The admin adds them, or says no, on /setup-gigs/. */

/** POST /api/act-requests {name, link}: anyone. GET and POST /api/act-requests/no {id}: the admin. */
function act_requests_api(string $method, string $sub): void
{
    $u = current_user();
    if ($method === 'POST' && $sub === '') {
        $b = body();
        $name = clean_text($b['name'] ?? '', 80, 'name') ?? '';
        $key = tours_norm($name);
        if (mb_strlen($name) < 2 || $key === '') fail('Type the band or singer\'s name.');
        $link = trim((string)($b['link'] ?? ''));
        if ($link !== '') {
            if (mb_strlen($link) > 300 || !($link = clean_web($link))) fail('That link doesn\'t look right. You can leave it out.');
        }
        foreach (tours_acts()['acts'] as $a) {
            if (tours_norm($a['name']) === $key) out(['already' => $a['name']]);
        }
        if (rate_limited('act-request:' . client_ip(), 10, 3600)) fail('That\'s a lot of requests. Try again in an hour.', 429);
        $first = !q('SELECT 1 FROM act_requests WHERE key = ?', [$key])->fetch();
        $mine = $u ? q('SELECT id FROM act_requests WHERE key = ? AND user_id = ?', [$key, $u['id']])->fetchColumn() : false;
        if ($mine === false) {
            // Someone else asking for an act that was turned down doesn't bring it back.
            $no = q("SELECT 1 FROM act_requests WHERE key = ? AND status = 'no'", [$key])->fetch();
            q('INSERT INTO act_requests (key, name, link, user_id, status, at) VALUES (?, ?, ?, ?, ?, ?)', [$key, $name, $link ?: null, $u['id'] ?? null, $no ? 'no' : 'new', now()]);
        }
        if ($first && mail_ready() && !rate_limited('act-request-mail', 20, 86400)) {
            $url = cfg('base_url') . '/setup-gigs/#requests';
            $say = "Someone asked for $name on Craic Live." . ($link ? " They gave this link: $link" : '');
            send_mail(cfg('support_email'), "Artist request: $name", "$say\n\nAdd them or say no: $url\n", email_html('Someone asked for an artist', $say, 'Add them or say no', $url));
        }
        out(['ok' => true, 'email' => $u && $u['verified_at'] && mail_ready()]);
    }
    $u = need_user();
    if (!is_admin($u)) fail('Only the admin account can do that.', 403);
    if ($method === 'GET' && $sub === '') {
        out(['requests' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'link' => $r['link'], 'n' => (int)$r['n'], 'at' => (int)$r['first']],
            q("SELECT MIN(id) AS id, name, MAX(link) AS link, COUNT(*) AS n, MIN(at) AS first FROM act_requests WHERE status = 'new' GROUP BY key ORDER BY n DESC, first LIMIT 200")->fetchAll())]);
    }
    if ($method === 'POST' && $sub === 'no') {
        $r = q("SELECT key, name FROM act_requests WHERE id = ? AND status = 'new'", [(int)(body()['id'] ?? 0)])->fetch();
        if (!$r) fail('That one has been dealt with already.', 404);
        q("UPDATE act_requests SET status = 'no' WHERE key = ?", [$r['key']]);
        audit('act-request-no', $u, $r['name']);
        out(['ok' => true]);
    }
    fail('Not found.', 404);
}

/** An act has just gone on the list: close the requests for it, and tell the people who asked. $id: the request it was added from, if its name was corrected. */
function act_request_added(string $name, int $id = 0): void
{
    $keys = [tours_norm($name), (string)q('SELECT key FROM act_requests WHERE id = ?', [$id])->fetchColumn()];
    $who = q("SELECT DISTINCT u.email FROM act_requests r JOIN users u ON u.id = r.user_id WHERE r.key IN (?, ?) AND r.status <> 'added' AND u.verified_at IS NOT NULL", $keys)->fetchAll(PDO::FETCH_COLUMN);
    q("UPDATE act_requests SET status = 'added' WHERE key IN (?, ?)", $keys);
    if (!mail_ready()) return;
    $url = cfg('base_url') . '/band/' . act_slug($name);
    $say = "You asked us to add $name to Craic Live, and they're on. We look for their gigs every night. Add them to your favourites to get an email when tickets come up near you.";
    foreach ($who as $to) send_mail($to, "$name is on Craic Live", "$say\n\nSee their page: $url\n", email_html("$name is on Craic Live", $say, 'See their page', $url));
}
