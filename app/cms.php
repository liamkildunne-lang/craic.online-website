<?php
declare(strict_types=1);

// The website builder: who can edit (roles), the picture library, and pages made of blocks.
//
// Roles: the emails in config.php are the owners (always admins, can't be removed). An owner can make
// other people admins; any admin can make people editors. Editors can write news, build pages and use
// the picture library, but can't see sign-ups, payments, settings or anything private.
//
// Pictures are re-drawn on the server (which strips location and camera details), given a random name
// and saved in public/uploads/ as .webp. Nothing someone uploads is ever run or served as anything else.
//
// Pages: craic.online/{slug}, built from blocks (a big picture with words, text, a picture, a gallery...).
// The built-in pages also have "sections" where blocks can be added (marked <!-- area:name --> in the HTML).

const ROLES_STAFF = ['admin' => 'Admin', 'editor' => 'Editor'];
const MEDIA_MAX_BYTES = 7_500_000;
const BLOCK_TYPES = ['hero', 'text', 'image', 'gallery', 'media_text', 'cards', 'button', 'quote', 'spacer'];
const BLOCK_BGS = ['none', 'cream', 'white', 'green', 'dark'];
/** The sections on the built-in pages where blocks can go: name => [label, page]. */
const PAGE_AREAS = [
    'home-top' => ['Home page, under the big video', '/'],
    'home-bottom' => ['Home page, above "Get in touch"', '/'],
    'for-pubs' => ['For pubs page, above the questions', '/for-pubs/'],
    'gaa' => ['Craic GAA 27 page, at the bottom', '/craic-gaa-27/'],
    'prices' => ['Pint price league, at the bottom', '/prices/'],
    'crawl' => ['Pub crawl planner, at the bottom', '/crawl/'],
    'news-top' => ['News page, above the posts', '/news/'],
];

/* ---------- roles ---------- */

function staff_role(array $u): ?string
{
    if (admin_listed($u)) return 'owner';
    $r = $u['role'] ?? null;
    return isset(ROLES_STAFF[$r]) ? $r : null;
}

function is_editor(array $u): bool
{
    if (is_admin($u)) return true;
    return ($u['role'] ?? null) === 'editor' && (!empty($u['verified_at']) || !empty($u['email_proven_at']));
}

function need_editor(): array
{
    $u = need_user();
    if (!is_editor($u)) fail('Only admins and editors can do that.', 403);
    return $u;
}

/** POST admin/users/{id}/role {role: admin|editor|'', password} */
function admin_set_role(array $me, int $id, array $b): never
{
    if (rate_limited('role:' . $me['id'], 10, 600)) fail('Too many tries. Wait ten minutes.', 429);
    $role = (string)($b['role'] ?? '');
    if ($role !== '' && !isset(ROLES_STAFF[$role])) fail('Pick admin, editor or no role.');
    // Changing who runs the site needs your password again, so an unlocked computer isn't enough.
    $hash = (string)q('SELECT password_hash FROM users WHERE id = ?', [$me['id']])->fetchColumn();
    if (!password_verify((string)($b['password'] ?? ''), $hash)) {
        audit('role-change-refused', $me, (string)$id, ['reason' => 'wrong password']);
        fail('That password isn\'t right.', 403);
    }
    $t = q('SELECT * FROM users WHERE id = ?', [$id])->fetch();
    if (!$t) fail('Not found.', 404);
    if ((int)$t['id'] === (int)$me['id']) fail('You can\'t change your own role.');
    if (admin_listed($t)) fail('This is an owner account (set on the server), so its role can\'t be changed here.');
    $was = $t['role'] ?? null;
    $owner = admin_listed($me);
    if (($role === 'admin' || $was === 'admin') && !$owner) fail('Only an owner can make someone an admin or take it away.', 403);
    if ($role !== '' && empty($t['verified_at'])) fail('They need to confirm their email address first.');
    q('UPDATE users SET role = ? WHERE id = ?', [$role === '' ? null : $role, $id]);
    audit('role-changed', $me, $t['email'], ['from' => $was, 'to' => $role ?: null]);
    if ($role !== '' && mail_ready()) {
        $what = $role === 'admin' ? 'an admin' : 'an editor';
        $can = $role === 'admin' ? 'You can now look after the whole site from the admin page.' : 'You can now write news, build pages and add pictures from the admin page.';
        try {
            send_mail($t['email'], "You're now $what on craic.online",
                "Hello {$t['name']},\n\n{$me['name']} has made you $what on craic.online. $can\n\n" . rtrim((string)cfg('base_url'), '/') . "/admin/\n\nIf you weren't expecting this, reply to this email.",
                email_html("You're now $what on craic.online", "{$me['name']} has made you $what on craic.online. $can If you weren't expecting this, reply to this email.", 'Open the admin page', rtrim((string)cfg('base_url'), '/') . '/admin/'));
        } catch (Throwable $e) { /* the role is set either way */ }
    }
    out(['ok' => true, 'role' => $role ?: null]);
}

/* ---------- the picture library ---------- */

