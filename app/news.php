<?php
declare(strict_types=1);

// News and blog posts: written on the admin page, shown at /news/ and /news/{slug}/. The pages are made here on
// the server (app/news-page.php), so links shared on WhatsApp, Facebook and X show the post's title and picture.

function news_url(?string $slug = null): string
{
    return rtrim((string)cfg('base_url'), '/') . '/news/' . ($slug ? rawurlencode($slug) . '/' : '');
}

function news_image_url(?string $file, bool $thumb = false): ?string
{
    if ($file && str_starts_with($file, 'u/')) return '/uploads/' . ($thumb ? 't-' : '') . substr($file, 2); // from the picture library
    return $file ? '/api/photos/' . ($thumb ? 't-' : '') . $file : null;
}

function news_slug(string $title, int $id = 0): string
{
    $s = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: $title), '-'));
    $s = substr($s ?: 'post', 0, 70);
    $base = rtrim($s, '-');
    for ($i = 1; ; $i++) {
        $try = $i === 1 ? $base : "$base-$i";
        $row = q('SELECT id FROM news_posts WHERE slug = ?', [$try])->fetch();
        if (!$row || (int)$row['id'] === $id) return $try;
    }
}

function news_out(array $p, bool $full = false): array
{
    $o = [
        'id' => (int)$p['id'], 'slug' => $p['slug'], 'title' => $p['title'], 'summary' => $p['summary'],
        'image' => news_image_url($p['image']), 'thumb' => news_image_url($p['image'], true),
        'published' => $p['published_at'] ? (int)$p['published_at'] : null, 'updated' => (int)$p['updated_at'],
        'url' => news_url($p['slug']),
    ];
    if ($full) $o['body'] = $p['body'];
    return $o;
}

/**
 * The post's words as HTML. Everything is escaped first, then a few simple marks are turned on:
 * a blank line starts a new paragraph, "## " a heading, "- " a list, "> " a quote, **bold**,
 * [words](https://link) and bare https:// links. Nothing else in a post can become HTML.
 */
function news_html(string $text): string
{
    $inline = function (string $t): string {
        $t = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
        $links = [];
        $t = preg_replace_callback('#\[([^\]\n]{1,200})\]\((https?://[^\s)]{1,500})\)#', function ($m) use (&$links) {
            $ext = !str_starts_with($m[2], rtrim((string)cfg('base_url'), '/'));
            $links[] = '<a href="' . $m[2] . '"' . ($ext ? ' rel="noopener" target="_blank"' : '') . '>' . $m[1] . '</a>';
            return "\x01" . (count($links) - 1) . "\x02";
        }, $t);
        $t = preg_replace_callback('#https?://[^\s<]{1,500}#', function ($m) {
            $url = rtrim($m[0], '.,;:!?');
            $rest = substr($m[0], strlen($url));
            return '<a href="' . $url . '" rel="noopener" target="_blank">' . $url . '</a>' . $rest;
        }, $t);
        $t = preg_replace('#\*\*(.+?)\*\*#s', '<strong>$1</strong>', $t);
        return preg_replace_callback("#\x01(\d+)\x02#", fn($m) => $links[(int)$m[1]], $t);
    };
    // Line by line: a run of "- " lines is a list, a run of "> " lines a quote, "## " a heading,
    // and other lines make paragraphs (a blank line ends one).
    $out = [];
    $para = $list = $quote = [];
    $flush = function () use (&$out, &$para, &$list, &$quote, $inline) {
        if ($para) $out[] = '<p>' . implode('<br>', array_map($inline, $para)) . '</p>';
        if ($list) $out[] = '<ul>' . implode('', array_map(fn($l) => '<li>' . $inline($l) . '</li>', $list)) . '</ul>';
        if ($quote) $out[] = '<blockquote><p>' . implode('<br>', array_map($inline, $quote)) . '</p></blockquote>';
        $para = $list = $quote = [];
    };
    foreach (explode("\n", str_replace("\r", '', trim($text))) as $line) {
        $line = rtrim($line);
        if (trim($line) === '') { $flush(); continue; }
        // A picture from the library on a line of its own: ![what it shows](/uploads/m-....webp)
        if (preg_match('#^!\[([^\]\n]{0,200})\]\(/uploads/(m-[a-f0-9]{16}\.webp)\)$#', trim($line), $m)) {
            $flush();
            if (function_exists('media_ok') && media_ok($m[2])) {
                $out[] = '<figure class="post-img"><img src="/uploads/' . $m[2] . '" alt="' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '" loading="lazy" decoding="async">'
                    . ($m[1] !== '' ? '<figcaption>' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '</figcaption>' : '') . '</figure>';
            }
            continue;
        }
        if (preg_match('/^(#{2,3}) +(.+)$/', $line, $m)) {
            $flush();
            $tag = strlen($m[1]) === 2 ? 'h2' : 'h3';
            $out[] = "<$tag>" . $inline($m[2]) . "</$tag>";
        } elseif (preg_match('/^[-*] +(.+)$/', $line, $m)) {
            if ($para || $quote) $flush();
            $list[] = $m[1];
        } elseif (str_starts_with($line, '>')) {
            if ($para || $list) $flush();
            $quote[] = ltrim(substr($line, 1));
        } else {
            if ($list || $quote) $flush();
            $para[] = $line;
        }
    }
    $flush();
    return implode("\n", $out);
}

