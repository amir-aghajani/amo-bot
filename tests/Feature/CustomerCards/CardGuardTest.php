<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerCards;

use App\Core\Support\Files;
use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Reports\Customers\CustomerAccount;
use App\Modules\Telegram\Reports\Customers\CustomerCards;
use App\Modules\Telegram\Reports\Customers\CustomerDiscount;
use App\Modules\Telegram\Reports\Customers\CustomerHistory;
use App\Modules\Telegram\Reports\Customers\CustomerMessage;
use App\Modules\Telegram\Reports\Customers\CustomerOrder;
use App\Modules\Telegram\Reports\Customers\CustomerPaymentMethods;
use App\Modules\Telegram\Reports\Customers\CustomerServices;
use App\Modules\Telegram\Reports\Customers\CustomerWallet;
use App\Modules\Telegram\Reports\GroupButtons;
use App\Modules\Telegram\Reports\UserManagement;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\Support\WholeDatabase;

/**
 * Every button of a customer's card, pressed where or by whom it is nobody's to press: a group member who manages
 * nothing, an admin banned since, an admin of another shop, in a group that is not the shop's, about a customer deleted or
 * merged into another account since, or about another shop's customer. Each is answered and changes nothing — and a
 * button a later version adds fails here until it is in the list.
 */
final class CardGuardTest extends CustomerCardTestCase
{
    use WholeDatabase;

    /** The card's front and its sections, whose constants of up to three letters are their buttons' actions. */
    private const SECTIONS = [UserManagement::class, CustomerServices::class, CustomerWallet::class, CustomerOrder::class, CustomerDiscount::class, CustomerHistory::class, CustomerAccount::class, CustomerPaymentMethods::class, CustomerMessage::class];

    /** Constants of a section that are no button: «✔️ بله» as `up:`'s last argument. */
    private const NO_BUTTON = ['up:y'];

    /** The tables a press may write to all the same: the updates the bot took, and the number a panel follows. */
    private const MOVES = ['telegram_updates', 'change_versions'];

    private const OTHER_GROUP = -1009876543210;

    private User $ali;

    /** @var list<string> Every button of Ali's card, as it is drawn */
    private array $buttons;

