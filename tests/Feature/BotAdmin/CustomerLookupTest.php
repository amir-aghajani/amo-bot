<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerLookup;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Users\Enums\UserRole;
use Tests\BotTestCase;

/**
 * A customer named to the bot's management — «#number», a Telegram id, a @username — is the one so named, never one whose
 * number, id or name only holds what was typed: those are offered, to be picked. What the screens say of each is theirs.
 */
final class CustomerLookupTest extends BotTestCase
{
    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $manager = $this->owner(UserRole::Admin);
        $seat = $this->service(AdminSeats::class)->of($manager) ?? self::fail('No seat.');
        $context = new Context($this->tap(Nav::to('ba'), chat: self::OWNER), $this->service(BotApi::class), $manager, $this->service(SessionStore::class)->load(self::OWNER));
        $this->admin = new Admin($context, $seat, $this->service(PanelBridge::class)->for($seat), $this->service(Screens::class));
    }

    public function testTheOneNamedExactlyIsFoundAmongThoseWhoOnlyHoldIt(): void
    {
        $ali = $this->customer(['telegram_id' => 5001, 'username' => 'ali']);
        // Newer, and found by a part of the same search: its first rows.
        $this->customer(['telegram_id' => 15001, 'username' => 'ali_reza']);
        $this->customer(['telegram_id' => 50012, 'username' => 'the_ali']);

        foreach (['@ali', '@ALI', 'ali', '5001', '۵۰۰۱', "#{$ali->id}", "\u{200E}#{$ali->id}"] as $typed) {
            self::assertSame([$ali->id], self::ids($this->find($typed)), $typed);
        }
    }

    public function testANumberTypedBareIsACustomersNumberOrTelegramIdAndBothAreOffered(): void
    {
        $numbered = $this->customer(['telegram_id' => 5001]);
        $telegram = $this->customer(['telegram_id' => $numbered->id]);

        $found = $this->find((string) $numbered->id);
        self::assertTrue($found->isSeveral());
        self::assertEqualsCanonicalizing([$numbered->id, $telegram->id], self::ids($found));
        self::assertSame([$numbered->id], self::ids($this->find("#{$numbered->id}")), 'with «#» the number alone');
        self::assertSame([$telegram->id], self::ids(CustomerLookup::byTelegram($this->admin, $numbered->id)), 'a forwarded message\'s sender: the Telegram id alone');
    }

    public function testOnePastTheSearchsFirstPageIsStillFound(): void
    {
        $sara = $this->customer(['telegram_id' => 5001, 'username' => 'sara']);
        for ($n = 0; $n < 60; $n++) {
            $this->customer(['telegram_id' => 8000 + $n, 'username' => "sara_{$n}"]);
        }

        self::assertSame([$sara->id], self::ids($this->find('@sara')));
        $parts = $this->find('sara_');
        self::assertSame([60, true, true, 10], [$parts->total, $parts->isSeveral(), $parts->isCut(), count($parts->shown())], 'nobody named so: those who hold it, ten of them shown');
    }

    public function testNobodyIsFoundForWhatNamesNobody(): void
    {
        $this->customer(['telegram_id' => 5001, 'username' => 'ali']);

        self::assertSame([], $this->find('@nobody')->matches);
        self::assertSame([], $this->find('#999999')->matches);
        self::assertSame([], CustomerLookup::byTelegram($this->admin, 500)->matches, 'an id that begins like another\'s is not theirs');
        self::assertFalse($this->find('@nobody')->isSeveral());
    }

    private function find(string $typed): CustomerLookup
    {
        return CustomerLookup::find($this->admin, CustomerLookup::term(new Answer($this->message($typed, chat: self::OWNER), $this->service(BotApi::class))));
    }

    /** @return list<mixed> */
    private static function ids(CustomerLookup $found): array
    {
        return array_column($found->matches, 'id');
    }
}
