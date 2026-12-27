<?php

declare(strict_types=1);

/*
 * The scheduler as a PHP script by itself: `php bin/cron.php` is `php bin/console schedule:run --quiet`, for a host
 * whose Cron Jobs form takes nothing but a PHP script ("Only PHP scripts are allowed in cron jobs") — no curl, nothing
 * after the script's name, no redirection. The panel gives the whole line, the host's PHP and this file's path, ready
 * to copy (Scheduling\CronScript). It says nothing while all is well, so the job needs no `> /dev/null`; a run that
 * could not be made says why, as the console does.
 *
 * Written so that any PHP 7 reads it: a PHP older than the shop needs is then told so by Composer, in words, and not
 * by a syntax error.
 */

use App\Core\Logging\Redact;
use Symfony\Component\Console\Input\ArrayInput;

if (PHP_SAPI !== 'cli') {
    echo 'bin/cron.php must be run from the command line.' . PHP_EOL;
    exit(1);
}

$root = dirname(__DIR__);

// While an update swaps the app's files this tick waits for the next minute's, as a request is told to come back
// (public/index.php) — before the app is loaded, whose files are being replaced. The flag, how long it holds and what
// counts as one are Updates\Maintenance's (FLAG, SECONDS, retryAfter()), read here without a class: the time the work
// last said it is alive, not yet two minutes old and not ahead of the clock.
$held = trim((string) @file_get_contents("{$root}/storage/updating.flag"));
$left = preg_match('/^\d{1,12}$/D', $held) === 1 ? (int) $held + 120 - time() : 0;
if ($left > 0 && $left <= 120) {
    exit(0);
}

try {
    $app = require "{$root}/bootstrap/app.php";
} catch (Throwable $e) {
    // The console says what stopped a run; what stopped the app from starting is said here, as a log line would say it.
    // Where its classes do not load yet (Composer itself refused this PHP), nothing of the shop's was read to be hidden.
    $why = class_exists(Redact::class) ? Redact::text($e->getMessage()) : $e->getMessage();
    fwrite(STDERR, "AmoBot's scheduler could not start: {$why} (" . $e->getFile() . ':' . $e->getLine() . ')' . PHP_EOL);
    exit(1);
}

$input = new ArrayInput(['command' => 'schedule:run', '--quiet' => true]);
$input->setInteractive(false);

exit($app->console()->run($input));