/** Share links that work without any outside scripts: WhatsApp, Facebook, X, email, plus copy and the phone's own share. */
function share_html(string $url, string $title): string
{
    $u = rawurlencode($url);
    $t = rawurlencode($title);
    $h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<div class="share-row" data-share-url="' . $h($url) . '" data-share-title="' . $h($title) . '"><span class="share-label">Share</span>'
        . '<a class="share-btn" href="https://wa.me/?text=' . $t . '%20' . $u . '" target="_blank" rel="noopener">WhatsApp</a>'
        . '<a class="share-btn" href="https://www.facebook.com/sharer/sharer.php?u=' . $u . '" target="_blank" rel="noopener">Facebook</a>'
        . '<a class="share-btn" href="https://x.com/intent/tweet?text=' . $t . '&amp;url=' . $u . '" target="_blank" rel="noopener">X</a>'
        . '<a class="share-btn" href="mailto:?subject=' . $t . '&amp;body=' . $u . '">Email</a>'
        . '<button class="share-btn" type="button" data-share-copy>Copy link</button></div>';
}

/* ---------- API ---------- */

/** GET /api/news : published posts, newest first. */
function news_list(int $limit = 50): array
{
    return array_map('news_out', q('SELECT * FROM news_posts WHERE published_at IS NOT NULL AND published_at <= ? ORDER BY published_at DESC LIMIT ?', [now(), $limit])->fetchAll());
}

