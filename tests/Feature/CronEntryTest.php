<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Updates\Maintenance;
use Tests\TestCase;

/**
 * bin/cron.php, the scheduler as a PHP script by itself, run as a cron job runs it — a process of its own, nothing after
 * the script's name — before an app that says how it was asked: it asks for `schedule:run`, quietly, says nothing of its
 * own and ends as the run ended; and while an update swaps the app's files it loads none of them.
 */
final class CronEntryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        // The script as it ships, before an app that notes it was loaded, and what its console was asked.
        $app = $this->app();
        $this->root = $this->scratchDir();
        foreach (['bin', 'bootstrap', 'storage'] as $folder) {
            mkdir("{$this->root}/{$folder}");
        }
        copy($app->basePath('bin/cron.php'), "{$this->root}/bin/cron.php");
        file_put_contents("{$this->root}/bootstrap/app.php", '<?php
            file_put_contents(dirname(__DIR__) . "/loaded", "1");
            require ' . var_export($app->basePath('vendor/autoload.php'), true) . ';

            return new class {
                public function console(): object
                {
                    return new class {
                        public function run(Symfony\Component\Console\Input\InputInterface $input): int
                        {
                            file_put_contents(dirname(__DIR__) . "/asked.json", json_encode([
                                "command" => $input->getFirstArgument(),
                                "quiet" => $input->hasParameterOption("--quiet", true),
                                "interactive" => $input->isInteractive(),
                            ]));

                            return 3;
                        }
                    };
                }
            };');
    }

    public function testATickAsksForTheSchedulersRunQuietlyAndEndsAsItEnded(): void
    {
        [$code, $said] = $this->tick();

        self::assertSame(['command' => 'schedule:run', 'quiet' => true, 'interactive' => false], json_decode((string) file_get_contents("{$this->root}/asked.json"), true));
        self::assertSame(3, $code, 'the run\'s own exit code');
        self::assertSame('', $said, 'nothing of its own: the job needs no redirection');
    }

    public function testATickLoadsNothingWhileAnUpdateSwapsTheAppsFiles(): void
    {
        file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) (time() - Maintenance::SECONDS + 30) . "\n");
        self::assertNotNull(Maintenance::retryAfter("{$this->root}/" . Maintenance::FLAG, time()), 'a request is told to come back');

        self::assertSame([0, ''], $this->tick(), 'the next minute\'s tick finds the files whole');
        self::assertFileDoesNotExist("{$this->root}/loaded", 'not one file of the app was read');
    }

    public function testATickRunsOnceTheFlagIsGoneOldOrNoTime(): void
    {
        $flags = [
            (string) (time() - Maintenance::SECONDS - 1) => 'its install died two minutes ago',
            (string) (time() + 864000) => 'a time ahead of the clock (it was put back since): no install is alive',
            'soon' => 'no time in it',
            '' => 'empty',
        ];
        foreach ($flags as $flag => $why) {
            file_put_contents("{$this->root}/" . Maintenance::FLAG, (string) $flag);
            @unlink("{$this->root}/asked.json");
            self::assertNull(Maintenance::retryAfter("{$this->root}/" . Maintenance::FLAG, time()), "the shop is open to a request too: {$why}");

            self::assertSame(3, $this->tick()[0], $why);
            self::assertFileExists("{$this->root}/asked.json", $why);
        }
    }

    /** What stopped the app from starting is said, as a log line would say it — the console says only what stopped a run. */
    public function testAnAppThatCannotStartSaysWhy(): void
    {
        file_put_contents("{$this->root}/bootstrap/app.php", '<?php
            require ' . var_export($this->app()->basePath('vendor/autoload.php'), true) . ';
            throw new RuntimeException("config.php is not the shop\'s: https://api.telegram.org/bot123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw/getMe");');

        [$code, $said] = $this->tick();

        self::assertSame(1, $code);
        self::assertStringContainsString("AmoBot's scheduler could not start: config.php is not the shop's", $said);
        self::assertStringContainsString('app.php:3', $said, 'and where');
        self::assertStringNotContainsString('AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw', $said, 'a cron\'s mail holds no secret');
    }

    /** Composer refuses a PHP older than the shop needs before any class of the shop's can load: its words are the reason. */
    public function testAPhpComposerRefusesIsToldWhy(): void
    {
        file_put_contents("{$this->root}/bootstrap/app.php", '<?php throw new RuntimeException("Composer detected issues in your platform: Your Composer dependencies require a PHP version \\">= 8.3.0\\". You are running 7.4.33.");');

        foreach (['0', '1'] as $shown) {
            [$code, $said] = $this->tick([PHP_BINARY, '-d', "display_errors={$shown}"]);

            self::assertSame(1, $code);
            self::assertStringContainsString('could not start: Composer detected issues in your platform: Your Composer dependencies require a PHP version ">= 8.3.0". You are running 7.4.33.', $said, "display_errors={$shown}");
        }
    }

    /** A request that reached the file — a web server that reads no .htaccess, the app's folder its document root — runs nothing. */
    public function testOnlyTheCommandLineRunsIt(): void
    {
        $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php-cgi.exe' : 'php-cgi');
        if (!is_file($cgi)) {
            self::markTestSkipped("No php-cgi beside {$cgi}: a web server's PHP cannot be played here.");
        }

        [$code, $said] = $this->tick([$cgi, '-q', '-d', 'display_errors=0']);

        self::assertSame(1, $code);
        self::assertStringContainsString('must be run from the command line', $said);
        self::assertFileDoesNotExist("{$this->root}/loaded");
    }

    /**
     * Run the script in a process of its own.
     *
     * @param list<string> $php The PHP that runs it, with its options
     * @return array{int, string} Its exit code, and all it said
     */
    private function tick(array $php = [PHP_BINARY]): array
    {
        $process = proc_open([...$php, "{$this->root}/bin/cron.php"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $said];
    }
}
