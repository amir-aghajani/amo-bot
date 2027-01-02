<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Config\ConfigFile;
use App\Core\Support\Files;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\RefundTerms;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Services\Websites;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Support\WholeDatabase;

/**
 * The management's buttons that cannot be taken back, pressed by who may not: their callback data sent whole, as a client
 * that is no Telegram app — or a window from before the role went — sends it, not merely left off their screens. A customer,
 * a banned admin, an agent and an agent's own admin press the owner's; one of the main bot's admins, with the owner's seat,
 * presses what is the owner's themselves alone. Nothing of the shop moves: no row, no line of config.php, no call to a panel.
 */
final class DangerousButtonsTest extends BotTestCase
{
    use WholeDatabase;

    private const ADMIN = 7100;

    private const AGENTS_ADMIN = 7200;

    /** The lines of config.php the owner alone changes, in the groups an admin may save. */
    private const OWNERS = [
        'APP_URL' => 'https://shop.example',
        'TELEGRAM_BOT_TOKEN' => '123456789:AAF' . 'yyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy',
        'TELEGRAM_BOT_USERNAME' => 'amo_shop_bot',
        'TELEGRAM_API_URL' => 'https://botapi.example',
        'TELEGRAM_WEBHOOK_SECRET' => 'owners_secret-0123456789',
        'SESSION_LIFETIME' => 120,
        'SESSION_SECURE_COOKIE' => false,
    ];

    private ConfigFile $file;