/** /api/admin/news : every post including drafts; POST to save, DELETE /{id}, POST /{id}/image (raw image body). */
function admin_news(array $u, string $method, array $parts): void
{
    $id = (int)($parts[2] ?? 0);
    if ($method === 'GET' && !$id) out(['posts' => array_map(fn($p) => news_out($p, true), q('SELECT * FROM news_posts ORDER BY COALESCE(published_at, updated_at) DESC')->fetchAll())]);
    if ($method === 'DELETE' && $id) {
        $p = q('SELECT * FROM news_posts WHERE id = ?', [$id])->fetch();
        if (!$p) fail('Not found.', 404);
        q('DELETE FROM news_posts WHERE id = ?', [$id]);
        if ($p['image'] && !str_starts_with($p['image'], 'u/')) delete_photo_files($p['image']);
        audit('news-deleted', $u, null, ['title' => $p['title']]);
        out(['ok' => true]);
    }
    if ($method === 'POST' && $id && ($parts[3] ?? '') === 'image') {
        $p = q('SELECT * FROM news_posts WHERE id = ?', [$id])->fetch();
        if (!$p) fail('Not found.', 404);
        $raw = (string)file_get_contents('php://input', false, null, 0, 3_000_001);
        // {"media": "m-....webp"}: use a picture from the library instead of uploading one.
        if (str_starts_with($raw, '{')) {
            $f = basename((string)(json_decode($raw, true)['media'] ?? ''));
            if (!media_ok($f)) fail('Pick a picture from the library.');
            if ($p['image'] && !str_starts_with($p['image'], 'u/')) delete_photo_files($p['image']);
            q('UPDATE news_posts SET image = ?, updated_at = ? WHERE id = ?', ['u/' . $f, now(), $id]);
            out(['post' => news_out(q('SELECT * FROM news_posts WHERE id = ?', [$id])->fetch(), true)]);
        }
        if ($raw === '') {
            if ($p['image'] && !str_starts_with($p['image'], 'u/')) delete_photo_files($p['image']);
            q('UPDATE news_posts SET image = NULL, updated_at = ? WHERE id = ?', [now(), $id]);
            out(['post' => news_out(q('SELECT * FROM news_posts WHERE id = ?', [$id])->fetch(), true)]);
        }
        [$file] = save_photo($raw, 'p' . (int)$u['id']);
        if ($p['image'] && !str_starts_with($p['image'], 'u/')) delete_photo_files($p['image']);
        q('UPDATE news_posts SET image = ?, updated_at = ? WHERE id = ?', [$file, now(), $id]);
        out(['post' => news_out(q('SELECT * FROM news_posts WHERE id = ?', [$id])->fetch(), true)]);
    }
    if ($method !== 'POST') fail('Not found.', 404);
    $b = body();
    $title = clean_text($b['title'] ?? '', 120, 'title');
    if (!$title) fail('Give the post a title.');
    $summary = clean_text($b['summary'] ?? '', 300, 'summary');
    $text = trim(str_replace("\r", '', (string)($b['body'] ?? '')));
    if ($text === '') fail('Write the post.');
    if (mb_strlen($text) > 50000) fail('That post is very long. Keep it under 50,000 characters.');
    $publish = !empty($b['published']);
    $id = (int)($b['id'] ?? 0);
    if ($id) {
        $p = q('SELECT * FROM news_posts WHERE id = ?', [$id])->fetch();
        if (!$p) fail('Not found.', 404);
        // The link stays the same once a post is out, so shared links keep working.
        $slug = $p['published_at'] ? $p['slug'] : news_slug($title, $id);
        $when = $publish ? ($p['published_at'] ?: now()) : null;
        q('UPDATE news_posts SET slug = ?, title = ?, summary = ?, body = ?, published_at = ?, updated_at = ? WHERE id = ?', [$slug, $title, $summary, $text, $when, now(), $id]);
    } else {
        q('INSERT INTO news_posts (slug, title, summary, body, author_id, published_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [news_slug($title), $title, $summary, $text, $u['id'], $publish ? now() : null, now(), now()]);
        $id = (int)db()->lastInsertId();
    }
    audit($publish ? 'news-published' : 'news-saved', $u, null, ['title' => $title]);
    out(['post' => news_out(q('SELECT * FROM news_posts WHERE id = ?', [$id])->fetch(), true)]);
}

/* ---------- the pages ---------- */

function news_page(string $path): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $slug = trim((string)preg_replace('#^/?news/?#', '', $path), '/');
    $u = current_user();
    $admin = $u && is_admin($u);
    $day = fn($t) => date('j F Y', (int)$t);

    if ($slug === '') {
        $posts = news_list(100);
        $body = '<h1>News</h1><p class="muted">What\'s new on Craic Track and craic.online.</p>' . (function_exists('area_html') ? area_html('news-top') : '')
            . ($admin ? '<p><a class="btn small green" href="/admin/#news">Write a post</a></p>' : '')
            . ($posts ? '<div class="news-list">' . implode('', array_map(fn($p) => '<a class="card news-card" href="' . $h('/news/' . rawurlencode($p['slug']) . '/') . '">'
                . ($p['thumb'] ? '<img src="' . $h($p['thumb']) . '" alt="" loading="lazy">' : '')
                . '<div><div class="muted small">' . $h($day($p['published'])) . '</div><h2>' . $h($p['title']) . '</h2>'
                . ($p['summary'] ? '<p>' . $h($p['summary']) . '</p>' : '') . '</div></a>', $posts)) . '</div>'
                : '<div class="card"><p class="muted">No news yet. Check back soon.</p></div>');
        news_shell('News · Craic Online', 'What\'s new on Craic Track and craic.online.', news_url(), null, $body);
        return;
    }
    $p = q('SELECT * FROM news_posts WHERE slug = ?', [$slug])->fetch();
    $live = $p && $p['published_at'] && (int)$p['published_at'] <= now();
    if (!$p || (!$live && !$admin)) {
        http_response_code(404);
        news_shell('Not found · Craic Online', '', news_url(), null, '<h1>That post isn\'t here</h1><p class="muted">It may have been taken down.</p><p><a class="btn green" href="/news/">All the news</a></p>', true);
        return;
    }
    $url = news_url($p['slug']);
    $img = $p['image'] ? rtrim((string)cfg('base_url'), '/') . news_image_url($p['image']) : null;
    $desc = $p['summary'] ?: mb_substr(trim(preg_replace('/\s+/', ' ', preg_replace('/[#*>\[\]()-]/', '', $p['body']))), 0, 200);
    $body = '<article class="news-post">'
        . (!$live ? '<p class="msg">Draft: only you can see this. Publish it on the <a href="/admin/#news">admin page</a>.</p>' : '')
        . '<p class="muted small"><a href="/news/">News</a> · ' . $h($day($p['published_at'] ?: $p['updated_at'])) . '</p>'
        . '<h1>' . $h($p['title']) . '</h1>'
        . ($p['summary'] ? '<p class="lead">' . $h($p['summary']) . '</p>' : '')
        . ($p['image'] ? '<img class="news-hero" src="' . $h(news_image_url($p['image'])) . '" alt="">' : '')
        . '<div class="news-body">' . news_html($p['body']) . '</div>'
        . share_html($url, $p['title'])
        . ($admin ? '<p class="small"><a href="/admin/#news">Change this post</a></p>' : '')
        . '</article>';
    news_shell($p['title'] . ' · Craic Online', $desc, $url, $img, $body, !$live);
}

