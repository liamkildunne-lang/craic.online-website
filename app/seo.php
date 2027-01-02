<?php
declare(strict_types=1);

// SEO: the titles, descriptions and share pictures of the public pages, set from Admin -> SEO.
// The pages are still the HTML files in public/, but nginx sends these addresses here (see deploy/nginx.conf)
// so the saved wording goes into the real page that search engines read, not added later by JavaScript.
// Also makes /sitemap.xml, with the news posts and live pub websites in it.

/** The public pages search engines should find: address => [file, name shown in admin]. */
const SEO_PAGES = [
    '/' => ['index.html', 'Home'],
    '/track/' => ['track/index.html', 'Craic Track'],
    '/live/' => ['live/index.html', 'Craic Live (music)'],
    '/craic-gaa-27/' => ['craic-gaa-27/index.html', 'Craic GAA 27'],
    '/prices/' => ['prices/index.html', 'Pint price league'],
    '/crawl/' => ['crawl/index.html', 'Pub crawl planner'],
    '/for-pubs/' => ['for-pubs/index.html', 'For pubs (website offer)'],
    '/postcards/' => ['postcards/index.html', 'Postcard shop'],
    '/privacy/' => ['privacy/index.html', 'Privacy'],
];
const SEO_TITLE_MAX = 90;
const SEO_DESC_MAX = 300;

function seo_settings(): array
{
    $s = setting('seo');
    return is_array($s) ? $s + ['pages' => [], 'google' => '', 'bing' => ''] : ['pages' => [], 'google' => '', 'bing' => ''];
}

function seo_public_dir(): string
{
    return dirname(__DIR__) . '/public';
}

/** A picture on this site that can be used as a share picture: only files under /img/ or /video/, no tricks. */
function seo_image_ok(string $p): bool
{
    return (bool)preg_match('#^/(img|video|uploads)/[A-Za-z0-9/_-]+(\.[A-Za-z0-9_-]+)*\.(jpe?g|png|webp)$#', $p)
        && !str_contains($p, '..') && is_file(seo_public_dir() . $p);
}

/** The pictures the admin can pick from (the share picture is never typed in). */
function seo_images(): array
{
    $root = seo_public_dir();
    $out = [];
    foreach (['uploads', 'img', 'video'] as $dir) {
        if (!is_dir("$root/$dir")) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($root));
            if (preg_match('#\.(jpe?g|png|webp)$#i', $rel) && !str_contains($rel, '/icons') && !str_contains($rel, '/t-') && $f->getSize() > 8000 && seo_image_ok($rel)) $out[] = $rel;
        }
    }
    return array_slice($out, 0, 400);
}

/** What a page has in its HTML file now (before any saved change). */
function seo_from_file(string $html): array
{
    $get = function (string $re) use ($html): string {
        return preg_match($re, $html, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    };
    return [
        'title' => $get('#<title>(.*?)</title>#s'),
        'description' => $get('#<meta name="description" content="([^"]*)"#'),
        'image' => (string)parse_url($get('#<meta property="og:image" content="([^"]*)"#'), PHP_URL_PATH),
        'h1' => (bool)preg_match('#<h1[\s>]#', $html),
        'noindex' => (bool)preg_match('#<meta name="robots" content="[^"]*noindex#', $html),
    ];
}

/** The page's HTML with the saved title, description, share picture, canonical address and verification tags put in. */
function seo_render(string $path, string $html): string
{
    $s = seo_settings();
    $o = $s['pages'][$path] ?? [];
    $base = rtrim((string)cfg('base_url'), '/');
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $file = seo_from_file($html);
    $title = ($o['title'] ?? '') !== '' ? $o['title'] : $file['title'];
    $desc = ($o['description'] ?? '') !== '' ? $o['description'] : $file['description'];
    $image = ($o['image'] ?? '') !== '' && seo_image_ok($o['image']) ? $o['image'] : $file['image'];

    // Take out the tags we set, then put one clean copy of each back in.
    $html = preg_replace_callback('#<title>.*?</title>#s', fn() => '<title>' . $e($title) . '</title>', $html, 1);
    $html = preg_replace('#\s*<meta (name="description"|property="og:(title|description|image|url|type)"|name="twitter:card"|name="(google|msvalidate)[^"]*") [^>]*>#', '', $html);
    $html = preg_replace('#\s*<link rel="canonical"[^>]*>#', '', $html);
    $tags = [];
    if ($desc !== '') $tags[] = '<meta name="description" content="' . $e($desc) . '">';
    $tags[] = '<link rel="canonical" href="' . $e($base . $path) . '">';
    $tags[] = '<meta property="og:type" content="website">';
    $tags[] = '<meta property="og:url" content="' . $e($base . $path) . '">';
    $tags[] = '<meta property="og:title" content="' . $e($title) . '">';
    if ($desc !== '') $tags[] = '<meta property="og:description" content="' . $e($desc) . '">';
    if ($image !== '') $tags[] = '<meta property="og:image" content="' . $e($base . $image) . '">';
    $tags[] = '<meta name="twitter:card" content="' . ($image !== '' ? 'summary_large_image' : 'summary') . '">';
    if ($path === '/') {
        if ($s['google'] !== '') $tags[] = '<meta name="google-site-verification" content="' . $e($s['google']) . '">';
        if ($s['bing'] !== '') $tags[] = '<meta name="msvalidate.01" content="' . $e($s['bing']) . '">';
        // Tells Google who runs the site and which social accounts are ours (Admin -> Settings -> Social links).
        $same = function_exists('site_settings') ? array_values(array_filter(site_settings()['social'])) : [];
        $ld = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Craic Online', 'url' => $base . '/',
            'logo' => $base . '/img/brand/craic-online-icon.png', 'email' => (string)cfg('support_email', 'support@craic.online')];
        if ($same) $ld['sameAs'] = $same;
        $tags[] = '<script type="application/ld+json">' . json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    }
    if (function_exists('areas_fill')) $html = areas_fill($html);
    $at = strpos($html, '</title>');
    return $at === false ? $html : substr_replace($html, "</title>\n  " . implode("\n  ", $tags), $at, 8);
}

