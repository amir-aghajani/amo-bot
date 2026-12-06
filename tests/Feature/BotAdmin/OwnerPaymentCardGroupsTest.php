<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Telegram\Admin\Sections\Owner\Payments\PaymentCardFormScreen;
use App\Modules\Telegram\Admin\Sections\Owner\Payments\PaymentWords;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Users\Models\CustomerGroup;
use Tests\BotTestCase;

/**
 * A card-to-card card shown only to some customer groups, in the bot's management: who a card is shown to on its page
 * and its row, «👫 گروه‌ها» ticking the shop's groups at a tap — saved with the method's other cards through the panel's
 * route, the last group of a card on asked first, «همه» unticking them all —, where groups are made when the shop has
 * none, the method warned when every card on is limited to groups or every card on for everyone is full today, a card's
 * groups kept by every other change of the method's cards, a group deleted while the picker is open said over it, a new
 * card made off while the shop has groups (its groups opened at once; kept off when they are deleted before it is made),
 * and a card's row whole within a button.
 */
final class OwnerPaymentCardGroupsTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testACardsGroupsAreTickedAtATapAndEveryoneClearsThem(): void
    {
        $method = $this->cardMethod();
        $card = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $vip = $this->customerGroup('VIP', [$this->customer()]);
        $gold = $this->customerGroup('طلایی');

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcv', 'show', $card->id), chat: self::OWNER));
        self::assertStringContainsString('نمایش به: <b>همه</b>', $this->said()[0]);
        self::assertContains(Nav::to('pmcg', 'show', $card->id), $this->window(), 'its groups from its page');

        $this->send($this->tap(Nav::to('pmcg', 'show', $card->id), chat: self::OWNER));
        self::assertContains('✅ همه', $this->labels(), 'no group: everyone');
        self::assertContains('◻️ VIP · ۱ نفر', $this->labels());
        self::assertStringContainsString(PaymentWords::FOR_GROUPS, $this->said()[0], 'the rule, under the switches');
        self::assertContains(Nav::to('pmcg', 'tg', $card->id, $vip->id, 1), $this->window(), 'the switch carries what it sets');

        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $vip->id, 1), chat: self::OWNER));
        self::assertSame([$vip->id], $this->groupsOf($card), 'saved through the method\'s PUT, its group_ids');
        self::assertSame('✅ «VIP» اضافه شد', $this->popup());
        self::assertContains('✅ VIP · ۱ نفر', $this->labels());
        self::assertContains('همه', $this->labels(), '«همه» no longer picked');
        self::assertStringContainsString('فقط مشتری‌های گروه «VIP» این کارت را می‌بینند.', $this->said()[0]);

        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $vip->id, 1), chat: self::OWNER));
        self::assertSame([$vip->id], $this->groupsOf($card), 'a second tap of a stale button ticks it the same');
        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $gold->id, 1), chat: self::OWNER));
        self::assertSame([$vip->id, $gold->id], $this->groupsOf($card));

        $this->send($this->tap(Nav::to('pmcv', 'show', $card->id), chat: self::OWNER));
        self::assertStringContainsString('نمایش به: <b>VIP، طلایی</b>', $this->said()[0]);
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        self::assertStringContainsString('⚠️ همه کارت‌های فعال فقط برای گروه‌اند', $this->said()[0], 'every card on limited to groups: warned');
        self::assertContains(Nav::to('pmcv', 'show', $card->id), $this->window());
        self::assertNotEmpty(array_filter($this->labels(), static fn(string $label): bool => str_contains($label, '👫 ۲ گروه')), 'its row says it is limited');
        $this->send($this->tap(Nav::to('pmv', 'show', $method->id), chat: self::OWNER));
        self::assertStringContainsString('⚠️ همه کارت‌های فعال فقط برای گروه‌اند', $this->said()[0], 'on the method too');
        self::assertStringContainsString('👫 VIP، طلایی', $this->said()[0], 'its card\'s line names them');
        $this->send($this->tap(Nav::to('pm'), chat: self::OWNER));
        self::assertContains('🟢 کارت به کارت (ملت) · ۱ کارت', $this->labels(), 'offered to some: not the chip of a method offered to nobody');

        $this->send($this->tap(Nav::to('pmcg', 'all', $card->id), chat: self::OWNER));
        self::assertSame([], $this->groupsOf($card), '«همه» sends no group');
        self::assertSame('✅ کارت به همه نشان داده می‌شود', $this->popup());
        self::assertContains('✅ همه', $this->labels());
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        self::assertStringNotContainsString('فقط برای گروه‌اند', $this->said()[0]);
    }

    public function testUntickingTheLastGroupOfACardOnIsAskedFirstAndAnotherCardForEveryoneLiftsTheWarning(): void
    {
        $method = $this->cardMethod();
        $card = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $vip = $this->customerGroup('VIP');
        $card->groups()->attach($vip->id);
        $other = $this->paymentCard($method);

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        self::assertStringNotContainsString('فقط برای گروه‌اند', $this->said()[0], 'a card for everyone is on');
        $this->send($this->tap(Nav::to('pmcv', 'on', $other->id, 0), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        self::assertStringContainsString('فقط برای گروه‌اند', $this->said()[0], 'it switched off: only the group\'s card is on');

        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $vip->id, 0), chat: self::OWNER));
        self::assertSame([$vip->id], $this->groupsOf($card), 'the last group of a card on: asked first, nothing saved');
        self::assertStringContainsString('کارت برای همه شود؟', $this->said()[0]);
        self::assertStringContainsString('«VIP» تنها گروه این کارت است', $this->said()[0]);
        self::assertContains(Nav::to('pmcg', 'tgy', $card->id, $vip->id), $this->window());
        self::assertContains(Nav::to('pmcg', 'show', $card->id), $this->window(), 'a way back to the groups');
        $this->send($this->tap(Nav::to('pmcg', 'show', $card->id), chat: self::OWNER));
        self::assertSame([$vip->id], $this->groupsOf($card), 'gone back: still the group\'s');
        self::assertContains('✅ VIP · ۰ نفر', $this->labels());

        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $vip->id, 0), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'tgy', $card->id, $vip->id), chat: self::OWNER));
        self::assertSame([], $this->groupsOf($card));
        self::assertSame('◻️ «VIP» برداشته شد؛ کارت به همه نشان داده می‌شود', $this->popup());
        self::assertContains('✅ همه', $this->labels());
        $this->send($this->tap(Nav::to('pmcg', 'tgy', $card->id, $vip->id), chat: self::OWNER));
        self::assertSame([], $this->groupsOf($card), 'a stale yes changes nothing');
    }

    public function testOnlyTheLastGroupOfACardOnIsAskedAndACardOffIsSaidToBeForEveryone(): void
    {
        $method = $this->cardMethod();
        $card = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $vip = $this->customerGroup('VIP');
        $gold = $this->customerGroup('طلایی');
        $card->groups()->attach([$vip->id, $gold->id]);

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $gold->id, 0), chat: self::OWNER));
        self::assertSame([$vip->id], $this->groupsOf($card), 'another group left: saved at once');
        self::assertSame('◻️ «طلایی» برداشته شد', $this->popup());

        $this->send($this->tap(Nav::to('pmcv', 'on', $card->id, 0), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $vip->id, 0), chat: self::OWNER));
        self::assertSame([], $this->groupsOf($card), 'a card off: unticked at once, shown to nobody yet');
        self::assertSame('◻️ «VIP» برداشته شد؛ کارت برای همه است', $this->popup(), 'for everyone, not shown to them');
        self::assertContains('▶️ فعال کردن برای همه', $this->labels());

        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $gold->id, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'all', $card->id), chat: self::OWNER));
        self::assertSame([], $this->groupsOf($card));
        self::assertSame('✅ کارت برای همه است', $this->popup(), '«همه» on a card off');

        $this->send($this->tap(Nav::to('pmcv', 'on', $card->id, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $gold->id, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'all', $card->id), chat: self::OWNER));
        self::assertSame([], $this->groupsOf($card), '«همه» on a card on: the deliberate way, not asked');
        self::assertSame('✅ کارت به همه نشان داده می‌شود', $this->popup());
    }

    public function testEveryCardForEveryoneFullWhileGroupsCardsAreOnWarnsTheMethod(): void
    {
        $method = $this->cardMethod();
        $everyone = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $everyone->forceFill(['daily_cap' => '100000'])->save();
        $limited = $this->paymentCard($method, ['daily_cap' => '100000']);
        $limited->groups()->attach($this->customerGroup('VIP')->id);
        $customer = $this->customer();
        $warning = 'سقف روزانه کارت‌های فعال بدون گروه پر شده؛ تا فردا به مشتری‌ای که در هیچ‌کدام از گروه‌های کارت‌ها نیست کارت به کارت پیشنهاد نمی‌شود.';

        $this->cardPayment($this->topUpOrder($customer, '100000'), $method, ['card_id' => $limited->id]);
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        self::assertStringNotContainsString('⚠️', $this->said()[0], 'only the group\'s card full: everyone still offered the other');

        $this->cardPayment($this->topUpOrder($customer, '100000'), $method, ['card_id' => $everyone->id, 'status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $limited->payments()->delete();
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        self::assertStringContainsString('⚠️ ' . $warning, $this->said()[0], 'on the cards');
        $this->send($this->tap(Nav::to('pmv', 'show', $method->id), chat: self::OWNER));
        self::assertStringContainsString('⚠️ ' . $warning, $this->said()[0], 'on the method');
        $this->send($this->tap(Nav::to('pm'), chat: self::OWNER));
        self::assertStringContainsString('⚠️ کارت به کارت (ملت): ' . $warning, $this->said()[0], 'on the methods\' list');
        self::assertContains('🟢 کارت به کارت (ملت) · ۲ کارت', $this->labels(), 'offered to some: its chip stays');

        $this->cardPayment($this->topUpOrder($customer, '100000'), $method, ['card_id' => $limited->id]);
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        self::assertStringContainsString('سقف روزانه کارت‌های فعال پر شده؛ تا فردا به مشتری پیشنهاد نمی‌شود.', $this->said()[0], 'every card full: offered to nobody, said so');
        self::assertStringNotContainsString($warning, $this->said()[0]);

        $method->forceFill(['enabled' => false])->save();
        $this->send($this->tap(Nav::to('pm'), chat: self::OWNER));
        self::assertStringNotContainsString('سقف روزانه', $this->said()[0], 'a method off: its chip says so');
    }

    public function testTheMethodsListWarnsWhenEveryCardOnIsForGroups(): void
    {
        $method = $this->cardMethod();
        PaymentCard::query()->where('payment_method_id', $method->id)->sole()->groups()->attach($this->customerGroup('VIP')->id);

        $this->send($this->tap(Nav::to('pm'), chat: self::OWNER));
        self::assertStringContainsString('⚠️ کارت به کارت (ملت): همه کارت‌های فعال فقط برای گروه‌اند', $this->said()[0]);
        self::assertContains('🟢 کارت به کارت (ملت) · ۱ کارت', $this->labels(), 'not the chip of a method offered to nobody');
    }

    public function testACardsGroupsSurviveEveryOtherChangeOfTheMethodsCards(): void
    {
        $method = $this->cardMethod();
        $limited = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $other = $this->paymentCard($method);
        $vip = $this->customerGroup('VIP');
        $gold = $this->customerGroup('طلایی');
        $limited->groups()->attach($vip->id);

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcv', 'on', $limited->id, 0), chat: self::OWNER));
        self::assertFalse($limited->refresh()->enabled);
        $this->send($this->tap(Nav::to('pmcv', 'down', $limited->id, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcn', 'edit', $limited->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcn', 'e', 1), chat: self::OWNER));
        $this->send($this->message('Reza', chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcn', 'save'), chat: self::OWNER));
        self::assertSame('Reza', $limited->refresh()->holder, 'edited by its form');
        $this->send($this->tap(Nav::to('pmcg', 'tg', $other->id, $gold->id, 1), chat: self::OWNER));
        self::assertSame([$gold->id], $this->groupsOf($other));

        self::assertSame([$vip->id], $this->groupsOf($limited), 'switched, moved, edited and another card\'s groups changed: still the group\'s alone');
    }

    public function testAShopWithoutGroupsIsToldWhereTheyAreMadeAndManyGoByPages(): void
    {
        $method = $this->cardMethod();
        $card = PaymentCard::query()->where('payment_method_id', $method->id)->sole();

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'show', $card->id), chat: self::OWNER));
        self::assertStringContainsString('هنوز گروهی نساخته‌اید', $this->said()[0]);
        self::assertContains(Nav::to('ug'), $this->window(), 'the way to the groups');
        self::assertNotContains(Nav::to('pmcg', 'all', $card->id), $this->window(), 'no empty picker');

        $groups = array_map(fn(int $n): CustomerGroup => $this->customerGroup('گروه ' . $n), range(1, 45));
        $this->send($this->tap(Nav::to('pmcg', 'show', $card->id), chat: self::OWNER));
        self::assertLessThan(100, count($this->window()));
        self::assertContains(Nav::to('pmcg', 'pg', $card->id, 2), $this->window(), 'the next page');
        $this->send($this->tap(Nav::to('pmcg', 'pg', $card->id, 2), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $groups[44]->id, 1), chat: self::OWNER));
        self::assertContains(Nav::to('pmcg', 'tg', $card->id, $groups[44]->id, 0), $this->window(), 'still on the page it was ticked on');
        $this->send($this->tap(Nav::to('pmcg', 'pg', $card->id, 1), chat: self::OWNER));
        self::assertStringContainsString('در صفحه‌های دیگر: گروه 45', $this->said()[0], 'a group ticked on another page named');
    }

    public function testAGroupDeletedSinceThePickerWasDrawnIsSaidOverTheGroupsAgain(): void
    {
        $method = $this->cardMethod();
        $card = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $vip = $this->customerGroup('VIP');
        $gold = $this->customerGroup('طلایی');
        $card->groups()->attach($vip->id);

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcg', 'show', $card->id), chat: self::OWNER));
        self::assertContains(Nav::to('pmcg', 'tg', $card->id, $gold->id, 1), $this->window());
        $gold->delete();

        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $gold->id, 1), chat: self::OWNER));
        self::assertSame([$vip->id], $this->groupsOf($card), 'refused by the panel: the card as it was');
        self::assertStringStartsWith('<b>⚠️ کارت ۱: یکی از گروه‌های این کارت پیدا نشد', $this->said()[0], 'the refusal over the picker, not a popup alone');
        self::assertNotContains(Nav::to('pmcg', 'tg', $card->id, $gold->id, 1), $this->window(), 'the dead switch gone');
        self::assertContains(Nav::to('pmcg', 'tg', $card->id, $vip->id, 0), $this->window(), 'the groups as they are now');

        $this->send($this->tap(Nav::to('pmcg', 'tg', $card->id, $gold->id, 0), chat: self::OWNER));
        self::assertSame('◻️ «گروه حذف‌شده» برداشته شد', $this->popup(), 'a stale switch of a deleted group named as one, not «»');
        self::assertSame([$vip->id], $this->groupsOf($card));
    }

    public function testANewCardWhileTheShopHasGroupsIsMadeOffAndItsGroupsOpenAtOnce(): void
    {
        $method = $this->cardMethod();
        $vip = $this->customerGroup('VIP');

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->addCard('6037991100002223');
        self::assertStringContainsString(PaymentCardFormScreen::MADE_OFF, $this->said()[0], 'said before it is made');
        self::assertEmpty(array_filter($this->window(), static fn(string $data): bool => str_starts_with($data, Nav::to('pmcn', 't'))), 'no switch of its own');

        $this->send($this->tap(Nav::to('pmcn', 'save'), chat: self::OWNER));
        $new = PaymentCard::query()->where('number', '6037991100002223')->sole();
        self::assertFalse($new->enabled, 'made off: shown to no one before its groups are picked');
        self::assertSame([], $this->groupsOf($new));
        self::assertSame('⏸ کارت غیرفعال اضافه شد؛ گروه‌هایش را انتخاب کنید و بعد فعالش کنید', $this->popup());
        self::assertContains(Nav::to('pmcg', 'tg', $new->id, $vip->id, 1), $this->window(), 'its groups opened at once');
        self::assertStringContainsString('⏸ این کارت غیرفعال است و به هیچ پرداختی نشان داده نمی‌شود', $this->said()[0]);
        self::assertStringContainsString('فعال که شود، همه مشتری‌ها این کارت را می‌بینند', $this->said()[0], 'off: who will see it, not who does');
        self::assertContains('▶️ فعال کردن برای همه', $this->labels(), 'no group ticked: switched on for everyone');

        $this->send($this->tap(Nav::to('pmcg', 'tg', $new->id, $vip->id, 1), chat: self::OWNER));
        self::assertFalse($new->refresh()->enabled, 'ticking keeps it off');
        self::assertContains('▶️ فعال کردن کارت', $this->labels());
        self::assertContains(Nav::to('pmcv', 'on', $new->id, 1, 1), $this->window(), 'its switch says a group was picked');

        // Another admin unticks it meanwhile (off: not asked): the switch does not make it everyone's unasked.
        $new->groups()->detach($vip->id);
        $this->send($this->tap(Nav::to('pmcv', 'on', $new->id, 1, 1), chat: self::OWNER));
        self::assertFalse($new->refresh()->enabled, 'left off');
        self::assertSame('⚠️ گروه‌های این کارت عوض شده و حالا برای همه است؛ دوباره نگاه کنید.', $this->popup());
        self::assertContains('▶️ فعال کردن برای همه', $this->labels(), 'its groups shown again, the switch saying for everyone');

        $this->send($this->tap(Nav::to('pmcg', 'tg', $new->id, $vip->id, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcv', 'on', $new->id, 1, 1), chat: self::OWNER));
        self::assertTrue($new->refresh()->enabled);
        self::assertSame([$vip->id], $this->groupsOf($new), 'on, for its group alone');
        self::assertStringContainsString('نمایش به', $this->said()[0], 'the card\'s own page after');
    }

    public function testANewCardToldItIsMadeOffStaysOffWhenEveryGroupIsDeletedBeforeItIsMade(): void
    {
        $method = $this->cardMethod();
        $vip = $this->customerGroup('VIP');

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->addCard('6037991100002223');
        self::assertStringContainsString(PaymentCardFormScreen::MADE_OFF, $this->said()[0]);
        $vip->delete();

        $this->send($this->tap(Nav::to('pmcn', 'save'), chat: self::OWNER));
        $new = PaymentCard::query()->where('number', '6037991100002223')->sole();
        self::assertFalse($new->enabled, 'made off, as the form said');
        self::assertSame('⏸ کارت غیرفعال اضافه شد؛ گروه‌هایش را انتخاب کنید و بعد فعالش کنید', $this->popup());
        self::assertStringContainsString('هنوز گروهی نساخته‌اید', $this->said()[0], 'its groups opened: none left');
        self::assertStringContainsString('⏸ این کارت غیرفعال است', $this->said()[0]);
        self::assertContains(Nav::to('pmcv', 'on', $new->id, 1), $this->window(), 'switched on from there, for everyone');
        self::assertContains('▶️ فعال کردن برای همه', $this->labels());
    }

    public function testANewCardMethodToldItsCardIsMadeOffKeepsItOffWhenEveryGroupIsDeletedBeforeItIsMade(): void
    {
        $vip = $this->customerGroup('VIP');

        $this->send($this->tap(Nav::to('pmf', 'new', 'manual'), chat: self::OWNER));
        $this->send($this->message('کارت به کارت (ملی)', chat: self::OWNER));
        foreach ([1, 2, 3, 4] as $field) {
            $this->send($this->tap(Nav::to('pmf', 's', $field), chat: self::OWNER));
        }
        $this->send($this->message('6037997700001119', chat: self::OWNER));
        $this->send($this->message('AmoBot', chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 7), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 8), chat: self::OWNER));
        self::assertStringContainsString(PaymentCardFormScreen::MADE_OFF, $this->said()[0]);
        $vip->delete();

        $this->send($this->tap(Nav::to('pmf', 'save'), chat: self::OWNER));
        $card = PaymentCard::query()->where('number', '6037997700001119')->sole();
        self::assertFalse($card->enabled, 'its first card made off, as the form said');
        self::assertContains(Nav::to('pmcv', 'on', $card->id, 1), $this->window());
    }

    public function testANewCardInAShopWithoutGroupsIsAddedOnAsBefore(): void
    {
        $method = $this->cardMethod();

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->addCard('6037991100002223');
        self::assertStringNotContainsString(PaymentCardFormScreen::MADE_OFF, $this->said()[0]);
        self::assertNotEmpty(array_filter($this->window(), static fn(string $data): bool => str_starts_with($data, Nav::to('pmcn', 't'))), 'its switch, on by default');

        $this->send($this->tap(Nav::to('pmcn', 'save'), chat: self::OWNER));
        $new = PaymentCard::query()->where('number', '6037991100002223')->sole();
        self::assertTrue($new->enabled);
        self::assertSame('✅ کارت اضافه شد', $this->popup());
        self::assertContains(Nav::to('pmcv', 'show', $new->id), $this->window(), 'back on the method\'s cards');
    }

    public function testANewCardMethodWhileTheShopHasGroupsHasItsFirstCardMadeOff(): void
    {
        $vip = $this->customerGroup('VIP');

        $this->send($this->tap(Nav::to('pmf', 'new', 'manual'), chat: self::OWNER));
        $this->send($this->message('کارت به کارت (ملی)', chat: self::OWNER));
        foreach ([1, 2, 3, 4] as $field) {
            $this->send($this->tap(Nav::to('pmf', 's', $field), chat: self::OWNER));
        }
        $this->send($this->message('6037997700001119', chat: self::OWNER));
        $this->send($this->message('AmoBot', chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 7), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 8), chat: self::OWNER));
        self::assertStringContainsString(PaymentCardFormScreen::MADE_OFF, $this->said()[0]);

        $this->send($this->tap(Nav::to('pmf', 'save'), chat: self::OWNER));
        $card = PaymentCard::query()->where('number', '6037997700001119')->sole();
        self::assertFalse($card->enabled, 'its first card made off');
        self::assertContains(Nav::to('pmcg', 'tg', $card->id, $vip->id, 1), $this->window(), 'its groups opened at once');
    }

    public function testACardsRowKeepsItsCapShareAndItsGroupsWhole(): void
    {
        $method = $this->cardMethod();
        $vip = $this->customerGroup('مشتری‌های ویژه شهر تهران');
        $capped = $this->paymentCard($method, ['number' => '5892101012341234', 'holder' => 'محمدحسین عبدالرحیم‌زاده اصفهانی', 'daily_cap' => '1000000']);
        $capped->groups()->attach($vip->id);
        $named = $this->paymentCard($method, ['number' => '5892101012345678', 'holder' => 'محمدحسین عبدالرحیم‌زاده اصفهانی']);
        $named->groups()->attach($vip->id);

        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $row = fn(string $digits): string => array_values(array_filter($this->labels(), static fn(string $label): bool => str_contains($label, $digits)))[0] ?? '';
        self::assertSame(Button::LABEL_MOST, mb_strlen($row('1234')), 'as long as a button takes, no longer');
        self::assertStringEndsWith('امروز ۰٪ سقف · 👫 ۱ گروه', $row('1234'), 'the day\'s share whole, the group counted where its name would leave the holder too little');
        self::assertStringContainsString(' · محمدحسین ع… · ', $row('1234'), 'the holder cut instead');
        self::assertStringEndsWith(' · محمدحسین عبدالرحی… · 👫 مشتری‌های و…', $row('5678'), 'no cap: the holder and the group named, each cut to its own most');
    }

    /** Walk «➕ افزودن کارت» of the open method's cards to its summary: number `$number`, a holder and a daily cap. */
    private function addCard(string $number): void
    {
        $this->send($this->tap(Nav::to('pmcn', 'new', PaymentCard::query()->value('payment_method_id')), chat: self::OWNER));
        $this->send($this->message($number, chat: self::OWNER));
        $this->send($this->message('Ali', chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcn', 's', 2), chat: self::OWNER));
        $this->send($this->message('۳۰۰ هزار تومان', chat: self::OWNER));
    }

    /** @return list<string> The window's buttons' labels, as the last screen drew them (a popup's answer before it). */
    private function labels(): array
    {
        return $this->buttonLabels($this->buttonsCall());
    }

    /** @return list<string> The window's buttons, as the last screen drew them. */
    private function window(): array
    {
        return $this->callbacks($this->buttonsCall());
    }

    /**
     * @return list<int> The groups card `$card` is shown to, by id.
     */
    private function groupsOf(PaymentCard $card): array
    {
        return array_map(intval(...), $card->groups()->orderBy('customer_groups.id')->pluck('customer_groups.id')->all());
    }
}
