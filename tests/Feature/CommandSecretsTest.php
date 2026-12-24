<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\BotInfoCommand;
use App\Console\Commands\BotPollCommand;
use App\Console\Commands\BotWebhookDeleteCommand;
use App\Console\Commands\BotWebhookSetCommand;
use App\Console\Kernel;
use App\Core\Installation;
use App\Modules\Imports\Enums\ImportPhase;
use App\Modules\Imports\Enums\ImportSource;
use App\Modules\Imports\Models\Import;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * No command of bin/console prints a secret when it fails: whatever escapes one — each by its name, a secret of every
 * kind in the failure (a bot's token in an address and bare, an address's login, a key in its query, the secret a webhook
 * or the cron address ends with) —, and what those that catch a failure themselves say of it.
 */
final class CommandSecretsTest extends BotTestCase
{
    /** What must never be printed, by its kind. */
    private const SECRETS = [
        'a token in an address' => 'AAFaddressFaddressFaddressFaddressF',
        'a bare token' => 'AAFbareFbareFbareFbareFbareFbareFba',
        "an address's login" => 'proxy-pass',
        "a key in an address's query" => 'gateway-key-77',
        'the webhook\'s secret' => 'webhook-secret-77',
        "an agent's webhook's" => 'agent-secret-77',
        "the cron's" => 'cron-secret-77',
    ];

    private const FAILURE = 'Failed: https://api.telegram.org/bot123456789:AAFaddressFaddressFaddressFaddressF/getMe'
        . ' | 123456789:AAFbareFbareFbareFbareFbareFbareFba'
        . ' | socks5h://shop:proxy-pass@proxy.example:1080'
        . ' | https://pay.example/verify?id=7&api_key=gateway-key-77'
        . ' | https://shop.example/webhooks/telegram/webhook-secret-77'
        . ' | https://shop.example/webhooks/telegram/bot/3/agent-secret-77'
        . ' | https://shop.example/cron/cron-secret-77';

    /** @return iterable<string, array{class-string<Command>}> Every command bin/console has */
    public static function commands(): iterable
    {
        foreach ((array) (new \ReflectionClassConstant(Kernel::class, 'COMMANDS'))->getValue() as $class) {
            yield substr((string) strrchr($class, '\\'), 1) => [$class];
        }
    }

    /** @param class-string<Command> $class */
    #[DataProvider('commands')]
    public function testWhatEscapesACommandIsPrintedWithoutASecretOfAnyKind(string $class): void
    {
        $this->swap($class, new class extends Command {
            protected function configure(): void
            {
                $this->ignoreValidationErrors();
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                throw new \RuntimeException('Outer: ' . CommandSecretsTest::failure(), previous: new \Error(CommandSecretsTest::failure()));
            }
        });
        $name = ((new \ReflectionClass($class))->getAttributes(AsCommand::class)[0] ?? self::fail("{$class} has no name."))->newInstance()->name;

        [$status, $printed] = $this->ran(['command' => $name], OutputInterface::VERBOSITY_DEBUG);

        self::assertNotSame(Command::SUCCESS, $status);
        self::assertStringContainsString('proxy.example:1080', $printed, 'the failure is told');
        self::assertNothingSecretIn($printed);
    }