/** Serves one of the SEO_PAGES. nginx only sends exactly these addresses here. */
function seo_page(string $path): void
{
    // The music moved from Craic Track to Craic Live: old links, bookmarks and emails still land in the right place.
    if ($path === '/track/' && ($_GET['tab'] ?? '') === 'music') {
        $band = (string)($_GET['band'] ?? '');
        $view = ['musicians' => 'artists', 'favourites' => 'favourites'][(string)($_GET['view'] ?? '')] ?? '';
        header('Location: ' . (preg_match('/^[a-z0-9-]+$/', $band) ? "/band/$band" : '/live/' . ($view ? "?view=$view" : '')), true, 301);
        return;
    }
    $page = SEO_PAGES[$path] ?? null;
    $file = $page ? seo_public_dir() . '/' . $page[0] : null;
    if (!$file || !is_file($file)) { http_response_code(404); header('Content-Type: text/html; charset=utf-8'); readfile(seo_public_dir() . '/404.html'); return; }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    echo seo_render($path, (string)file_get_contents($file));
}

/** Every address in the sitemap: the public pages, the news and the live pub websites. */
function seo_sitemap_urls(): array
{
    $base = rtrim((string)cfg('base_url'), '/');
    $urls = [];
    foreach (array_keys(SEO_PAGES) as $p) $urls[] = [$base . $p, null];
    foreach (tours_acts()['acts'] as $a) $urls[] = [$base . '/band/' . act_slug($a['name']), null];
    $urls[] = [$base . '/news/', (int)q('SELECT MAX(published_at) FROM news_posts WHERE published_at IS NOT NULL')->fetchColumn() ?: null];
    foreach (q('SELECT slug, updated_at, published_at FROM news_posts WHERE published_at IS NOT NULL AND published_at <= ? ORDER BY published_at DESC', [now()]) as $n) {
        $urls[] = [$base . '/news/' . rawurlencode($n['slug']) . '/', (int)max($n['updated_at'], $n['published_at'])];
    }
    foreach (q("SELECT slug, updated_at FROM pages WHERE status = 'published' ORDER BY slug") as $p) $urls[] = [$base . '/' . $p['slug'], (int)$p['updated_at']];
    foreach (q("SELECT * FROM pub_sites WHERE status = 'live' ORDER BY slug") as $s) {
        if (site_visible($s)) $urls[] = [site_url($s['slug']), isset($s['updated_at']) ? (int)$s['updated_at'] : null];
    }
    return $urls;
}