function media_dir(): string
{
    return dirname(__DIR__) . '/public/uploads';
}

function media_url(string $file, bool $thumb = false): string
{
    return '/uploads/' . ($thumb ? 't-' : '') . $file;
}

function media_ok(string $file): bool
{
    return (bool)preg_match('/^m-[a-f0-9]{16}\.webp$/', $file) && is_file(media_dir() . '/' . $file);
}

function media_out(array $m): array
{
    return ['id' => (int)$m['id'], 'file' => $m['file'], 'url' => media_url($m['file']), 'thumb' => media_url($m['file'], true),
        'w' => (int)$m['w'], 'h' => (int)$m['h'], 'bytes' => (int)$m['bytes'], 'alt' => (string)$m['alt'], 'title' => (string)$m['title'],
        'by' => $m['uploader'] ?? null, 'at' => (int)$m['created_at']];
}

/** Every place a picture is used, so deleting one doesn't leave a hole somewhere. */
function media_used(string $file): array
{
    $where = [];
    foreach (q('SELECT slug, title, blocks FROM pages') as $p) if (str_contains((string)$p['blocks'], $file)) $where[] = 'Page: ' . $p['title'];
    foreach (q('SELECT area, blocks FROM page_areas') as $a) if (str_contains((string)$a['blocks'], $file)) $where[] = 'Section: ' . (PAGE_AREAS[$a['area']][0] ?? $a['area']);
    foreach (q('SELECT title FROM news_posts WHERE body LIKE ? OR image = ?', ['%' . $file . '%', 'u/' . $file]) as $n) $where[] = 'News: ' . $n['title'];
    $seo = setting('seo');
    if (is_array($seo) && str_contains(json_encode($seo), $file)) $where[] = 'SEO share picture';
    foreach (tours_acts()['acts'] as $a) if (str_contains(act_info($a['name'])['pic'], $file)) $where[] = 'Musician: ' . $a['name'];
    return $where;
}

function media_save(string $raw, array $u, string $alt): array
{
    if (strlen($raw) < 100) fail('Choose a picture.');
    if (strlen($raw) > MEDIA_MAX_BYTES) fail('That picture is too big. Try one under 7 MB.');
    $info = @getimagesizefromstring($raw);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) fail('That isn\'t a picture we can use. Try a JPG, PNG or WebP.');
    if ($info[0] * $info[1] > 50_000_000) fail('That picture is too big. Try a smaller one.');
    $src = @imagecreatefromstring($raw);
    if (!$src) fail('That picture couldn\'t be read. Try another one.');
    // Phone photos are often stored on their side with a note to turn them: turn them properly.
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($raw));
        $rot = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
        if ($rot) $src = imagerotate($src, $rot, 0) ?: $src;
    }
    $dir = media_dir();
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $file = 'm-' . bin2hex(random_bytes(8)) . '.webp';
    $w = imagesx($src); $h = imagesy($src);
    $size = [0, 0];
    foreach ([['', 2400, 82], ['t-', 640, 74]] as [$pre, $max, $quality]) {
        $k = min(1, $max / max($w, $h));
        $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        if (!imagewebp($dst, "$dir/$pre$file", $quality)) fail('Couldn\'t save the picture. Try again.', 500);
        chmod("$dir/$pre$file", 0644);
        if ($pre === '') $size = [$nw, $nh];
    }
    q('INSERT INTO media (file, w, h, bytes, alt, title, uploaded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$file, $size[0], $size[1], (int)filesize("$dir/$file"), $alt, '', $u['id'], now()]);
    $id = (int)db()->lastInsertId();
    audit('media-uploaded', $u, $file);
    return media_out(q('SELECT * FROM media WHERE id = ?', [$id])->fetch());
}

/** /api/admin/media: GET list, POST (raw picture; ?alt=) upload, POST {id} {alt,title}, DELETE {id} */
function admin_media(array $u, string $method, array $parts): never
{
    $id = (int)($parts[2] ?? 0);
    if ($method === 'GET') {
        $qq = trim((string)($_GET['q'] ?? ''));
        $rows = q("SELECT m.*, u.name uploader FROM media m LEFT JOIN users u ON u.id = m.uploaded_by"
            . ($qq !== '' ? ' WHERE m.alt LIKE ? OR m.title LIKE ?' : '') . ' ORDER BY m.id DESC LIMIT 500', $qq !== '' ? ["%$qq%", "%$qq%"] : [])->fetchAll();
        out(['media' => array_map('media_out', $rows)]);
    }
    if ($method === 'POST' && !$id) {
        if (rate_limited('media:' . $u['id'], 120, 3600)) fail('That\'s a lot of pictures for one hour. Try again later.', 429);
        $raw = (string)file_get_contents('php://input', false, null, 0, MEDIA_MAX_BYTES + 1);
        $alt = clean_text($_GET['alt'] ?? '', 200, 'description') ?? '';
        out(['media' => media_save($raw, $u, $alt)]);
    }
    $m = $id ? q('SELECT * FROM media WHERE id = ?', [$id])->fetch() : null;
    if (!$m) fail('Not found.', 404);
    if ($method === 'POST') {
        $b = body();
        q('UPDATE media SET alt = ?, title = ? WHERE id = ?', [clean_text($b['alt'] ?? '', 200, 'description') ?? '', clean_text($b['title'] ?? '', 120, 'name') ?? '', $id]);
        out(['media' => media_out(q('SELECT * FROM media WHERE id = ?', [$id])->fetch())]);
    }
    if ($method === 'DELETE') {
        $used = media_used($m['file']);
        if ($used && ($_GET['force'] ?? '') !== '1') out(['used' => $used], 409);
        q('DELETE FROM media WHERE id = ?', [$id]);
        @unlink(media_dir() . '/' . $m['file']);
        @unlink(media_dir() . '/t-' . $m['file']);
        audit('media-deleted', $u, $m['file'], ['usedOn' => $used]);
        out(['ok' => true]);
    }
    fail('Not found.', 404);
}

