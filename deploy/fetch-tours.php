<?php
declare(strict_types=1);

// Refreshes "Irish acts on tour" (data/tours.json) from the bands' own tour pages, Ticketmaster and Skiddle. Run by cron every 10 minutes with
// --if-due: it only does the work once a day, or straight away after the key is added or "Refresh" is
// pressed on /setup-gigs/. Run without --if-due to refresh now:  sudo -u www-data php deploy/fetch-tours.php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/tours.php';
require __DIR__ . '/../app/tourpages.php';
require __DIR__ . '/../app/giglinks.php';
foreach (['pubs', 'places', 'campaigns', 'mailer', 'social', 'extras', 'music'] as $f) require_once __DIR__ . "/../app/$f.php";

/** After the gigs are in: the best link for each, start times, then emails to people following a band with a new gig. */
function after_gigs(): void
{
    $log = fn($line) => print("$line\n");
    gig_links_refresh($log);
    gig_times_refresh($log);
    follows_tell($log);
}

$dir = tours_dir();
$flag = "$dir/tours.refresh";
$lock = fopen("$dir/tours.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0); // already running

if (in_array('--if-due', $argv, true)) {
    $last = (int)(tours_status()['at'] ?? 0);
    $due = is_file($flag) || !is_file("$dir/tour-pages.json") || $last < time() - 20 * 3600;
    // After a failure, try again an hour later rather than the next day.
    if (!is_file($flag) && !(tours_status()['ok'] ?? true)) $due = $last < time() - 3600;
    if (!$due && pages_unfinished()) {
        // Carry on with bands whose websites haven't been read yet, without asking the ticket sites again.
        pages_refresh(fn($line) => print("$line\n"));
        tours_publish();
        after_gigs();
        exit(0);
    }
    if (!$due) exit(0);
}
@unlink($flag);
try {
    // The bands' own pages first, so they're up to date even if the ticket sites aren't answering.
    pages_refresh(fn($line) => print("$line\n"));
    if (!is_file("$dir/tour-pages.json")) pages_change(fn(&$all) => null);
    $events = tours_publish();
    if (!tours_any_key()) {
        tours_write("$dir/tours-status.json", ['ok' => true, 'at' => time(), 'gigs' => count($events), 'acts' => count(tours_acts()['acts']), 'actsWithGigs' => count(array_unique(array_column($events, 'act')))]);
        echo 'Done: ' . count($events) . " gigs.\n";
        after_gigs();
        exit(0);
    }
    $s = tours_fetch(fn($line) => print("$line\n"));
    echo "Done: {$s['gigs']} gigs from {$s['actsWithGigs']} acts.\n";
    after_gigs();
} catch (Throwable $e) {
    tours_write("$dir/tours-status.json", ['ok' => false, 'at' => time(), 'error' => $e->getMessage()] + array_intersect_key(tours_status(), ['gigs' => 1]));
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
