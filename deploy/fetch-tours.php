<?php
declare(strict_types=1);

// Refreshes "Irish acts on tour" (data/tours.json) from Ticketmaster and Skiddle. Run by cron every 10 minutes with
// --if-due: it only does the work once a day, or straight away after the key is added or "Refresh" is
// pressed on /setup-gigs/. Run without --if-due to refresh now:  sudo -u www-data php deploy/fetch-tours.php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/tours.php';

$dir = tours_dir();
$flag = "$dir/tours.refresh";
$lock = fopen("$dir/tours.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0); // already running

if (in_array('--if-due', $argv, true)) {
    if (!tours_any_key()) exit(0);
    $last = (int)(tours_status()['at'] ?? 0);
    $due = is_file($flag) || $last < time() - 20 * 3600;
    // After a failure, wait an hour before trying again.
    if (!is_file($flag) && !(tours_status()['ok'] ?? true) && $last > time() - 3600) $due = false;
    if (!$due) exit(0);
}
@unlink($flag);
try {
    $s = tours_fetch(fn($line) => print("$line\n"));
    echo "Done: {$s['gigs']} gigs from {$s['actsWithGigs']} acts.\n";
} catch (Throwable $e) {
    tours_write("$dir/tours-status.json", ['ok' => false, 'at' => time(), 'error' => $e->getMessage()] + array_intersect_key(tours_status(), ['gigs' => 1]));
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