/* ---------- blocks ---------- */

function block_url($v): string
{
    $v = trim((string)$v);
    if ($v === '') return '';
    if (strlen($v) > 500 || !preg_match('#^(https?://[^\s<>"]+|mailto:[^\s<>"]+|tel:[0-9 +()-]+|/(?!/)[^\s<>"]*|\#[A-Za-z0-9_-]+)$#i', $v)) fail('Links must start with https://, mailto:, tel:, / (a page on this site) or #.');
    return $v;
}

function block_img($v): string
{
    $v = basename((string)$v);
    if ($v === '') return '';
    if (!media_ok($v) || !q('SELECT 1 FROM media WHERE file = ?', [$v])->fetchColumn()) fail('Pick the picture from the picture library.');
    return $v;
}

/** Checks and tidies a page's blocks. Only the fields listed here are kept; everything else is dropped. */
function blocks_clean($blocks): array
{
    if (!is_array($blocks)) return [];
    if (count($blocks) > 60) fail('That\'s a lot of blocks: keep it under 60.');
    $s = fn($v, $max, $what) => (string)(clean_text($v ?? '', $max, $what) ?? '');
    $md = function ($v, $max = 20000) {
        $t = trim(str_replace("\r", '', (string)($v ?? '')));
        if (mb_strlen($t) > $max) fail("Keep each piece of text under $max characters.");
        return $t;
    };
    $pick = fn($v, array $ok) => in_array($v, $ok, true) ? $v : $ok[0];
    $out = [];
    foreach ($blocks as $b) {
        if (!is_array($b) || !in_array($b['type'] ?? '', BLOCK_TYPES, true)) continue;
        $t = $b['type'];
        $c = ['type' => $t, 'bg' => $pick($b['bg'] ?? 'none', BLOCK_BGS)];
        switch ($t) {
            case 'hero':
                $c += ['image' => block_img($b['image'] ?? ''), 'heading' => $s($b['heading'] ?? '', 120, 'heading'), 'text' => $s($b['text'] ?? '', 600, 'words'),
                    'buttonText' => $s($b['buttonText'] ?? '', 40, 'button'), 'buttonUrl' => block_url($b['buttonUrl'] ?? ''), 'height' => $pick($b['height'] ?? 'medium', ['medium', 'tall', 'short'])];
                break;
            case 'text':
                $c += ['md' => $md($b['md'] ?? ''), 'align' => $pick($b['align'] ?? 'left', ['left', 'center'])];
                break;
            case 'image':
                $c += ['image' => block_img($b['image'] ?? ''), 'caption' => $s($b['caption'] ?? '', 200, 'caption'), 'size' => $pick($b['size'] ?? 'normal', ['normal', 'wide', 'full']), 'link' => block_url($b['link'] ?? '')];
                break;
            case 'gallery':
                $imgs = array_slice(array_values(array_filter(array_map('block_img', is_array($b['images'] ?? null) ? $b['images'] : []))), 0, 30);
                $c += ['images' => $imgs, 'columns' => in_array((int)($b['columns'] ?? 3), [2, 3, 4], true) ? (int)$b['columns'] : 3];
                break;
            case 'media_text':
                $c += ['image' => block_img($b['image'] ?? ''), 'md' => $md($b['md'] ?? '', 5000), 'side' => $pick($b['side'] ?? 'left', ['left', 'right']),
                    'buttonText' => $s($b['buttonText'] ?? '', 40, 'button'), 'buttonUrl' => block_url($b['buttonUrl'] ?? '')];
                break;
            case 'cards':
                $items = [];
                foreach (array_slice(is_array($b['items'] ?? null) ? $b['items'] : [], 0, 8) as $it) {
                    if (!is_array($it)) continue;
                    $items[] = ['image' => block_img($it['image'] ?? ''), 'title' => $s($it['title'] ?? '', 80, 'card title'), 'text' => $s($it['text'] ?? '', 300, 'card words'), 'url' => block_url($it['url'] ?? '')];
                }
                $c += ['heading' => $s($b['heading'] ?? '', 120, 'heading'), 'items' => $items];
                break;
            case 'button':
                $c += ['buttonText' => $s($b['buttonText'] ?? '', 40, 'button'), 'buttonUrl' => block_url($b['buttonUrl'] ?? ''), 'style' => $pick($b['style'] ?? 'gold', ['gold', 'green', 'outline']), 'align' => $pick($b['align'] ?? 'left', ['left', 'center'])];
                break;
            case 'quote':
                $c += ['text' => $s($b['text'] ?? '', 500, 'quote'), 'who' => $s($b['who'] ?? '', 80, 'name')];
                break;
            case 'spacer':
                $c += ['size' => $pick($b['size'] ?? 'medium', ['medium', 'small', 'large']), 'line' => !empty($b['line'])];
                break;
        }
        $out[] = $c;
    }
    return $out;
}