    protected function setUp(): void
    {
        parent::setUp();

        $server = $this->sellingServer();
        $plan = $this->plan([], $server);
        $method = $this->cardMethod();
        $group = $this->customerGroup('VIP');
        $this->ali = $this->customer(['telegram_id' => 7070, 'username' => 'ali', 'email' => 'ali@example.com']);
        $this->ali->forceFill(['password_hash' => password_hash('secret-1234', PASSWORD_BCRYPT, ['cost' => 4])])->save();
        $this->twoFactorOn($this->website(), $this->ali);
        $this->customerSession($this->ali);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $server, 'ali_1'));
        $this->buttons = $this->buttonsOf($this->ali->id, $service->id, "{$plan->id}:{$server->id}", $method->id, $group->id);
    }

    public function testTheListHoldsEveryButtonOfTheCard(): void
    {
        $sections = [UserManagement::class];
        foreach (Files::in(dirname(__DIR__, 3) . '/app/Modules/Telegram/Reports/Customers') as $file) {
            $class = 'App\\Modules\\Telegram\\Reports\\Customers\\' . basename($file, '.php');
            if (defined("{$class}::PREFIX")) {
                $sections[] = $class;
            }
        }
        self::assertEqualsCanonicalizing($sections, self::SECTIONS, 'a section of the card with no buttons here: add it to SECTIONS, and its buttons to buttonsOf()');

        $actions = [];
        foreach (self::SECTIONS as $section) {
            foreach ((new \ReflectionClass($section))->getConstants() as $value) {
                if (is_string($value) && preg_match('/^[a-z]{1,3}\z/', $value) === 1) {
                    $actions[] = $section::PREFIX . $value;
                }
            }
        }

        $listed = array_map(static fn(string $data): string => implode(':', array_slice(explode(':', $data), 0, 2)), $this->buttons);
        self::assertEqualsCanonicalizing(array_values(array_diff(array_unique($actions), self::NO_BUTTON)), array_values(array_unique($listed)), 'a button of the card not pressed here: add it to buttonsOf(), or say in NO_BUTTON why it is none');
    }

    public function testNobodyButTheShopsOwnAdminsPressesAny(): void
    {
        $this->customer(['telegram_id' => self::GROUP_MEMBER, 'username' => 'member']);
        $this->admin(['telegram_id' => 9191, 'username' => 'banned', 'status' => UserStatus::Banned]);
        CurrentBot::run($this->agentBot(), fn(): User => $this->admin(['telegram_id' => 9292, 'username' => 'theirs']));

        foreach (['a member' => self::GROUP_MEMBER, 'an admin banned since' => 9191, 'an admin of another shop' => 9292, "another shop's agent" => self::AGENT_TELEGRAM_ID, 'a stranger' => 9393] as $who => $from) {
            $this->assertNothingDone(fn(string $data): Update => $this->press($data, $from), ['answerCallbackQuery'], GroupButtons::onlyAdmins(CustomerCards::MAY), $who);
        }
    }

    public function testNoneIsPressedInAGroupThatIsNotTheShops(): void
    {
        $elsewhere = function (string $data): Update {
            $raw = $this->press($data)->raw;
            $raw['callback_query']['message']['chat']['id'] = self::OTHER_GROUP;

            return new Update($raw);
        };

        $this->assertNothingDone($elsewhere, ['answerCallbackQuery'], GroupButtons::FORMER_GROUP, 'another group');
    }

    public function testOnTheCardOfACustomerDeletedSinceEachOnlySaysSo(): void
    {
        $this->ali->delete();

        $this->assertNothingDone(fn(string $data): Update => $this->press($data), ['editMessageReplyMarkup', 'answerCallbackQuery'], CustomerCards::GONE, 'deleted');
    }

    /** A card drawn for an account that went into another is not the other's: the admin opens the one that stayed anew. */
    public function testOnTheCardOfACustomerMergedSinceEachOnlySaysSo(): void
    {
        $web = $this->webCustomer(['email' => null, 'password_hash' => null, 'google_sub' => 'ali-google']);
        $web->forceFill(['created_at' => now()->subYear()])->save();
        $stayed = $this->service(AccountMerger::class)->merge($web, $this->ali->refresh(), AccountMerger::BY_CUSTOMER);
        self::assertSame($web->id, $stayed->id);

        $this->assertNothingDone(fn(string $data): Update => $this->press($data), ['editMessageReplyMarkup', 'answerCallbackQuery'], CustomerCards::GONE, 'merged');
    }

    public function testAnotherShopsCustomerIsNobodyHere(): void
    {
        $theirs = CurrentBot::run($this->agentBot(), fn(): User => $this->customer(['telegram_id' => 8080]));

        $this->assertNothingDone(
            fn(string $data): Update => $this->press((string) preg_replace("/^(\w+:\w+):{$this->ali->id}\b/", "$1:{$theirs->id}", $data)),
            ['editMessageReplyMarkup', 'answerCallbackQuery'],
            CustomerCards::GONE,
            "another shop's",
        );
    }

    /**
     * Each button pressed as `$press` makes the press of it: answered with these calls and `$word`, every row of the
     * database as it was, no panel asked for anything.
     *
     * @param \Closure(string): Update $press
     * @param list<string> $calls
     */
    private function assertNothingDone(\Closure $press, array $calls, ?string $word, string $why): void
    {
        $before = $this->everyRow(...self::MOVES);
        foreach ($this->buttons as $data) {
            // A person's pace: a chat that presses them all in one second is a flood.
            Carbon::setTestNow(now()->addSeconds(5));
            $this->send($press($data));

            self::assertSame([$calls, $word], [$this->calls(), $this->popup()], "{$why}: {$data}");
        }
        $this->assertNothingWritten($before, $why);
        self::assertSame([[], [], [], []], [FakeProvider::$created, FakeProvider::$updated, FakeProvider::$enabled, FakeProvider::$deleted], $why);
    }

    /** @return list<string> */
    private function buttonsOf(int $id, int $service, string $sold, int $method, int $group): array
    {
        return [
            "um:n:{$id}", "um:o:{$id}", "um:r:{$id}", "um:rs:{$id}:admin", "um:b:{$id}", "um:bs:{$id}:banned", "um:g:{$id}", "um:gs:{$id}:{$group}:1", "um:ps:{$id}:1",
            "us:o:{$id}", "us:v:{$id}:{$service}", "us:s:{$id}:{$service}", "us:x:{$id}:{$service}", "us:xa:{$id}:{$service}:7:0", "us:xs:{$id}:{$service}:7:0:abc123", "us:xt:{$id}:{$service}",
            "us:d:{$id}:{$service}", "us:ds:{$id}:{$service}", "us:e:{$id}:{$service}", "us:r:{$id}:{$service}", "us:rs:{$id}:{$service}", "us:rg:{$id}:{$service}:1000:0123456789", "us:rt:{$id}:{$service}",
            "uw:o:{$id}", "uw:c:{$id}", "uw:d:{$id}", "uw:y:{$id}:abc123", "uw:n:{$id}:abc123",
            "uo:o:{$id}", "uo:s:{$id}:" . strtok($sold, ':'), "uo:p:{$id}:{$sold}", "uo:a:{$id}:{$sold}:3", "uo:c:{$id}:{$sold}:1:0", "uo:y:{$id}:{$sold}:1:0:abc123",
            "ud:o:{$id}", "ud:s:{$id}:50", "ud:a:{$id}",
            "uh:o:{$id}", "uh:p:{$id}", "uh:t:{$id}", "uh:r:{$id}",
            "ua:o:{$id}", "ua:t:{$id}", "ua:tf:{$id}", "ua:s:{$id}", "ua:so:{$id}",
            "up:o:{$id}", "up:m:{$id}:{$method}", "up:a:{$id}:{$method}:n", "up:r:{$id}:{$method}:a", "up:b:{$id}:{$method}", "up:bn:{$id}:{$method}", "up:bs:{$id}:{$method}",
            "ux:a:{$id}",
        ];
    }
}
