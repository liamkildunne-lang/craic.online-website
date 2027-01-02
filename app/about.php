<?php
declare(strict_types=1);

// A few words about a pub, always with where they came from. The first of these there is:
//   1. what the admin or the pub wrote on its page (or nothing, if they chose to hide it)
//   2. app/pub-info.json: written by hand in our own words, from CAMRA, Wikipedia and the like
//   3. a short quote of how the pub describes itself on its own website (about_find, a few pubs at a time)

const ABOUT_MAX = 600;
const ABOUT_QUOTE_MAX = 200;
const ABOUT_AGAIN_DAYS = 120;
// Addresses that are about the pub but aren't the pub's own.
const ABOUT_NOT_OWN = '#//([\w-]+\.)*(facebook|instagram|twitter|x|tiktok|tripadvisor|google|goo|youtube|linktr|mapquest|10best|yelp|foursquare|untappd|wikipedia|openstreetmap|placestars|2night|eatbu|menuweb|restaurantguru|zomato|opentable|booking|expedia|togolinks|10times|eventbrite|bit|marketing-marriott)\.#i';

/** {text, source, url, at 'YYYY-MM-DD', quote, fromPub, edited} or null. With $manage, hidden ones come back too (hidden: true). */
function pub_about(string $pid, bool $manage = false): ?array
{
    $own = q('SELECT * FROM pub_about WHERE pub_id = ?', [$pid])->fetch();
    if ($own) {
        if ($own['text'] === null) return $manage ? ['hidden' => true] : null;
        return ['text' => $own['text'], 'source' => $own['source'], 'url' => $own['url'], 'at' => date('Y-m-d', (int)$own['at']), 'quote' => false, 'fromPub' => (bool)$own['by_pub'], 'edited' => true];
    }
    static $hand = null;
    $hand ??= json_decode((string)@file_get_contents(__DIR__ . '/pub-info.json'), true)['pubs'] ?? [];
    if (isset($hand[$pid])) return $hand[$pid] + ['quote' => false, 'fromPub' => false, 'edited' => false];
    $site = q('SELECT * FROM pub_site_words WHERE pub_id = ? AND text IS NOT NULL', [$pid])->fetch();
    if (!$site || about_junk($site['text'])) return null;
    return ['text' => $site['text'], 'source' => preg_replace('/^www\./', '', (string)parse_url($site['url'], PHP_URL_HOST)), 'url' => $site['url'],
        'at' => date('Y-m-d', (int)$site['at']), 'quote' => true, 'fromPub' => false, 'edited' => false];
}

