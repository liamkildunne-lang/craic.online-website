<?php
declare(strict_types=1);

// Sends queued marketing emails and website offers from /admin/ a few at a time (cfg 'campaign_per_minute', default 4, so about
// 240 an hour). Run by cron every minute. Does nothing when there's nothing queued.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/campaigns.php';
require __DIR__ . '/../app/social.php';
require __DIR__ . '/../app/sites.php';
require __DIR__ . '/../app/offer.php';
// The website offer needs the pub list, which the API normally provides.
if (!function_exists('pubs_by_id')) {
    function pubs_by_id(): array
    {
        static $by = null;
        if ($by === null) {
            $by = [];
            foreach (json_decode((string)file_get_contents(__DIR__ . '/../public/track/pubs.json'), true) as $p) $by[$p['id']] = $p;
        }
        return $by;
    }
}

$lock = fopen(dirname(cfg('db_path')) . '/emails.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0); // the last run is still going
db();
$n = campaign_run() + offer_run();
if ($n && in_array('-v', $argv, true)) echo "Tried $n.\n";