/** The blocks as HTML. Everything people typed is escaped; text blocks use the same simple marks as news posts. */
function blocks_html(array $blocks): string
{
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $alts = [];
    $alt = function (string $f) use (&$alts): string {
        if (!array_key_exists($f, $alts)) $alts[$f] = (string)(q('SELECT alt FROM media WHERE file = ?', [$f])->fetchColumn() ?: '');
        return $alts[$f];
    };
    $img = fn(string $f, string $cls = '', bool $thumb = false) => $f === '' ? '' : '<img src="' . $e(media_url($f, $thumb)) . '" alt="' . $e($alt($f)) . '" loading="lazy" decoding="async"' . ($cls ? ' class="' . $cls . '"' : '') . '>';
    $ext = fn(string $u) => preg_match('#^https?://#i', $u) && !str_starts_with($u, rtrim((string)cfg('base_url'), '/')) ? ' rel="noopener" target="_blank"' : '';
    $btn = fn(string $t, string $u, string $style = 'gold') => $t !== '' && $u !== '' ? '<a class="btn' . ($style === 'green' ? ' green' : ($style === 'outline' ? ' ghost' : '')) . '" href="' . $e($u) . '"' . $ext($u) . '>' . $e($t) . '</a>' : '';
    $html = '';
    foreach ($blocks as $b) {
        $bg = $b['bg'] ?? 'none';
        $open = '<section class="blk blk-' . $e(str_replace('_', '-', $b['type'])) . ' bg-' . $e($bg) . '">';
        switch ($b['type']) {
            case 'hero':
                $html .= '<section class="blk blk-hero h-' . $e($b['height']) . '">' . ($b['image'] ? $img($b['image'], 'blk-hero-bg') : '')
                    . '<div class="wrap blk-hero-in">' . ($b['heading'] !== '' ? '<h2>' . $e($b['heading']) . '</h2>' : '')
                    . ($b['text'] !== '' ? '<p>' . nl2br($e($b['text'])) . '</p>' : '') . $btn($b['buttonText'], $b['buttonUrl']) . '</div></section>';
                break;
            case 'text':
                $html .= $open . '<div class="wrap blk-prose' . ($b['align'] === 'center' ? ' center' : '') . '">' . news_html($b['md']) . '</div></section>';
                break;
            case 'image':
                if ($b['image'] === '') break;
                $pic = $img($b['image']);
                if ($b['link'] !== '') $pic = '<a href="' . $e($b['link']) . '"' . $ext($b['link']) . '>' . $pic . '</a>';
                $html .= $open . '<figure class="' . ($b['size'] === 'full' ? 'blk-full' : 'wrap') . ' blk-fig s-' . $e($b['size']) . '">' . $pic
                    . ($b['caption'] !== '' ? '<figcaption>' . $e($b['caption']) . '</figcaption>' : '') . '</figure></section>';
                break;
            case 'gallery':
                if (!$b['images']) break;
                $html .= $open . '<div class="wrap blk-gallery cols-' . (int)$b['columns'] . '">'
                    . implode('', array_map(fn($f) => '<a href="' . $e(media_url($f)) . '" target="_blank" rel="noopener">' . $img($f, '', true) . '</a>', $b['images'])) . '</div></section>';
                break;
            case 'media_text':
                $html .= $open . '<div class="wrap blk-mt side-' . $e($b['side']) . '"><div class="blk-mt-img">' . $img($b['image']) . '</div>'
                    . '<div class="blk-mt-text blk-prose">' . news_html($b['md']) . $btn($b['buttonText'], $b['buttonUrl'], 'green') . '</div></div></section>';
                break;
            case 'cards':
                $cards = '';
                foreach ($b['items'] as $it) {
                    $inner = ($it['image'] ? $img($it['image'], '', true) : '') . '<div class="blk-card-in">' . ($it['title'] !== '' ? '<h3>' . $e($it['title']) . '</h3>' : '')
                        . ($it['text'] !== '' ? '<p>' . $e($it['text']) . '</p>' : '') . '</div>';
                    $cards .= $it['url'] !== '' ? '<a class="blk-card" href="' . $e($it['url']) . '"' . $ext($it['url']) . '>' . $inner . '</a>' : '<div class="blk-card">' . $inner . '</div>';
                }
                $html .= $open . '<div class="wrap">' . ($b['heading'] !== '' ? '<h2 class="blk-h">' . $e($b['heading']) . '</h2>' : '') . '<div class="blk-cards">' . $cards . '</div></div></section>';
                break;
            case 'button':
                $html .= $open . '<div class="wrap blk-btn' . ($b['align'] === 'center' ? ' center' : '') . '">' . $btn($b['buttonText'], $b['buttonUrl'], $b['style']) . '</div></section>';
                break;
            case 'quote':
                if ($b['text'] === '') break;
                $html .= $open . '<div class="wrap"><blockquote class="blk-quote-in"><p>' . $e($b['text']) . '</p>' . ($b['who'] !== '' ? '<cite>' . $e($b['who']) . '</cite>' : '') . '</blockquote></div></section>';
                break;
            case 'spacer':
                $html .= '<div class="blk-space s-' . $e($b['size']) . '">' . ($b['line'] ? '<hr class="wrap">' : '') . '</div>';
                break;
        }
    }
    return $html;
}