function news_shell(string $title, string $desc, string $url, ?string $image, string $body, bool $noindex = false): void
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $img = $image ?: rtrim((string)cfg('base_url'), '/') . '/img/brand/share.jpg';
    echo '<!doctype html><html lang="en-IE"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $h($title) . '</title>'
        . ($noindex ? '<meta name="robots" content="noindex">' : '')
        . '<meta name="description" content="' . $h($desc) . '"><link rel="canonical" href="' . $h($url) . '">'
        . '<meta property="og:type" content="article"><meta property="og:site_name" content="Craic Online">'
        . '<meta property="og:title" content="' . $h(preg_replace('/ · Craic Online$/', '', $title)) . '"><meta property="og:description" content="' . $h($desc) . '">'
        . '<meta property="og:url" content="' . $h($url) . '"><meta property="og:image" content="' . $h($img) . '">'
        . '<meta name="twitter:card" content="' . ($image ? 'summary_large_image' : 'summary') . '">'
        . '<meta name="theme-color" content="#0b3d2e"><link rel="icon" href="/img/brand/craic-online-icon.png"><link rel="stylesheet" href="/css/site.css">'
        . '<link rel="alternate" type="application/rss+xml" title="Craic Online news" href="/api/news.rss">'
        . '</head><body><header class="site-head"><div class="wrap">'
        . '<a class="brand" href="/"><svg class="logo" aria-hidden="true"><use href="/img/icons.svg?v=2#logo"/></svg><span>craic<span class="dot">.</span>online</span></a>'
        . '<button class="menu-btn" type="button" aria-label="Menu" aria-expanded="false">☰</button>'
        . '<nav class="nav"><a href="/#apps">Apps</a><a href="/track/">Craic Track</a><a href="/live/">Craic Live</a><a href="/craic-gaa-27/">Craic GAA 27</a><a href="/news/" aria-current="page">News</a>'
        . '<a class="btn" href="/account/" id="nav-auth">Sign in</a></nav></div></header>'
        . '<main class="wrap social news">' . $body . '</main>'
        . '<footer class="site-foot"><div class="wrap"><div>craic.online</div><div><a href="mailto:support@craic.online">support@craic.online</a> · <a href="/privacy/">Privacy</a></div></div></footer>'
        . '<script type="module" src="/js/common.js"></script><script type="module" src="/js/share.js"></script></body></html>';
}

/** GET /api/news.rss : the news as an RSS feed. */
function news_rss(): void
{
    header('Content-Type: application/rss+xml; charset=utf-8');
    $x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Craic Online news</title><link>' . $x(news_url()) . '</link><description>What\'s new on Craic Track and craic.online.</description>';
    foreach (news_list(30) as $p) {
        echo '<item><title>' . $x($p['title']) . '</title><link>' . $x($p['url']) . '</link><guid>' . $x($p['url']) . '</guid><pubDate>' . date(DATE_RSS, $p['published']) . '</pubDate>'
            . ($p['summary'] ? '<description>' . $x($p['summary']) . '</description>' : '') . '</item>';
    }
    echo '</channel></rss>';
    exit;
}
