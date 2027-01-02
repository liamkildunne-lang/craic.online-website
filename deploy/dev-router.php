<?php
// Local testing only: php -S localhost:8080 -t public deploy/dev-router.php
// Does what the nginx config does on the server: /api/... goes to the API, folders serve index.html.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// send the same security headers as nginx (minus the HTTPS-only ones), so local tests catch anything they'd block
foreach (file(__DIR__ . '/security-headers.conf') as $line) {
    if (preg_match('/^add_header ([\w-]+) "?(.*?)"? always;/', trim($line), $m) && $m[1] !== 'Strict-Transport-Security') {
        header($m[1] . ': ' . str_replace('; upgrade-insecure-requests', '', $m[2]));
    }
}
if (in_array($path, ['/', '/track/', '/live/', '/craic-gaa-27/', '/prices/', '/crawl/', '/for-pubs/', '/postcards/', '/privacy/', '/sitemap.xml'], true)) { require __DIR__ . '/../public/api/index.php'; return true; }
if (str_starts_with($path, '/news/') || str_starts_with($path, '/band/')) { require __DIR__ . '/../public/api/index.php'; return true; }
if (str_starts_with($path, '/api/') || $path === '/api') { require __DIR__ . '/../public/api/index.php'; return true; }
$file = __DIR__ . '/../public' . $path;
if (is_dir($file) && is_file(rtrim($file, '/') . '/index.html')) { header('Content-Type: text/html'); readfile(rtrim($file, '/') . '/index.html'); return true; }
if (is_file($file)) return false;
if (preg_match('#^/[a-z0-9-]+/?$#', $path)) { require __DIR__ . '/../public/api/index.php'; return true; }
http_response_code(404); readfile(__DIR__ . '/../public/404.html'); return true;