/** The blocks saved for a section of a built-in page, as HTML (empty if there are none). */
function area_html(string $area): string
{
    $raw = q('SELECT blocks FROM page_areas WHERE area = ?', [$area])->fetchColumn();
    $blocks = $raw ? json_decode((string)$raw, true) : [];
    return is_array($blocks) && $blocks ? '<div class="blk-area" data-area="' . htmlspecialchars($area) . '">' . blocks_html($blocks) . '</div>' : '';
}

/** Puts each section's blocks where the page has <!-- area:name --> */
function areas_fill(string $html): string
{
    return preg_replace_callback('/<!-- area:([a-z-]+) -->/', fn($m) => isset(PAGE_AREAS[$m[1]]) ? area_html($m[1]) : '', $html);
}

/* ---------- pages ---------- */

function page_slug_problem(string $slug, int $id = 0): ?string
{
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,58}[a-z0-9])?$/', $slug)) return 'Use small letters, numbers and dashes for the address, like about-us.';
    if (in_array($slug, SITE_RESERVED, true) || file_exists(dirname(__DIR__) . '/public/' . $slug)) return 'That address is already used by part of craic.online.';
    if (q('SELECT 1 FROM pub_sites WHERE slug = ?', [$slug])->fetchColumn()) return 'A pub website already uses that address.';
    $row = q('SELECT id FROM pages WHERE slug = ?', [$slug])->fetch();
    if ($row && (int)$row['id'] !== $id) return 'Another page already uses that address.';
    return null;
}

function page_out(array $p, bool $full = false): array
{
    $o = ['id' => (int)$p['id'], 'slug' => $p['slug'], 'title' => $p['title'], 'description' => (string)$p['description'], 'status' => $p['status'],
        'inMenu' => (bool)$p['in_menu'], 'inFooter' => (bool)$p['in_footer'], 'image' => (string)$p['image'], 'updated' => (int)$p['updated_at'],
        'url' => rtrim((string)cfg('base_url'), '/') . '/' . $p['slug']];
    if ($full) $o['blocks'] = json_decode((string)$p['blocks'], true) ?: [];
    return $o;
}

