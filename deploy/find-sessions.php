<?php
declare(strict_types=1);

// Reads pubs' own websites, a few pubs at a time: weekly live music for the admin to approve on /setup-gigs/, and the sport and food
// they mention, which go straight on the pub's page with a link (app/music.php).
// Then reads how pubs describe themselves on their own websites, for the few words on each pub's page (app/about.php).
// Run by cron every 10 minutes; each pub is looked at once a month.
if (PHP_SAPI !== 'cli') exit(1);
foreach (['bootstrap', 'pubs', 'tours', 'tourpages', 'social', 'extras', 'music', 'about'] as $f) require __DIR__ . "/../app/$f.php";
$lock = fopen(dirname(cfg('db_path')) . '/sessions-find.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0); // the last run is still going
db();
$n = sessions_find(fn($line) => print("$line\n"));
if (in_array('-v', $argv, true)) echo "Looked at $n pubs.\n";
$n = about_find(fn($line) => print("$line\n"));
if (in_array('-v', $argv, true)) echo "Read what $n pubs say about themselves.\n";
