<?php

declare(strict_types=1);

namespace Tests\Feature\Updates;

use App\Core\Scheduling\HeldTime;
use App\Core\Support\Files;
use App\Modules\Updates\HeldRequests;
use App\Modules\Updates\Http\UpdatingPage;
use App\Modules\Updates\Maintenance;
use App\Modules\Updates\UpdateRun;
use App\Modules\Updates\UpdateStep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * public/index.php while an update installs, played as a web server runs it (php-cgi): every request is told the shop is
 * updating — the error shape, a 503 with Retry-After and every answer's headers — before the app, whose files are being
 * replaced, is loaded at all; and once the flag is gone, or its install died long enough ago, the app answers again.
 */
final class MaintenanceAnswerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $cgi = self::cgi();
        if (!is_file($cgi)) {
            self::markTestSkipped("No php-cgi beside {$cgi}: a web server's request cannot be played here.");
        }
        // The front controller as it ships, before an app whose boot says it was reached.
        $app = $this->app();
        $this->root = $this->scratchDir();
        foreach (['public', 'bootstrap', 'vendor', 'storage'] as $folder) {
            mkdir("{$this->root}/{$folder}");
        }
        copy($app->basePath('public/index.php'), "{$this->root}/public/index.php");
        file_put_contents("{$this->root}/vendor/autoload.php", '<?php return require ' . var_export($app->basePath('vendor/autoload.php'), true) . ';');
        file_put_contents("{$this->root}/bootstrap/app.php", '<?php echo "the app answered"; exit;');
    }

    public function testEveryRequestIsToldToComeBackWhileAnUpdateInstalls(): void
    {
        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) time());

        [$head, $body] = $this->ask();

        self::assertMatchesRegularExpression('/^Status: 503/mi', $head);
        self::assertMatchesRegularExpression('/^Retry-After: ([1-9]|10)\r?$/mi', $head, 'a few seconds');
        self::assertMatchesRegularExpression("/^Content-Security-Policy: default-src 'none'/mi", $head, 'every answer\'s headers');
        self::assertMatchesRegularExpression('/^Content-Type: application\/json/mi', $head);
        preg_match('/^X-Request-Id: (\w+)/mi', $head, $id);
        self::assertSame(['message' => Maintenance::MESSAGE, 'request_id' => $id[1] ?? null], json_decode($body, true), 'the error shape and nothing else');
    }

    public function testTheAppAnswersOnceTheFlagIsGoneOrItsInstallDied(): void
    {
        self::assertSame('the app answered', $this->ask()[1], 'no update installs');

        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) (time() - Maintenance::SECONDS - 1));
        self::assertSame('the app answered', $this->ask()[1], 'its install died two minutes ago: the shop is never shut for good');
    }

    /** A customer's browser — one a gateway sent back above all — gets a page that asks its whole address again. */
    public function testABrowserGetsAPageThatAsksAgainWhileAnUpdateInstalls(): void
    {
        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) time());

        foreach (['/shop/payments/callback/7/abc?trans_id=5' => UpdatingPage::PAYMENT, '/' => UpdatingPage::ANY] as $address => $said) {
            [$head, $body] = $this->ask(['REQUEST_URI' => $address, 'HTTP_ACCEPT' => 'text/html,*/*;q=0.8']);

            self::assertMatchesRegularExpression('/^Status: 503/mi', $head);
            self::assertMatchesRegularExpression('/^Content-Type: text\/html; charset=utf-8/mi', $head);
            self::assertDoesNotMatchRegularExpression('/^Content-Security-Policy:.*sandbox/mi', $head);
            self::assertSame(UpdatingPage::html($said), $body);
        }
    }

    /** A gateway's webhook in the minutes an upgrade takes, its flag kept alive: kept, and answered so it is not sent again. */
    public function testAGatewaysWebhookIsKeptWhileAnUpdateInstalls(): void
    {
        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) time());
        file_put_contents("{$this->root}/config.php", "<?php return ['APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='];");
        $sent = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/shop/payments/webhooks/variza?a=1', 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '7', 'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256=ab', 'HTTP_COOKIE' => 'x=1'];

        [$head, $body] = $this->ask($sent, '{"a":1}');

        self::assertDoesNotMatchRegularExpression('/^Status: (?!200)/mi', $head);
        self::assertSame(['received' => true], json_decode($body, true));
        $requests = HeldRequests::in($this->root);
        self::assertCount(1, $requests->kept());
        self::assertSame(
            ['method' => 'POST', 'path' => '/payments/webhooks/variza', 'query' => 'a=1', 'headers' => ['content-type' => 'application/json', 'x-webhook-signature' => 'sha256=ab'], 'body' => '{"a":1}'],
            $requests->take($requests->kept()[0])['request'] ?? null,
            'as it came, but for its cookie and the prefix the shop runs under',
        );
        self::assertFileExists("{$this->root}/" . HeldTime::FILE, 'the hold is noted');

        self::assertMatchesRegularExpression('/^Status: 503/mi', $this->ask(['REQUEST_URI' => '/webhooks/telegram/x', 'REQUEST_METHOD' => 'POST'])[0], 'Telegram\'s are sent again by Telegram');
    }

    /** @return iterable<string, array{string}> What of the app may be gone while its files are replaced by hand, one folder after another */
    public static function missing(): iterable
    {
        yield 'app/' => ['app'];
        yield 'vendor/' => ['vendor'];
        yield 'bootstrap/' => ['bootstrap'];
    }

    /** Never the empty 200 Telegram and the gateways take for delivered. */
    #[DataProvider('missing')]
    public function testARequestThatFindsNotAllOfTheAppIsToldToComeBack(string $folder): void
    {
        // Composer's loader in its place, and an app of one class that boots it: no class of the shop's is there.
        file_put_contents("{$this->root}/vendor/autoload.php", '<?php spl_autoload_register(static function (string $class): void { $file = dirname(__DIR__) . "/app/" . basename(strtr($class, "\\\\", "/")) . ".php"; if (is_file($file)) { require $file; } });');
        file_put_contents("{$this->root}/bootstrap/app.php", '<?php return App\Core\Application::boot(__DIR__);');
        match ($folder) {
            'app' => null,
            'vendor' => unlink("{$this->root}/vendor/autoload.php"),
            default => unlink("{$this->root}/bootstrap/app.php"),
        };

        foreach ([false, true] as $flag) {
            $flag ? file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) time()) : null;
            [$head, $body] = $this->ask(['REQUEST_URI' => '/webhooks/telegram/x']);
            self::assertMatchesRegularExpression('/^Status: 503/mi', $head);
            self::assertMatchesRegularExpression('/^Retry-After: 10/mi', $head);
            self::assertSame(['message' => Maintenance::MESSAGE], json_decode($body, true));

            [$head, $body] = $this->ask(['HTTP_ACCEPT' => 'text/html']);
            self::assertMatchesRegularExpression('/^Status: 503/mi', $head);
            self::assertStringContainsString('<meta http-equiv="refresh" content="10">', $body);
            self::assertStringContainsString(Maintenance::MESSAGE, $body);
        }
    }

    /**
     * An install that died while it swapped the folders — between two of them, or between one's own two renames —: finished
     * by the requests that come once its flag is over, so the owner's panel answers again.
     */
    public function testASwapCutShortIsFinishedByTheNextRequests(): void
    {
        $updates = "{$this->root}/storage/updates";
        foreach (["{$updates}/previous/bootstrap", "{$updates}/9.9.9/bootstrap", "{$updates}/9.9.9/routes", "{$this->root}/routes"] as $folder) {
            mkdir($folder, recursive: true);
        }
        // bootstrap/ was moved aside, and the process died; routes/ not reached yet.
        rename("{$this->root}/bootstrap/app.php", "{$updates}/previous/bootstrap/app.php");
        rmdir("{$this->root}/bootstrap");
        file_put_contents("{$updates}/9.9.9/bootstrap/app.php", '<?php echo "the release answered"; exit;');
        file_put_contents("{$updates}/9.9.9/routes/web.php", 'new');
        file_put_contents("{$this->root}/routes/web.php", 'old');
        file_put_contents("{$updates}/state.json", json_encode((new UpdateRun('9.9.9', '0.1.0', UpdateStep::Install, installing: true, paths: ['bootstrap', 'routes']))->kept()));
        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) time());

        self::assertMatchesRegularExpression('/^Status: 503/mi', $this->ask()[0], 'its flag still fresh: it may be alive');
        self::assertFileDoesNotExist("{$this->root}/bootstrap/app.php", 'nothing touched meanwhile');

        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) (time() - Maintenance::SECONDS - 1));
        self::assertMatchesRegularExpression('/^Status: 503/mi', $this->ask()[0], 'the request that finishes it');
        self::assertSame('the release answered', $this->ask()[1]);
        self::assertSame(['new', 'old'], [file_get_contents("{$this->root}/routes/web.php"), file_get_contents("{$updates}/previous/routes/web.php")]);
        self::assertStringContainsString('the app answered', (string) file_get_contents("{$updates}/previous/bootstrap/app.php"), 'kept for going back');
    }

    /** @return iterable<string, array{list<string>}> The release's paths swapped before the install died, public/ always first */
    public static function swappedBefore(): iterable
    {
        yield 'public/ alone' => [[]];
        yield 'app/ moved aside, none in its place' => [['app aside']];
        yield 'app/ too' => [['app']];
        yield 'all but vendor/' => [['app', 'bootstrap']];
    }

    /**
     * The same with a release's vendor/, whose class map is authoritative: until its turn, the last, the old one names
     * none of the new version's classes, those that finish the swap among them.
     *
     * @param list<string> $before
     */
    #[DataProvider('swappedBefore')]
    public function testASwapCutShortIsFinishedThoughTheOldClassMapNamesNoNewClass(array $before): void
    {
        $updates = "{$this->root}/storage/updates";
        $release = "{$updates}/9.9.9";
        $project = $this->app()->basePath('app');
        foreach (['Modules/Updates', 'Modules/Updates/Http', 'Modules/Updates/Exceptions', 'Core/Scheduling', 'Core/Support'] as $folder) {
            mkdir("{$release}/app/{$folder}", recursive: true);
            foreach (Files::in("{$project}/{$folder}", '.php') as $file) {
                copy($file, "{$release}/app/{$folder}/" . basename($file));
            }
        }
        mkdir("{$release}/bootstrap");
        file_put_contents("{$release}/bootstrap/app.php", '<?php echo "the release answered"; exit;');
        mkdir("{$release}/vendor");
        rename("{$this->root}/vendor/autoload.php", "{$release}/vendor/autoload.php");
        // 0.12.1's: it has the flag's class and the request's id, and nothing that came after.
        file_put_contents("{$this->root}/vendor/autoload.php", sprintf(
            '<?php $real = require %s; $real->unregister(); spl_autoload_register(static function (string $class) use ($real): void { if (!in_array(strrchr($class, "\\\\"), ["\\\\CutInstall", "\\\\HeldTime", "\\\\HeldRequests", "\\\\UpdatingPage"], true)) { $real->loadClass($class); } });',
            var_export($this->app()->basePath('vendor/autoload.php'), true),
        ));
        mkdir("{$this->root}/app");
        file_put_contents("{$this->root}/app/old.php", 'old');
        mkdir("{$updates}/previous/public", recursive: true);
        foreach ($before as $path) {
            rename("{$this->root}/" . strtok($path, ' '), "{$updates}/previous/" . strtok($path, ' '));
            str_ends_with($path, ' aside') || rename("{$release}/{$path}", "{$this->root}/{$path}");
        }
        file_put_contents("{$updates}/state.json", json_encode((new UpdateRun('9.9.9', '0.12.1', UpdateStep::Install, installing: true, paths: ['public', 'app', 'bootstrap', 'vendor']))->kept()));

        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) time());
        foreach ([[], ['HTTP_ACCEPT' => 'text/html']] as $asked) {
            self::assertMatchesRegularExpression('/^Status: 503/mi', $this->ask($asked)[0], 'its flag still fresh');
        }

        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) (time() - Maintenance::SECONDS - 1));
        self::assertMatchesRegularExpression('/^Status: 503/mi', $this->ask()[0], 'the request that finishes it');
        self::assertSame('the release answered', $this->ask()[1]);
        self::assertSame([true, true, false], [is_file("{$updates}/previous/app/old.php"), is_file("{$this->root}/app/Modules/Updates/CutInstall.php"), is_dir("{$release}/vendor")]);
    }

    /**
     * @param array<string, string> $server The request's own, over the shop's API's
     * @return array{string, string} The answer of php-cgi to the request: its head and its body
     */
    private function ask(array $server = [], string $sent = ''): array
    {
        $process = proc_open([self::cgi(), '-d', 'display_errors=0'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $server + [
            'REDIRECT_STATUS' => '200',
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/api/app',
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => "{$this->root}/public/index.php",
            'SERVER_NAME' => 'shop.example',
            'SERVER_PORT' => '80',
            'REMOTE_ADDR' => '127.0.0.1',
        ] + array_filter(getenv(), static fn(string $name): bool => !str_starts_with($name, 'HTTP_'), ARRAY_FILTER_USE_KEY));
        self::assertIsResource($process);
        fwrite($pipes[0], $sent);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        [$head, $body] = explode("\r\n\r\n", $output, 2) + ['', ''];

        return [$head, $body];
    }

    private static function cgi(): string
    {
        return dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php-cgi.exe' : 'php-cgi');
    }
}