/** POST /api/pubs/{id}/about {text, source, url} saves, {hide: true} shows nothing, {reset: true} goes back to what was found. */
function set_about(array $u, string $pid, array $b): array
{
    if (!can_manage((int)$u['id'], $pid)) fail('Only the pub or the admin can change this.', 403);
    $pub = is_owner((int)$u['id'], $pid);
    if (!empty($b['reset'])) q('DELETE FROM pub_about WHERE pub_id = ?', [$pid]);
    else {
        $one = fn($k) => trim(preg_replace('/\s+/u', ' ', (string)($b[$k] ?? '')));
        $text = empty($b['hide']) ? $one('text') : null;
        if ($text === '') fail('Write a few words first, or press Hide.');
        if ($text !== null && mb_strlen($text) > ABOUT_MAX) fail('Keep it under ' . ABOUT_MAX . ' characters.');
        $source = mb_substr($one('source'), 0, 80);
        $url = $one('url');
        if ($url !== '' && !preg_match('#^https?://#i', $url)) $url = "https://$url";
        if ($url !== '' && (strlen($url) > 400 || !filter_var($url, FILTER_VALIDATE_URL))) fail('That link doesn\'t look right. Copy it from the top of your browser.');
        if ($url !== '' && $source === '') $source = preg_replace('/^www\./', '', (string)parse_url($url, PHP_URL_HOST));
        if ($text === null) $source = $url = '';
        q('INSERT OR REPLACE INTO pub_about (pub_id, text, source, url, by_pub, user_id, at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$pid, $text, $source ?: null, $url ?: null, $pub ? 1 : 0, $u['id'], now()]);
    }
    audit('pub-about-changed', $u, $pid);
    return ['ok' => true, 'about' => pub_about($pid, true)];
}

/* ---------- how pubs describe themselves ---------- */

/** Pubs still needing a few words that have a website of their own, the UK and Ireland first: [id => address]. */
function about_pubs(): array
{
    $contacts = q('SELECT pub_id, website FROM pub_contacts WHERE website IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
    $hand = json_decode((string)@file_get_contents(__DIR__ . '/pub-info.json'), true)['pubs'] ?? [];
    $hidden = hidden_pubs();
    $near = $far = [];
    foreach (live_pubs() as $id => $p) {
        $url = trim((string)($contacts[$id] ?? $p['website'] ?? ''));
        if ($url === '' || isset($hidden[$id]) || isset($hand[$id])) continue;
        if (!preg_match('#^https?://#i', $url)) $url = "https://$url";
        if (preg_match(ABOUT_NOT_OWN, $url)) continue;
        if (in_array(area_country((string)($p['region'] ?? ''))[0], ['Ireland', 'Northern Ireland', 'England', 'Scotland', 'Wales'], true)) $near[$id] = $url;
        else $far[$id] = $url;
    }
    return $near + $far;
}

/**
 * The short description a pub's page gives for itself (what search engines and link previews show), or null.
 * Only when it is plainly about this pub, in English and not a parked, hacked or half-built page.
 */
function about_read(string $html, string $name): ?string
{
    $x = page_dom($html);
    $meta = fn($q) => trim((string)$x->evaluate("string(//meta[$q]/@content)"));
    $low = fn($a) => "translate(@$a,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')";
    $title = trim((string)$x->evaluate('string(//title)'));
    foreach ([$meta($low('name') . "='description'"), $meta($low('property') . "='og:description'")] as $s) {
        // Some sites escape it twice.
        $s = html_entity_decode(strip_tags(html_entity_decode($s, ENT_QUOTES | ENT_HTML5)), ENT_QUOTES | ENT_HTML5);
        $s = trim(preg_replace('/[\s\x{200B}-\x{200D}\x{FEFF}]+/u', ' ', $s));
        $s = about_trim($s);
        if ($s !== null && about_good($s, $title, $name)) return $s;
    }
    return null;
}

/** Whole sentences up to ABOUT_QUOTE_MAX characters, or the start of a long one with "…". Null when too short to say anything. */
function about_trim(string $s): ?string
{
    if (mb_strlen($s) > ABOUT_QUOTE_MAX) {
        $cut = mb_substr($s, 0, ABOUT_QUOTE_MAX);
        if (preg_match('/^(.{60,}[.!?])(?=\s)/u', $cut . (mb_substr($s, ABOUT_QUOTE_MAX, 1)), $m)) $s = $m[1];
        else $s = rtrim(preg_replace('/\s+\S*$/u', '', $cut), ' ,;:-–&') . '…';
    }
    $s = trim(preg_replace('/\s*(\.\.\.|…|\[…\]|\[\.\.\.\])$/u', '…', $s));
    return mb_strlen($s) < 45 ? null : $s;
}

/** Booking-site boilerplate, old "opening soon" news and words run together: also checked when showing what was read before. */
function about_junk(string $s): bool
{
    return preg_match('/best (rate|price)s?\b.{0,12}guarantee|official (web)?site|secure online booking|detailed information about|\bopening (soon|on\b|(in )?' . PAGE_MON . '\b)|find the best offers/iu', $s)
        || preg_match('/(?<!\bMc)(?<!\bMac)(?<!\bDe)(?<=\p{Ll}{3})\p{Lu}\p{Ll}{2}/u', $s);
}

function about_good(string $s, string $title, string $name): bool
{
    if (about_junk($s)) return false;
    if (preg_match('/casino|betting|slot ?(s|machine|game)|gambl|poker|jackpot|viagra|cialis|porn|escort|crypto|forex|payday|loan|togel|judi|essay|\bseo\b|domain|for sale|lorem ipsum|wordpress|joomla|drupal|wix\b|squarespace|web ?site (is|was|coming)|under construction|coming soon|just another|default|javascript|cookie|404|not found|hosted|hosting|web ?design|permanently closed|closed down|https?:|www\.|\{|\}|<|>|@/iu', "$s $title")) return false;
    // English: enough of the small words, and next to nothing from other alphabets.
    $words = preg_split('/[^\p{L}\']+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY);
    if (count($words) < 8) return false;
    if (count(array_intersect($words, ['the', 'and', 'of', 'with', 'our', 'we', 'to', 'for', 'your', 'from', 'is', 'you', 'at'])) < 2) return false;
    if (preg_match_all('/[^\x00-\x7FÀ-ÿ‘’“”–—…•€£°®™]/u', $s) > 2) return false;
    // A list of search words isn't a description.
    if (substr_count($s, ',') > count($words) / 3.5 || substr_count($s, '|') > 1) return false;
    if (mb_strtoupper($s) === $s) return false;
    // It has to be about a pub, and about this one.
    if (!preg_match('/\b(pubs?|bars?|inn|tavern|guinness|pints?|beers?|ales?|whiske?ys?|irish|ireland|trad|craic|drinks?|food|restaurant|gastropub|brewery|hotel)\b/iu', $s)) return false;
    $flat = fn($t) => preg_replace('/[^a-z0-9]/', '', strtolower((string)iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t)));
    $all = $flat("$s $title");
    $mine = array_filter(preg_split('/[\s\-&,()\/"|]+/u', preg_replace('/[’\']s\b/u', '', $name)), fn($w) => strlen($flat($w)) > 3
        && !preg_match('/^(the|irish|pubs?|bars?|tavern|inn|house|restaurant|grill|kitchen|lounge|sports?|public|and|old|cafe|hotel|club)$/iu', $w));
    if (!$mine) return str_contains($all, $flat($name));
    foreach ($mine as $w) if (str_contains($all, $flat($w))) return true;
    return false;
}

/** Reads the front page of some pubs' websites. Run every 10 minutes by cron; each pub is read every few months. Returns how many it read. */
function about_find(callable $log, int $seconds = 200, int $max = 40): int
{
    $stop = time() + $seconds;
    $done = q('SELECT pub_id, at FROM pub_site_words')->fetchAll(PDO::FETCH_KEY_PAIR);
    $n = 0;
    $robots = [];
    foreach (about_pubs() as $pid => $url) {
        if (($done[$pid] ?? 0) > now() - ABOUT_AGAIN_DAYS * 86400) continue;
        if ($n >= $max || time() > $stop) break;
        $n++;
        // Noted before reading, so a page that breaks the reader isn't tried again every ten minutes. What it said before stays until it's read.
        q('INSERT INTO pub_site_words (pub_id, at) VALUES (?, ?) ON CONFLICT(pub_id) DO UPDATE SET at = excluded.at', [$pid, now()]);
        $text = $at = null;
        try {
            if (session_allowed($url, $robots)) {
                [$at, $html] = page_get($url);
                // Moved to Facebook and the like, or to another site altogether: not its own words.
                if (!preg_match(ABOUT_NOT_OWN, $at)) $text = about_read($html, live_pubs()[$pid]['name']);
            }
        } catch (RuntimeException) {
        } catch (Throwable $e) { error_log("about: $pid: " . $e->getMessage()); }
        q('UPDATE pub_site_words SET text = ?, url = ? WHERE pub_id = ?', [$text, $text === null ? null : $at, $pid]);
        if ($text !== null) $log("$pid: $text");
    }
    return $n;
}