    /** @return iterable<string, array{class-string<Command>, string, array<string, mixed>}> */
    public static function commandsThatAskTelegram(): iterable
    {
        yield 'bot:info' => [BotInfoCommand::class, 'getMe', []];
        yield 'bot:webhook:set' => [BotWebhookSetCommand::class, 'setWebhook', []];
        yield 'bot:webhook:delete' => [BotWebhookDeleteCommand::class, 'deleteWebhook', []];
        yield 'bot:poll' => [BotPollCommand::class, 'deleteWebhook', ['--once' => true, '--no-schedule' => true]];
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $options
     */
    #[DataProvider('commandsThatAskTelegram')]
    public function testWhatACommandSaysOfTelegramOutOfReachHasNoToken(string $class, string $method, array $options): void
    {
        $this->config(['app.url' => 'https://shop.example', 'telegram.webhook_secret' => 'webhook-secret-77']);
        $this->agentBot();
        $this->telegram()->on($method, static function (array $params, string $token) use ($method): never {
            $address = "https://api.telegram.org/bot{$token}/{$method}";
            throw new ConnectException("cURL error 7: Failed to connect for {$address}", new Request('POST', $address));
        });
        $name = ((new \ReflectionClass($class))->getAttributes(AsCommand::class)[0] ?? self::fail("{$class} has no name."))->newInstance()->name;

        [, $printed] = $this->ran(['command' => $name] + $options, OutputInterface::VERBOSITY_DEBUG);

        self::assertNotSame('', $printed);
        self::assertNothingSecretIn($printed);
        foreach ([FakeTelegram::TOKEN, FakeTelegram::AGENT_TOKEN] as $token) {
            self::assertStringNotContainsString(explode(':', $token)[1], $printed);
        }
    }

    public function testAPanelProbedThroughAProxyThatFailsIsToldWithoutItsLoginNorThePanels(): void
    {
        $this->panelHttp()->refuse(new ConnectException('cURL error 97: cannot complete SOCKS5 connection through socks5h://shop:proxy-pass@proxy.example:1080 for https://admin:panel-pass@panel.example/base/login', new Request('GET', 'https://panel.example')));

        [$status, $printed] = $this->ran([
            'command' => 'panel:probe',
            'driver' => '3x-ui',
            'url' => 'https://panel.example:2053/base',
            '--username' => 'admin',
            '--password' => 'panel-pass',
            '--proxy' => 'socks5h://shop:proxy-pass@proxy.example:1080',
        ], OutputInterface::VERBOSITY_DEBUG);

        self::assertSame(Command::FAILURE, $status, $printed);
        self::assertStringNotContainsString('panel-pass', $printed);
        self::assertNothingSecretIn($printed);
    }

    /** @return iterable<string, array{Response|null, int}> What the panel answers, a failure or an inbound's name, each full of secrets */
    public static function panelsWords(): iterable
    {
        yield 'a failure' => [new Response(200, [], (string) json_encode(['success' => false, 'msg' => 'Bad token panel-token-77. ' . self::FAILURE])), Command::FAILURE];
        yield 'an inbound\'s name' => [null, Command::SUCCESS];
    }

    #[DataProvider('panelsWords')]
    public function testWhatAPanelSaysIsPrintedWithoutASecretOfAnyKind(?Response $answer, int $status): void
    {
        if ($answer !== null) {
            $this->panelHttp()->raw($answer);
        } else {
            $this->panelHttp()->ok(
                [['id' => 1, 'remark' => 'VLESS', 'protocol' => 'vless', 'port' => 443, 'enable' => true]],
                ['cpu' => 3.5, 'mem' => ['current' => 1, 'total' => 4], 'disk' => ['current' => 1, 'total' => 8], 'xray' => ['state' => 'running', 'version' => 'v25.10.31']],
                [['id' => 1, 'tag' => 'in-443', 'remark' => 'panel-token-77 ' . self::FAILURE, 'protocol' => 'vless', 'port' => 443, 'enable' => true, 'settings' => ['clients' => []], 'streamSettings' => ['network' => 'tcp', 'security' => 'none'], 'clientStats' => []]],
                ['subEnable' => false, 'subPort' => 2096, 'subPath' => '/sub/'],
            );
        }

        [$ended, $printed] = $this->ran(['command' => 'panel:probe', 'driver' => '3x-ui', 'url' => 'https://panel.example:2053/base', '--token' => 'panel-token-77'], OutputInterface::VERBOSITY_DEBUG);

        self::assertSame($status, $ended, $printed);
        self::assertStringContainsString('api.telegram.org/bot***/getMe', $printed, 'its words are told');
        self::assertStringNotContainsString('panel-token-77', $printed);
        self::assertNothingSecretIn($printed);
    }

    public function testAnImportsKeptErrorIsPrintedWithoutASecretOfAnyKind(): void
    {
        $this->service(Installation::class)->markInstalled();
        $import = Import::query()->create(['bot_id' => 1, 'migrator' => 'mirzabot', 'source' => ImportSource::Database, 'phase' => ImportPhase::Failed]);
        $import->forceFill(['error' => self::FAILURE])->save();

        [$ended, $printed] = $this->ran(['command' => 'import:run', 'id' => (string) $import->id], OutputInterface::VERBOSITY_DEBUG);

        self::assertSame(Command::FAILURE, $ended);
        self::assertStringContainsString('proxy.example:1080', $printed, 'the failure is told');
        self::assertNothingSecretIn($printed);
    }

    /** The failure with a secret of every kind, for the command's stand-in. */
    public static function failure(): string
    {
        return self::FAILURE;
    }

    /**
     * The command run as bin/console runs it.
     *
     * @param array<string, mixed> $input
     * @return array{int, string} Its exit code, and what it printed without the breaks a terminal's width puts in
     */
    private function ran(array $input, int $verbosity): array
    {
        $console = Kernel::create($this->app());
        $console->setAutoExit(false);
        $output = new BufferedOutput($verbosity);
        $status = $console->run(new ArrayInput($input), $output);

        return [$status, (string) preg_replace('/\s+/', '', $output->fetch())];
    }

    private static function assertNothingSecretIn(string $printed): void
    {
        foreach (self::SECRETS as $kind => $secret) {
            self::assertStringNotContainsString($secret, $printed, $kind);
        }
    }
}