    private Bot $agents;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->file = $this->configFile([
            'APP_NAME' => 'AmoBot',
            'APP_KEY' => 'base64:x',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_DATABASE' => 'amobot',
            'DB_USERNAME' => 'root',
            'LOG_LEVEL' => 'info',
        ] + self::OWNERS);
        $this->probedDatabase('mysql');
        $this->owner();
        $this->fakePanel();
        $this->server = $this->fakeServer('هلند');
        $this->agents = $this->agentBot();
        CurrentBot::run($this->agents, fn(): User => $this->customer(['telegram_id' => self::AGENTS_ADMIN, 'role' => UserRole::Admin]));
        $this->customer(['telegram_id' => self::ADMIN, 'role' => UserRole::Admin]);
        $this->customer(['telegram_id' => 7300, 'role' => UserRole::Admin, 'status' => UserStatus::Banned]);
        $this->customer();
    }

    /** @return iterable<string, array{0: int, 1: bool}> The Telegram account, and whether they write to the agent's bot */
    public static function strangers(): iterable
    {
        yield 'a customer' => [self::CHAT, false];
        yield 'an admin banned since' => [7300, false];
        yield 'an agent, in their own bot' => [self::AGENT_TELEGRAM_ID, true];
        yield 'an admin of the agent\'s bot' => [self::AGENTS_ADMIN, true];
        yield 'the main bot\'s owner, in the agent\'s bot' => [self::OWNER, true];
        yield 'an agent, in the main bot' => [self::AGENT_TELEGRAM_ID, false];
    }

    #[DataProvider('strangers')]
    public function testTheOwnersButtonsDoNothingForWhoeverIsNotTheOwner(int $chat, bool $inTheAgentsBot): void
    {
        // Their own row and when they were last seen are written by any update of theirs: one first.
        $this->pressed(Nav::to('h'), $chat, $inTheAgentsBot);
        $before = $this->shop();
        foreach ($this->ownersButtons() as $press) {
            $this->pressed($press, $chat, $inTheAgentsBot);
            $this->assertNothingMoved($before, $press);
            // Someone with a seat of their own is shown their home; anyone else what an unknown button gets.
            $seated = $inTheAgentsBot && $chat !== self::OWNER;
            self::assertSame($seated, str_contains($this->lastSaid(), Words::OLD_BUTTON), "{$press}: {$this->lastSaid()}");
        }
    }

    /** @return iterable<string, array{0: int}> Who has no seat in the main bot at all */
    public static function seatless(): iterable
    {
        yield 'a customer' => [self::CHAT];
        yield 'an admin banned since' => [7300];
        yield 'an agent, in the main bot' => [self::AGENT_TELEGRAM_ID];
        yield 'an admin of the agent\'s bot, in the main bot' => [self::AGENTS_ADMIN];
    }

    /** The shop's own buttons — money, services, keys, what it sells — pressed by someone with no seat, on their own rows too. */
    #[DataProvider('seatless')]
    public function testTheShopsButtonsDoNothingForSomeoneWithNoSeat(int $chat): void
    {
        $this->pressed(Nav::to('h'), $chat, false);
        $who = User::query()->where('telegram_id', $chat)->sole();
        $card = $this->cardMethod();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($who, '50000.00'), $card));
        $service = $this->mirrored($this->subscription($who, $this->plan([], $this->server), $this->server, 'theirs_1'));
        $key = $this->service(Websites::class)->current()->key;
        $before = $this->shop();
        foreach ($this->shopsButtons($who, $payment, $service, $card, $key) as $press) {
            $this->pressed($press, $chat, false);
            $this->assertNothingMoved($before, $press);
            self::assertNotContains('sendDocument', $this->calls(), $press);
            self::assertStringNotContainsString('✍️', $this->lastSaid(), "{$press} asked something");
            self::assertStringNotContainsString($key, implode("\n", $this->said()), $press);
        }
    }

    /**
     * What the main bot's admins are kept from, though they hold the owner's seat (Bot-Management, «What an admin may not
     * do»): who the owner is, the update taken back, the database, how email and SMS go.
     */
    public function testWhatIsTheOwnersThemselvesAloneDoesNothingForTheMainBotsAdmins(): void
    {
        // Theirs to open: the update's screen keeps what it read of the releases.
        $this->pressed(Nav::to('ppu'), self::ADMIN, false);
        $before = $this->shop();
        foreach (self::ownersAlone() as $press) {
            $this->pressed($press, self::ADMIN, false);
            self::assertStringNotContainsString('✍️', $this->lastSaid(), "{$press} asked something");
            $this->assertNothingMoved($before, $press);
        }
        // The groups that hold such a field are theirs to save: none of the presses above left it in the draft.
        foreach (['ppt', 'ppa', 'ppv'] as $group) {
            $this->pressed(Nav::to($group, 'save'), self::ADMIN, false);
        }
        foreach (self::OWNERS as $line => $value) {
            self::assertSame($value, $this->file->get($line), $line);
        }
        self::assertTrue($this->service(OwnerLinks::class)->isOwner(self::OWNER), 'the owner is who they were');

        // The seat itself is no obstacle: what is not the owner's alone is done for them.
        $this->pressed(Nav::to('svv', 'gone', $this->server->id), self::ADMIN, false);
        self::assertNull(Server::query()->find($this->server->id));
    }

    /**
     * Every button pressed above is one the management has: a screen it knows, an action that screen's own code names. One
     * renamed since does nothing for anybody, and the tests above would say so of it for ever.
     */
    public function testEachOfTheseButtonsIsStillOneTheManagementHas(): void
    {
        $who = User::query()->where('telegram_id', self::CHAT)->sole();
        $card = $this->cardMethod();
        $payment = $this->cardPayment($this->topUpOrder($who, '50000.00'), $card);
        $service = $this->subscription($who, $this->plan([], $this->server), $this->server, 'theirs_1');
        $screens = $this->service(Screens::class);

        $gone = [];
        foreach ([...$this->ownersButtons(), ...$this->shopsButtons($who, $payment, $service, $card, 'key'), ...self::ownersAlone()] as $press) {
            $route = Nav::parse($press) ?? self::fail("{$press} is no button of the management's");
            $screen = $screens->get($route['screen']) ?? self::fail("{$press}: no screen «{$route['screen']}» any more; press what does its work now");
            // The screen's own code, its parents', and what beside it the screen hands some of its actions to.
            $code = '';
            for ($class = new \ReflectionClass($screen); $class !== false; $class = $class->getParentClass()) {
                $code .= file_get_contents((string) $class->getFileName());
            }
            foreach (Files::in(dirname((string) (new \ReflectionClass($screen))->getFileName())) as $beside) {
                if (str_contains($code, basename($beside, '.php') . '::ACTIONS')) {
                    $code .= file_get_contents($beside);
                }
            }
            if (!str_contains($code, "'{$route['action']}'")) {
                $gone[] = $press;
            }
        }
        self::assertSame([], $gone, 'their screens name no such action any more: press what does its work now');
    }

    /** `$press` from `$chat`, a person's time apart, from the window the chat has open. */
    private function pressed(string $press, int $chat, bool $inTheAgentsBot): void
    {
        // Never a flood (ReceivedUpdates), and the clock left alone: a row's times would move with it.
        $this->db()->table('telegram_updates')->delete();
        $update = $this->tap($press, chat: $chat);
        $inTheAgentsBot ? $this->sendTo($this->agents, $update) : $this->send($update);
    }

    /** @return array{array<string, mixed>, array<string, string>} Everything a wrong press could move: config.php, and every table but the chats' own */
    private function shop(): array
    {
        return [$this->file->all(), $this->everyRow('telegram_sessions', 'telegram_updates')];
    }

    /** @param array{array<string, mixed>, array<string, string>} $before shop() */
    private function assertNothingMoved(array $before, string $press): void
    {
        self::assertSame($before[0], $this->file->all(), "{$press}: config.php");
        $this->assertNothingWritten($before[1], $press);
    }

    /**
     * The owner's buttons, but «Who the owner is»'s drop: what an agent, an admin of theirs and a stranger must not press.
     *
     * @return list<string>
     */
    private function ownersButtons(): array
    {
        $agent = $this->agents->user_id;

        return [
            // The servers.
            Nav::to('svv', 'gone', $this->server->id), Nav::to('svf', 'new', '3x-ui'), Nav::to('svf', 'save'), Nav::to('svm', 'forgot', $this->server->id), Nav::to('svgn', 'save'), Nav::to('svmn', 'start'),
            Nav::to('svc', 'sale', $this->server->id, 1), Nav::to('svc', 'renew', $this->server->id, 1), Nav::to('svc', 'thawed', $this->server->id), Nav::to('svcf', 'save'),
            // The program's own files and what runs it.
            Nav::to('ppu', 'go', '99.0.0'), Nav::to('ppu', 'step'), Nav::to('ppu', 'cancel'), Nav::to('ppu', 'rollback'), Nav::to('ppj', 'defaults'), Nav::to('ppjt', 'df', 0, 0), Nav::to('ppw', 'onn'), Nav::to('ppw', 'offf'),
            Nav::to('ppa', 'save'), Nav::to('ppt', 'save'), Nav::to('ppt', 'g', 'webhook_secret'), Nav::to('ppd', 'save'), Nav::to('ppd', 'test'), Nav::to('ppm', 'save'), Nav::to('ppn', 'save'), Nav::to('ppv', 'cron'),
            // Another bot's data.
            Nav::to('ppi', 'go', 1), Nav::to('ppi', 'cancelled', 1), Nav::to('ppio', 'gone', 1), Nav::to('ppid', 'save'),
            // The agents, the gift to every shop, the rates.
            Nav::to('age', 'edit', $agent), Nav::to('age', 'save'), Nav::to('agv', 'susn', $agent), Nav::to('agv', 'revn', $agent), Nav::to('agt', 'nn'), Nav::to('mgn', 'go'), Nav::to('fxc', 'on', 'USDT', 1),
            // Who the owner is, and another shop's management.
            Nav::to('ol', 'link'), Nav::to('ol', 'dropped', self::OWNER), Nav::to('shop', 'pick', Bot::MAIN),
        ];
    }

    /**
     * The shop's own buttons that move money, services, keys or what it sells, on `$who`'s rows.
     *
     * @return list<string>
     */
    private function shopsButtons(User $who, Payment $payment, Subscription $service, PaymentMethod $card, string $key): array
    {
        return [
            Nav::to('pyv', 'ok', $payment->id, 'r'), Nav::to('pyv', 'okn', $payment->id), Nav::to('pyv', 'nog', $payment->id), Nav::to('pyv', 'cxg', $payment->id, $payment->status->value), Nav::to('pyv', 'rfg', $payment->id, RefundTerms::now($payment)),Nav::to('pyx', 'aln', now()->getTimestamp()),
            Nav::to('usw', 'add', $who->id), Nav::to('usw', 'do', $who->id), Nav::to('usv', 'disc', $who->id), Nav::to('usv', 'rs', $who->id, 'admin'), Nav::to('usv', 'bs', $who->id, 0), Nav::to('uso', 'new', $who->id), Nav::to('uso', 'make', $who->id),
            Nav::to('sbe', 'd', $service->id, 7), Nav::to('sbe', 'go', $service->id), Nav::to('sbv', 'deg', $service->id, 0, '-'), Nav::to('sbv', 'dek', $service->id, 0, '-'),Nav::to('sbv', 'trg', $service->id, self::OWNER),
            Nav::to('pmv', 'gone', $card->id), Nav::to('pmv', 'on', $card->id, 0), Nav::to('pmd', 'on', 1), Nav::to('pmd', 'rxy'),
            Nav::to('wsc', 'rekey', self::mark($key)), Nav::to('wsc', 'e', 'enabled', 1), Nav::to('wss', 'e', 'staff_enabled', 1), Nav::to('mag', 'gone'), Nav::to('map', 'pick', $who->id),
            Nav::to('ppb', 'dl'), Nav::to('ppb', 'auto', 0), Nav::to('ppbr', 'go', self::mark('')), Nav::to('bsg', 'e', 'enabled', 0, 'y'), Nav::to('sw', 't', 'enabled', 0, 'y'), Nav::to('gcf', 'save'), Nav::to('ba', 'add'),
        ];
    }

    /** @return list<string> What is the owner's themselves alone, though the main bot's admins hold the owner's seat */
    private static function ownersAlone(): array
    {
        return [
            Nav::to('ol', 'link'), Nav::to('ol', 'drop', self::OWNER), Nav::to('ol', 'dropped', self::OWNER),
            Nav::to('ppu', 'back'), Nav::to('ppu', 'rollback'), Nav::to('ppu', 'rollback', self::mark('')),
            Nav::to('ppd', 'e', 'host'), Nav::to('ppd', 'dv', 'mysql'), Nav::to('ppd', 'test'), Nav::to('ppd', 'save'),
            Nav::to('ppm', 'dv', 'smtp'), Nav::to('ppm', 'mt'), Nav::to('ppm', 'save'),
            Nav::to('ppn', 'dv', 'ippanel'), Nav::to('ppn', 'st'), Nav::to('ppn', 'save'),
            Nav::to('ppt', 'e', 'token'), Nav::to('ppt', 'x', 'token'), Nav::to('ppt', 'g', 'webhook_secret'), Nav::to('ppt', 'x', 'webhook_secret'), Nav::to('ppt', 'df', 'api_url'),
            Nav::to('ppa', 'e', 'url'), Nav::to('ppa', 'x', 'url'),
            Nav::to('ppv', 'e', 'session_secure_cookie', 1), Nav::to('ppv', 'c', 'session_lifetime', 0),
        ];
    }
}
