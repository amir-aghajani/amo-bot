<?php

declare(strict_types=1);

/*
 * The front controller for everything PHP answers (the API, webhooks, cron). The document root should be this folder;
 * on shared hosting the root .htaccess forwards here. The panels (admin/, agent/, assets/) and the mini app (app/) are
 * static files.
 */

use App\Core\Http\AfterResponse;
use App\Core\Http\ErrorHandler;
use App\Core\Http\Middleware\SecurityHeadersMiddleware;
use App\Core\Http\RequestId;
use App\Core\Logging\Redact;
use App\Core\Scheduling\HeldTime;
use App\Modules\Updates\CutInstall;
use App\Modules\Updates\HeldRequests;
use App\Modules\Updates\Http\UpdatingPage;
use App\Modules\Updates\Maintenance;

// No answer names what runs the shop, and no warning (with a server path) prints — even before the app is loaded, on a
// host that ships display_errors on.
header_remove('X-Powered-By');
ini_set('display_errors', '0');

// Under `php -S … public/index.php`, do what public/.htaccess does: real files as they are, any other /admin, /agent or
// /app address that page.
if (PHP_SAPI === 'cli-server') {
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if ($path !== '/' && is_file(__DIR__ . $path)) {
        return false;
    }
    // A build file that is not there is a 404, never a page (see public/.htaccess).
    if (str_starts_with($path, '/assets/') || str_starts_with($path, '/app/assets/')) {
        http_response_code(404);

        return true;
    }
    if (preg_match('~^/(admin|agent|app)(/|\z)~', $path, $panel) === 1) {
        $page = __DIR__ . '/' . $panel[1] . '/index.html';
        if (!is_file($page)) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo "The panels are not built: run `pnpm build` (or open them through `pnpm dev`).\n";

            return true;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
        readfile($page);

        return true;
    }
}

/*
 * An answer made without the app, with every answer's security headers and the request's id.
 *
 * @param array<string, string> $headers
 */
$send = static function (string $id, int $status, string $body, array $headers = []): void {
    header_remove('X-Powered-By');
    http_response_code($status);
    foreach (['Content-Type' => 'application/json', ...SecurityHeadersMiddleware::HEADERS, ...$headers, RequestId::HEADER => $id] as $name => $value) {
        header("{$name}: {$value}");
    }
    echo $body;
};

/** The error shape. */
$error = static fn(string $id, string $message): string => (string) json_encode(['message' => $message, 'request_id' => $id], JSON_UNESCAPED_UNICODE);

$browser = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html');

/*
 * What is answered when the app's own files are not all there (being replaced by hand, or an upload or an install cut
 * short), with nothing of theirs: come back — never an empty 200, which Telegram and the gateways take for delivered.
 */
$comeBack = static function () use ($browser): void {
    if (headers_sent()) {
        return;
    }
    $message = 'فروشگاه در حال به‌روزرسانی است؛ چند لحظه دیگر دوباره امتحان کنید.';
    http_response_code(503);
    header('Retry-After: 10');
    header('Cache-Control: no-store');
    header('Content-Type: ' . ($browser ? 'text/html; charset=utf-8' : 'application/json'));
    echo $browser
        ? '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta http-equiv="refresh" content="10"><title>AmoBot</title><p>' . $message . '</p></html>'
        : json_encode(['message' => $message], JSON_UNESCAPED_UNICODE);
};

/*
 * The last resort when the app could not answer (it did not start, or a fatal error ended it): the generic 500, the
 * details in storage/logs/php-errors.log under the request's id — or, its files not all there, $comeBack.
 */
$lastResort = static function (string $why) use ($send, $error, $comeBack): void {
    try {
        if (!class_exists(RequestId::class)) {
            $comeBack();

            return;
        }
        $id = RequestId::current() ?? RequestId::generate();
        error_log("AmoBot could not answer request {$id}: " . Redact::text($why));
        if (!headers_sent()) {
            $send($id, 500, $error($id, ErrorHandler::MESSAGES[500]));
        }
    } catch (\Throwable) {
        $comeBack();
    }
};

