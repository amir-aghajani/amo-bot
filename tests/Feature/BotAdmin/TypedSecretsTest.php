<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Models\TelegramSession;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Support\FakeRikhtam;
use Tests\Support\WholeDatabase;

/**
 * A secret typed at any question of the management that asks for one — a token, a password, a gateway's key —: its message
 * is taken out of the chat, and it is written nowhere as it is: not back to the chat, on the card, after a save the shop
 * refuses or in the report group, not in what the chat keeps, not in a row, not in the log. A picture sent in its place
 * is no secret, and is asked again.
 */
final class TypedSecretsTest extends BotTestCase
{
    use WholeDatabase;

    /** The message a secret is typed in. */
    private const TYPED = 640;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->configFile([
            'APP_NAME' => 'AmoBot',
            'APP_URL' => 'https://shop.example',
            'APP_KEY' => 'base64:x',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'amobot',
            'DB_USERNAME' => 'root',
            'DB_PASSWORD' => 'old pass',
            'TELEGRAM_BOT_TOKEN' => '',
            'LOG_LEVEL' => 'debug',
        ]);
        $this->probedDatabase('mysql');
        $this->owner();
    }

    /**
     * Each question that asks a secret: the taps to it, the secret typed, and the tap that sends it on ('' where the answer
     * is sent at once).
     *
     * @return iterable<string, array{0: list<string>, 1: string, 2: string}>
     */
    public static function secrets(): iterable
    {
        yield 'the main bot\'s token' => [[Nav::to('ppt', 'e', 'token')], '123456789:AAF' . 'yyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy', Nav::to('ppt', 'test')];
        yield 'its webhook secret' => [[Nav::to('ppt', 'e', 'webhook_secret')], 'webhook_SECRET-0123456789', ''];
        yield 'the cron address\'s token' => [[Nav::to('ppv', 'e', 'cron_token')], 'cron-SECRET-0123456789', Nav::to('ppv', 'save')];
        yield 'the database\'s password' => [[Nav::to('ppd', 'e', 'password')], 'db-SECRET-0123456789', Nav::to('ppd', 'test')];
        yield 'the mail server\'s password' => [[Nav::to('ppm', 'dv', 'smtp'), Nav::to('ppm', 'e', 'password')], 'smtp-SECRET-0123456789', Nav::to('ppm', 'save')];
        yield 'the SMS provider\'s key' => [[Nav::to('ppn', 'dv', 'ippanel'), Nav::to('ppn', 'e', 'api_key')], 'sms-SECRET-0123456789', Nav::to('ppn', 'save')];
        yield 'the old bot\'s database password' => [[Nav::to('ppid', 'e', 'password')], 'old-SECRET-0123456789', Nav::to('ppid', 'save')];
        yield 'the site\'s Telegram client secret' => [[Nav::to('wst', 'f', 'telegram_client_secret')], 'client-SECRET-0123456789', ''];
        yield 'the captcha\'s secret key' => [[Nav::to('wsk', 'dv', 'turnstile'), Nav::to('wsk', 'e', 'secret_key')], '0x4SECRET0123456789', Nav::to('wsk', 'save')];
        yield 'a gateway\'s key' => [[Nav::to('pmf', 'new', 'nowpayments'), Nav::to('pmf', 'e', 'api_key')], 'NOW-SECRET-0123456789', Nav::to('pmf', 'save')];
        yield 'a panel\'s token' => [[Nav::to('svf', 'new', '3x-ui'), Nav::to('svf', 'e', 'api_token')], 'panel-SECRET-0123456789', Nav::to('svf', 'save')];
        yield 'Rikhtam\'s key, refused' => [[Nav::to('pmd', 'rk')], 'rk_SECRET0123456789', ''];
        yield 'Rikhtam\'s key, taken' => [[Nav::to('pmd', 'rk')], FakeRikhtam::KEY, Nav::to('pmd', 'rh')];
    }

    /** @param list<string> $taps */
    #[DataProvider('secrets')]
    public function testASecretIsTakenOutOfTheChatAndWrittenNowhereAsItIs(array $taps, string $secret, string $then): void
    {
        $logs = $this->logs();
        $this->rikhtam();
        foreach ($taps as $tap) {
            $this->tapAs($tap);
        }
        self::assertStringContainsString('✍️', $this->lastSaid(), 'the secret asked');

        $this->send($this->message(null, ['photo' => [['file_id' => 'photo-1']]], self::OWNER));
        self::assertStringContainsString('⚠️ پاسخ را به صورت متن بفرستید.', $this->lastSaid(), 'a picture is no secret');
        self::assertStringContainsString('✍️', $this->lastSaid());

        $this->telegram()->reset();
        $this->send($this->message($secret, ['message_id' => self::TYPED], self::OWNER));
        self::assertContains((string) self::TYPED, $this->deleted(), 'its message taken out of the chat');
        self::assertStringNotContainsString(Words::SECRET_STAYS, implode("\n", $this->said()));
        $this->assertNowhere($secret, 'once typed');
        if ($then !== '') {
            $this->tapAs($then);
            $this->assertNowhere($secret, 'once sent on');
        }
        foreach ($logs->getRecords() as $record) {
            self::assertStringNotContainsString($secret, self::line($record), 'the log');
        }
    }

    /** Whatever in the management asks a secret is one of the four that the cases above go through. */
    public function testEveryPlaceThatAsksASecretIsTriedAbove(): void
    {
        $asking = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app/Modules/Telegram/Admin', \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if (str_contains((string) file_get_contents($file->getPathname()), '->secret(')) {
                $asking[] = $file->getBasename('.php') . ' in ' . basename($file->getPath());
            }
        }

        self::assertEqualsCanonicalizing(['FormScreen in Forms', 'DepositSettingsScreen in Payments', 'DraftScreen in Forms', 'SettingsScreen in Settings'], $asking, 'a new place that asks a secret: give it a case in secrets(), then name it here');
    }

    /** Neither in anything the bot sent since the last update, nor in a row of any table, the chat's own among them. */
    private function assertNowhere(string $secret, string $when): void
    {
        self::assertStringNotContainsString($secret, (string) json_encode(array_column($this->telegram()->history, 'params'), JSON_UNESCAPED_SLASHES), "{$when}: a message of the bot's");
        self::assertNotNull(TelegramSession::query()->where('chat_id', self::OWNER)->first(), 'the chat is kept');
        foreach ($this->everyRow() as $table => $rows) {
            self::assertStringNotContainsString($secret, $rows, "{$when}: a row of {$table}");
        }
    }

    /** @return list<string> The messages the bot deleted since the last send() */
    private function deleted(): array
    {
        return array_values(array_map(static fn(array $call): string => (string) ($call['params']['message_id'] ?? ''), array_filter($this->telegram()->history, static fn(array $call): bool => $call['method'] === 'deleteMessage')));
    }

    /** A log record as a line of the log says it, an exception's own words and those before it among them. */
    private static function line(LogRecord $record): string
    {
        $words = [$record->message, (string) json_encode($record->context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)];
        for ($e = $record->context['exception'] ?? null; $e instanceof \Throwable; $e = $e->getPrevious()) {
            $words[] = $e->getMessage();
        }

        return implode("\n", $words);
    }
}
