<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Core\Config\ConfigValues;
use App\Core\Config\Repository as Config;
use Tests\TestCase;

/**
 * The shop's configuration comes from config.php alone. Under a web server PHP hands a request's headers to the script
 * as HTTP_* variables beside the environment's ($_SERVER, and getenv() under FastCGI) — its Content-Type and
 * Content-Length as CONTENT_TYPE and CONTENT_LENGTH: while the configuration was read from the environment, a setting
 * spelled that way was any visitor's to choose for their request (a `Timeout: 0` header lifted every time limit of the
 * calls to Telegram while the key was HTTP_TIMEOUT). Nothing the environment holds — put there by a request or by the
 * host — reaches it now.
 */
final class ConfigurationSourceTest extends TestCase
{
    /** Every way PHP has to read the environment (its functions' names in any case). */
    private const READS_IT = '/\b(?:apache_)?getenv\s*\(|\$_ENV\b|\bINPUT_ENV\b|(?<![\w>$:])env\s*\(/i';

    public function testWhatTheEnvironmentHoldsNeverReachesTheConfiguration(): void
    {
        [$server, $env] = [$_SERVER, $_ENV];
        $_SERVER = ['HTTP_APP_DEBUG' => 'true', 'APP_DEBUG' => 'true', 'HTTP_OUTGOING_HTTP_TIMEOUT' => '0', 'DB_PASSWORD' => 'from a header'] + $_SERVER;
        $_ENV = ['APP_DEBUG' => 'true', 'DB_HOST' => 'elsewhere.example', 'APP_KEY' => 'base64:theirs'] + $_ENV;
        putenv('APP_DEBUG=true');
        putenv('OUTGOING_HTTP_TIMEOUT=0');
        try {
            $config = Config::fromDirectory($this->app()->configPath(), new ConfigValues([]));
        } finally {
            [$_SERVER, $_ENV] = [$server, $env];
            putenv('APP_DEBUG');
            putenv('OUTGOING_HTTP_TIMEOUT');
        }

        self::assertFalse($config->get('app.debug'));
        self::assertSame(30.0, $config->get('app.http_timeout'), 'the time limit is the shop\'s');
        self::assertSame('', $config->get('app.key'));
        self::assertSame([], $config->get('database.connection'), 'no DB_* setting but config.php\'s');
    }

    public function testNoCodeReadsTheEnvironmentForWhatItRunsWith(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['app', 'bootstrap', 'config', 'public', 'routes'] as $folder) {
            $read = 0;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$folder}", \FilesystemIterator::SKIP_DOTS)) as $file) {
                /** @var \SplFileInfo $file */
                if ($file->getExtension() === 'php') {
                    $read++;
                    self::assertDoesNotMatchRegularExpression(self::READS_IT, (string) file_get_contents($file->getPathname()), "{$file->getPathname()} reads the environment");
                }
            }
            self::assertGreaterThan(0, $read, "{$folder}/ was read");
        }
    }

    /** The guard above sees every way PHP has to read it, and none in what only looks like one. */
    public function testTheGuardKnowsEveryWayToReadTheEnvironment(): void
    {
        foreach (['getenv("APP_KEY")', '\getenv ( )', 'GetEnv("X")', '$_ENV["X"]', 'env("X")', 'return env( "X" );', 'filter_input(INPUT_ENV, "X")', 'apache_getenv("X")'] as $code) {
            self::assertMatchesRegularExpression(self::READS_IT, $code);
        }
        foreach (['$this->env("X")', 'Loader::env("X")', '$env("X")', 'HINT_ENV_ADMIN'] as $code) {
            self::assertDoesNotMatchRegularExpression(self::READS_IT, $code);
        }
    }
}