/** /api/admin/pages: GET list (+ the sections), GET {id}, POST save, DELETE {id}, GET/POST area/{name} */
function admin_pages(array $u, string $method, array $parts): never
{
    $id = (int)($parts[2] ?? 0);
    if (($parts[2] ?? '') === 'area') {
        $area = (string)($parts[3] ?? '');
        if (!isset(PAGE_AREAS[$area])) fail('Not found.', 404);
        if ($method === 'GET') {
            $raw = q('SELECT blocks FROM page_areas WHERE area = ?', [$area])->fetchColumn();
            out(['area' => $area, 'label' => PAGE_AREAS[$area][0], 'page' => PAGE_AREAS[$area][1], 'blocks' => $raw ? json_decode((string)$raw, true) : []]);
        }
        if ($method !== 'POST') fail('Not found.', 404);
        $blocks = blocks_clean(body()['blocks'] ?? []);
        q('INSERT INTO page_areas (area, blocks, updated_by, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT(area) DO UPDATE SET blocks = excluded.blocks, updated_by = excluded.updated_by, updated_at = excluded.updated_at',
            [$area, json_encode($blocks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $u['id'], now()]);
        audit('section-saved', $u, $area, ['blocks' => count($blocks)]);
        out(['ok' => true, 'blocks' => $blocks]);
    }
    if ($method === 'GET' && !$id) {
        $areas = [];
        foreach (PAGE_AREAS as $k => [$label, $page]) {
            $raw = q('SELECT blocks, updated_at FROM page_areas WHERE area = ?', [$k])->fetch();
            $areas[] = ['area' => $k, 'label' => $label, 'page' => $page, 'blocks' => $raw ? count(json_decode((string)$raw['blocks'], true) ?: []) : 0, 'updated' => $raw ? (int)$raw['updated_at'] : null];
        }
        out(['pages' => array_map('page_out', q('SELECT * FROM pages ORDER BY updated_at DESC')->fetchAll()), 'areas' => $areas]);
    }
    if ($method === 'GET') {
        $p = q('SELECT * FROM pages WHERE id = ?', [$id])->fetch();
        if (!$p) fail('Not found.', 404);
        out(['page' => page_out($p, true)]);
    }
    if ($method === 'DELETE' && $id) {
        $p = q('SELECT * FROM pages WHERE id = ?', [$id])->fetch();
        if (!$p) fail('Not found.', 404);
        q('DELETE FROM pages WHERE id = ?', [$id]);
        audit('page-deleted', $u, $p['slug'], ['title' => $p['title']]);
        out(['ok' => true]);
    }
    if ($method !== 'POST') fail('Not found.', 404);
    $b = body();
    $title = clean_text($b['title'] ?? '', 120, 'title');
    if (!$title) fail('Give the page a title.');
    $slug = strtolower(trim((string)($b['slug'] ?? '')));
    if ($slug === '') $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: $title)), '-');
    $pid = (int)($b['id'] ?? 0);
    if ($why = page_slug_problem($slug, $pid)) fail($why);
    $desc = clean_text($b['description'] ?? '', 300, 'description') ?? '';
    $image = block_img($b['image'] ?? '');
    $status = ($b['status'] ?? '') === 'published' ? 'published' : 'draft';
    $blocks = json_encode(blocks_clean($b['blocks'] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $menu = !empty($b['inMenu']) ? 1 : 0;
    $foot = !empty($b['inFooter']) ? 1 : 0;
    if ($pid) {
        if (!q('SELECT 1 FROM pages WHERE id = ?', [$pid])->fetchColumn()) fail('Not found.', 404);
        q('UPDATE pages SET slug = ?, title = ?, description = ?, image = ?, status = ?, blocks = ?, in_menu = ?, in_footer = ?, updated_by = ?, updated_at = ? WHERE id = ?',
            [$slug, $title, $desc, $image, $status, $blocks, $menu, $foot, $u['id'], now(), $pid]);
    } else {
        q('INSERT INTO pages (slug, title, description, image, status, blocks, in_menu, in_footer, created_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$slug, $title, $desc, $image, $status, $blocks, $menu, $foot, $u['id'], $u['id'], now(), now()]);
        $pid = (int)db()->lastInsertId();
    }
    audit($status === 'published' ? 'page-published' : 'page-saved', $u, $slug, ['title' => $title]);
    out(['page' => page_out(q('SELECT * FROM pages WHERE id = ?', [$pid])->fetch(), true)]);
}

/** GET /api/site-links: the pages to add to the menu and footer. */
function site_links(): never
{
    header('Cache-Control: public, max-age=120');
    $rows = q("SELECT slug, title, in_menu, in_footer FROM pages WHERE status = 'published' AND (in_menu = 1 OR in_footer = 1) ORDER BY title")->fetchAll();
    out(['menu' => array_values(array_map(fn($p) => ['title' => $p['title'], 'url' => '/' . $p['slug']], array_filter($rows, fn($p) => $p['in_menu']))),
        'footer' => array_values(array_map(fn($p) => ['title' => $p['title'], 'url' => '/' . $p['slug']], array_filter($rows, fn($p) => $p['in_footer'])))]
        + site_public_settings());
}

/** Shows craic.online/{slug} if it's a page. Drafts only show to admins and editors (and never to search engines). */
function page_view(string $slug): bool
{
    $p = q('SELECT * FROM pages WHERE slug = ?', [$slug])->fetch();
    if (!$p) return false;
    $draft = $p['status'] !== 'published';
    if ($draft) {
        $u = current_user();
        if (!$u || !is_editor($u)) return false;
    }
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $base = rtrim((string)cfg('base_url'), '/');
    $url = $base . '/' . $p['slug'];
    $blocks = json_decode((string)$p['blocks'], true) ?: [];
    $img = $p['image'] ?: (function () use ($blocks) {
        foreach ($blocks as $b) { if (!empty($b['image'])) return $b['image']; if (!empty($b['images'][0])) return $b['images'][0]; }
        return '';
    })();
    $desc = (string)$p['description'];
    // A page that starts with a big picture shows its own heading; otherwise the title goes at the top.
    $startsWithHero = ($blocks[0]['type'] ?? '') === 'hero';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    echo '<!doctype html><html lang="en-IE"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $e($p['title']) . ' · Craic Online</title>'
        . ($draft ? '<meta name="robots" content="noindex">' : '')
        . ($desc !== '' ? '<meta name="description" content="' . $e($desc) . '">' : '') . '<link rel="canonical" href="' . $e($url) . '">'
        . '<meta property="og:type" content="website"><meta property="og:site_name" content="Craic Online"><meta property="og:title" content="' . $e($p['title']) . '">'
        . ($desc !== '' ? '<meta property="og:description" content="' . $e($desc) . '">' : '') . '<meta property="og:url" content="' . $e($url) . '">'
        . ($img ? '<meta property="og:image" content="' . $e($base . media_url($img)) . '"><meta name="twitter:card" content="summary_large_image">' : '<meta name="twitter:card" content="summary">')
        . '<meta name="theme-color" content="#0b3d2e"><link rel="icon" href="/img/brand/craic-online-icon.png"><link rel="stylesheet" href="/css/site.css"></head>'
        . '<body class="built-page"><header class="site-head"><div class="wrap">'
        . '<a class="brand" href="/"><svg class="logo" aria-hidden="true"><use href="/img/icons.svg?v=2#logo"/></svg><span>craic<span class="dot">.</span>online</span></a>'
        . '<button class="menu-btn" type="button" aria-label="Menu" aria-expanded="false">☰</button>'
        . '<nav class="nav"><a href="/#apps">Apps</a><a href="/track/">Craic Track</a><a href="/live/">Craic Live</a><a href="/craic-gaa-27/">Craic GAA 27</a><a href="/news/">News</a>'
        . '<a class="btn" href="/account/" id="nav-auth">Sign in</a></nav></div></header><main>'
        . ($draft ? '<div class="blk-draft"><div class="wrap">Draft: only admins and editors can see this page. <a href="/admin/#pages">Back to Pages</a></div></div>' : '')
        . ($startsWithHero ? '' : '<div class="wrap blk-title"><h1>' . $e($p['title']) . '</h1></div>')
        . blocks_html($blocks)
        . '</main><footer class="site-foot"><div class="wrap"><div>craic.online</div></div></footer>'
        . '<script type="module" src="/js/common.js"></script></body></html>';
    return true;
}

/* ---------- Site settings: the announcement bar and social links (Admin -> Settings) ---------- */

/** Each social network and the web addresses its links must be on. */
const SITE_SOCIALS = [
    'instagram' => ['Instagram', ['instagram.com']],
    'facebook' => ['Facebook', ['facebook.com', 'fb.com']],
    'tiktok' => ['TikTok', ['tiktok.com']],
    'x' => ['X', ['x.com', 'twitter.com']],
    'youtube' => ['YouTube', ['youtube.com', 'youtu.be']],
];

function site_settings(): array
{
    $s = setting('site', []);
    $s = is_array($s) ? $s : [];
    $a = is_array($s['announce'] ?? null) ? $s['announce'] : [];
    return [
        'announce' => ['on' => (bool)($a['on'] ?? false), 'text' => (string)($a['text'] ?? ''), 'link' => (string)($a['link'] ?? ''),
            'linkText' => (string)($a['linkText'] ?? ''), 'until' => (string)($a['until'] ?? '')],
        'social' => array_map('strval', array_intersect_key(is_array($s['social'] ?? null) ? $s['social'] : [], SITE_SOCIALS)),
    ];
}

/** What every page shows: the announcement (if it's on and hasn't run out) and the social links. */
function site_public_settings(): array
{
    $s = site_settings();
    $a = $s['announce'];
    $live = $a['on'] && $a['text'] !== '' && ($a['until'] === '' || $a['until'] >= date('Y-m-d'));
    return [
        'announce' => $live ? ['text' => $a['text'], 'link' => $a['link'], 'linkText' => $a['linkText'] ?: 'Find out more',
            'id' => substr(hash('sha256', $a['text'] . '|' . $a['link']), 0, 12)] : null,
        'social' => array_values(array_map(fn($k) => ['id' => $k, 'name' => SITE_SOCIALS[$k][0], 'url' => $s['social'][$k]],
            array_keys(array_filter($s['social'], fn($v) => $v !== '')))),
    ];
}

/** GET/POST /api/admin/site : the announcement bar and social links. */
function admin_site(array $u, string $method): never
{
    if ($method === 'GET') out(site_settings() + ['networks' => array_map(fn($n) => $n[0], SITE_SOCIALS)]);
    if ($method !== 'POST') fail('Not found.', 404);
    $b = body();
    $before = site_settings();
    $s = $before;
    $plainText = function ($v, int $max, string $what): string {
        $v = trim(preg_replace('/\s+/u', ' ', (string)$v));
        if (preg_match('/[<>]/', $v)) fail("$what can't have < or > in it.");
        if (mb_strlen($v) > $max) fail("$what can be up to $max characters.");
        return $v;
    };
    if (is_array($b['announce'] ?? null)) {
        $a = $b['announce'];
        $s['announce'] = [
            'on' => !empty($a['on']),
            'text' => $plainText($a['text'] ?? '', 160, 'The announcement'),
            'link' => ($l = trim((string)($a['link'] ?? ''))) === '' ? '' : (preg_match('#^(https://|/(?!/))#', $l) ? block_url($l) : fail('The announcement link must start with https:// or / (a page on this site).')),
            'linkText' => $plainText($a['linkText'] ?? '', 30, 'The link wording'),
            'until' => ($d = trim((string)($a['until'] ?? ''))) === '' ? '' : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) ? $d : fail('Pick a proper date for when it stops.')),
        ];
        if ($s['announce']['on'] && $s['announce']['text'] === '') fail('Write the announcement before switching it on.');
    }
    if (is_array($b['social'] ?? null)) {
        foreach (SITE_SOCIALS as $k => [$name, $hosts]) {
            if (!array_key_exists($k, $b['social'])) continue;
            $v = trim((string)$b['social'][$k]);
            if ($v === '') { $s['social'][$k] = ''; continue; }
            if (!preg_match('#^https?://#i', $v)) $v = 'https://' . $v;
            $host = strtolower((string)parse_url($v, PHP_URL_HOST));
            $ok = strlen($v) <= 300 && preg_match('#^https://[^\s<>"\']+$#i', $v = preg_replace('#^http://#i', 'https://', $v));
            $ok = $ok && array_filter($hosts, fn($h) => $host === $h || str_ends_with($host, '.' . $h));
            if (!$ok) fail("The $name link must be an address on $name, like https://" . $hosts[0] . '/yourname');
            $s['social'][$k] = $v;
        }
    }
    set_setting('site', $s);
    audit('site-settings', $u, null, ['before' => $before, 'after' => $s]);
    out(site_settings() + ['networks' => array_map(fn($n) => $n[0], SITE_SOCIALS)]);
}