function seo_sitemap(): void
{
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: no-cache');
    $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach (seo_sitemap_urls() as [$u, $mod]) {
        $x .= '  <url><loc>' . htmlspecialchars($u, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>' . ($mod ? '<lastmod>' . gmdate('Y-m-d', $mod) . '</lastmod>' : '') . "</url>\n";
    }
    echo $x . "</urlset>\n";
}

/** Checks each public page and says what to fix, in plain words. */
function seo_check(): array
{
    $pages = [];
    $titles = [];
    foreach (SEO_PAGES as $path => [$file, $name]) {
        $raw = (string)@file_get_contents(seo_public_dir() . '/' . $file);
        $now = seo_from_file(seo_render($path, $raw));
        $orig = seo_from_file($raw);
        $issues = [];
        $tl = mb_strlen($now['title']);
        $dl = mb_strlen($now['description']);
        if ($tl === 0) $issues[] = ['bad', 'No title.'];
        elseif ($tl < 25) $issues[] = ['warn', "The title is short ($tl characters). 30 to 60 works best."];
        elseif ($tl > 60) $issues[] = ['warn', "The title is long ($tl characters): Google cuts it off at about 60."];
        if ($dl === 0) $issues[] = ['bad', 'No description: Google will make one up from the page.'];
        elseif ($dl < 70) $issues[] = ['warn', "The description is short ($dl characters). 120 to 160 works best."];
        elseif ($dl > 160) $issues[] = ['warn', "The description is long ($dl characters): Google cuts it off at about 160."];
        if ($now['image'] === '') $issues[] = ['warn', 'No share picture, so links shared on WhatsApp and Facebook show no picture.'];
        if (!$orig['h1']) $issues[] = ['warn', 'The page has no main heading.'];
        if ($now['noindex']) $issues[] = ['bad', 'The page tells search engines not to list it.'];
        $titles[$now['title']][] = $path;
        $o = seo_settings()['pages'][$path] ?? [];
        $pages[] = ['path' => $path, 'name' => $name, 'title' => $now['title'], 'description' => $now['description'], 'image' => $now['image'],
            'original' => ['title' => $orig['title'], 'description' => $orig['description'], 'image' => $orig['image']],
            'changed' => array_values(array_filter(['title', 'description', 'image'], fn($k) => ($o[$k] ?? '') !== '')), 'issues' => $issues];
    }
    foreach ($pages as &$p) if (count($titles[$p['title']]) > 1) $p['issues'][] = ['warn', 'Another page has the same title. Each page should have its own.'];
    unset($p);
    return $pages;
}

/** Admin -> SEO. GET: the pages, checks and settings. POST: save. */
function admin_seo(array $u, string $method, array $parts): never
{
    if ($method === 'GET') {
        $s = seo_settings();
        $urls = seo_sitemap_urls();
        $robots = (string)@file_get_contents(seo_public_dir() . '/robots.txt');
        out([
            'pages' => seo_check(), 'images' => seo_images(), 'google' => $s['google'], 'bing' => $s['bing'],
            'sitemap' => ['url' => rtrim((string)cfg('base_url'), '/') . '/sitemap.xml', 'count' => count($urls),
                'news' => count(array_filter($urls, fn($x) => str_contains($x[0], '/news/') && !str_ends_with($x[0], '/news/'))),
                'sites' => (int)q("SELECT COUNT(*) FROM pub_sites WHERE status = 'live'")->fetchColumn()],
            'robotsOk' => !preg_match('#^Disallow:\s*/\s*$#mi', $robots) && str_contains($robots, 'Sitemap:'),
            'base' => rtrim((string)cfg('base_url'), '/'),
        ]);
    }
    if ($method !== 'POST') fail('Not found.', 404);
    $b = body();
    $s = seo_settings();
    $clean = function ($v, int $max, string $what): string {
        if (preg_match('/[<>]/', (string)($v ?? ''))) fail("The $what can't have < or > in it.");
        $t = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', preg_replace('/\s+/u', ' ', (string)($v ?? ''))));
        if (mb_strlen($t) > $max) fail("Keep the $what under $max characters.");
        return $t;
    };
    if (isset($b['page'])) {
        $path = (string)$b['page'];
        if (!isset(SEO_PAGES[$path])) fail('That page can\'t be changed here.');
        $image = (string)($b['image'] ?? '');
        if ($image !== '' && !seo_image_ok($image)) fail('Pick a picture from the list.');
        $s['pages'][$path] = array_filter([
            'title' => $clean($b['title'] ?? '', SEO_TITLE_MAX, 'title'),
            'description' => $clean($b['description'] ?? '', SEO_DESC_MAX, 'description'),
            'image' => $image,
        ], fn($v) => $v !== '');
        if (!$s['pages'][$path]) unset($s['pages'][$path]);
        set_setting('seo', $s);
        audit('seo-page-saved', $u, $path);
        out(['ok' => true, 'pages' => seo_check()]);
    }
    if (array_key_exists('google', $b) || array_key_exists('bing', $b)) {
        $code = function ($v, string $re, string $what) {
            $v = trim((string)$v);
            // People often paste the whole tag: take the code out of it.
            if (preg_match('#content="([^"]+)"#', $v, $m)) $v = $m[1];
            if ($v !== '' && !preg_match($re, $v)) fail("That doesn't look like a $what code. Paste the code, or the whole <meta> tag.");
            return $v;
        };
        $s['google'] = $code($b['google'] ?? $s['google'], '/^[A-Za-z0-9_-]{10,100}$/', 'Google');
        $s['bing'] = $code($b['bing'] ?? $s['bing'], '/^[A-Za-z0-9]{8,64}$/', 'Bing');
        set_setting('seo', $s);
        audit('seo-verification-saved', $u, null, ['google' => $s['google'] !== '', 'bing' => $s['bing'] !== '']);
        out(['ok' => true]);
    }
    fail('Nothing to save.');
}