// A fatal error is no exception and ends the request where it stands; the memory reserved here lets the answer be made
// when the request ran out of its own.
$reserved = str_repeat(' ', 32768);
register_shutdown_function(static function () use (&$reserved, $lastResort): void {
    $reserved = null;
    $error = error_get_last();
    if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    // What the request had written of its answer is not one.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $lastResort(sprintf('%s in %s:%d', $error['message'], $error['file'], $error['line']));
});

try {
    $root = dirname(__DIR__);
    // An install that died two minutes ago or more left its flag — and, between a folder's two renames, the old folder
    // aside and none in its place: put back, so there is an app to finish the swap (CutInstall).
    $flag = "{$root}/storage/updating.flag";
    $cut = is_file($flag) && (int) file_get_contents($flag) < time() - 120;
    foreach ($cut ? @scandir("{$root}/storage/updates/previous") ?: [] : [] as $name) {
        if (is_dir("{$root}/storage/updates/previous/{$name}") && !file_exists("{$root}/{$name}")) {
            rename("{$root}/storage/updates/previous/{$name}", "{$root}/{$name}");
        }
    }

    if (!is_file("{$root}/bootstrap/app.php")) {
        $comeBack();

        return;
    }

    // While an update installs (Maintenance), every other request is told to come back — before the app is loaded, since
    // its files are being replaced —, but what a payment gateway says, which may not be said again, is kept (HeldRequests).
    // Without vendor/ the app cannot start, which $lastResort answers.
    $loads = is_file("{$root}/vendor/autoload.php");
    if ($loads) {
        require_once "{$root}/vendor/autoload.php";
    }
    // Between an install's renames vendor/ may be the other version's, whose class map names none of this one's new
    // classes: the app's are then found by their files, the release's own while its app/ still waits to be swapped in.
    if ($loads && is_file($flag)) {
        $state = json_decode((string) @file_get_contents("{$root}/storage/updates/state.json"), true);
        $version = is_array($state) && is_string($state['version'] ?? null) && preg_match('/^\d+\.\d+\.\d+\z/', $state['version']) === 1 ? $state['version'] : null;
        $places = $version === null ? [$root] : ["{$root}/storage/updates/{$version}", $root];
        spl_autoload_register(static function (string $class) use ($places): void {
            foreach (str_starts_with($class, 'App\\') ? $places : [] as $place) {
                $file = "{$place}/app/" . strtr(substr($class, 4), '\\', '/') . '.php';
                if (is_file($file)) {
                    require_once $file;

                    return;
                }
            }
        }, prepend: true);
    }
    $wait = $loads ? Maintenance::retryAfter($flag, time()) : null;
    if ($wait !== null) {
        $kept = null;
        try {
            (new HeldTime("{$root}/" . HeldTime::FILE))->begin();
            $kept = HeldRequests::in($root)->keepThis();
        } catch (\Throwable) {
            // A class of theirs is being replaced at this moment: refused as any other, to be sent again.
        }
        $id = RequestId::generate();
        $after = ['Retry-After' => (string) $wait];
        if ($browser) {
            $return = HeldRequests::isReturn((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'));
            $send($id, 503, UpdatingPage::html($return ? UpdatingPage::PAYMENT : UpdatingPage::ANY), UpdatingPage::HEADERS + $after);
        } elseif ($kept !== null) {
            $send($id, 200, (string) json_encode(HeldRequests::answer($kept)));
        } else {
            $send($id, 503, $error($id, Maintenance::MESSAGE), $after);
        }

        return;
    }
    if ($cut && $loads && CutInstall::finish($root)) {
        // The next request runs on the release's files alone.
        $comeBack();

        return;
    }

    $app = require "{$root}/bootstrap/app.php";
    $app->http()->run();
    // What the request left for after its answer (the report group's queue), the answer already out.
    $app->container()->get(AfterResponse::class)->run();
} catch (\Throwable $e) {
    $lastResort((string) $e);
}