/** GET /api/admin/overview : the dashboard: today's numbers, what still needs setting up, and recent changes. */
function admin_overview(): never
{
    $c = fn($sql, $a = []) => (int)q($sql, $a)->fetchColumn();
    $today = date('Y-m-d');
    $weekAgo = date('Y-m-d', strtotime('-6 days'));
    $sites = q('SELECT * FROM pub_sites')->fetchAll();
    $paying = array_filter($sites, fn($s) => !$s['free'] && site_paid($s) && in_array($s['sub_status'], ['active', 'trialing', 'past_due'], true));
    $st = cfg('stripe');
    $seo = seo_settings();
    $google = $seo['google'] !== '' || (bool)glob(__DIR__ . '/../public/google*.html');
    $daily = q('SELECT day, COUNT(DISTINCT vh) n FROM page_views WHERE day >= ? GROUP BY day', [$weekAgo])->fetchAll(PDO::FETCH_KEY_PAIR);
    $spark = [];
    for ($i = 6; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $spark[] = ['day' => $d, 'n' => (int)($daily[$d] ?? 0)]; }
    $recent = q("SELECT a.at, a.action, a.who, a.target, u.name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
        WHERE a.action NOT IN ('login', 'logout', 'login-failed', 'site-checkout', 'site-billing-opened') ORDER BY a.id DESC LIMIT 8")->fetchAll();
    out([
        'numbers' => [
            'visitorsToday' => (int)($daily[$today] ?? 0),
            'visitorsWeek' => $c('SELECT COUNT(DISTINCT vh || day) FROM page_views WHERE day >= ?', [$weekAgo]),
            'signupsWeek' => $c('SELECT COUNT(*) FROM users WHERE created_at >= ?', [now() - 7 * 86400]),
            'users' => $c('SELECT COUNT(*) FROM users'),
            'paying' => count($paying),
            'monthly' => count($paying) * SITE_PRICE_PENCE / 100,
            'sitesLive' => count(array_filter($sites, 'site_visible')),
            'reports' => count(admin_flags()),
            'claims' => $c("SELECT COUNT(*) FROM claims WHERE status = 'pending'"),
        ],
        'visits' => $spark,
        'checklist' => [
            ['id' => 'mail', 'done' => mail_ready(), 'label' => 'Email sending', 'link' => '/setup-mail/'],
            ['id' => 'stripe', 'done' => stripe_ready(), 'label' => stripe_ready() && ($st['mode'] ?? '') !== 'live' ? 'Card payments (in test mode: switch to live when ready)' : 'Card payments', 'link' => '/setup-payments/', 'warn' => stripe_ready() && ($st['mode'] ?? '') !== 'live'],
            ['id' => 'google', 'done' => $google, 'label' => 'Google Search Console', 'link' => '#seo'],
            ['id' => 'gigs', 'done' => (bool)(tours_key('ticketmaster') || tours_key('skiddle')), 'label' => 'Gig finder keys (Ticketmaster or Skiddle)', 'link' => '/setup-gigs/'],
            ['id' => 'contacts', 'done' => $c("SELECT COUNT(*) FROM pub_contacts WHERE email IS NOT NULL AND email <> ''") > 0, 'label' => 'Pub contacts file imported', 'link' => '#settings'],
            ['id' => 'social', 'done' => (bool)array_filter(site_settings()['social']), 'label' => 'Social links in the footer', 'link' => '#settings'],
            ['id' => 'page', 'done' => $c("SELECT COUNT(*) FROM pages WHERE status = 'published'") > 0, 'label' => 'Your first page (like About us)', 'link' => '#builder'],
            ['id' => 'news', 'done' => $c('SELECT COUNT(*) FROM news_posts WHERE published_at IS NOT NULL') > 0, 'label' => 'Your first news post', 'link' => '#news'],
        ],
        'recent' => array_map(fn($r) => ['at' => (int)$r['at'], 'action' => $r['action'], 'who' => $r['name'] ?: $r['who'], 'target' => $r['target']], $recent),
    ]);
}
