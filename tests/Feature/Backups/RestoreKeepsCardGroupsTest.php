<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Modules\Backups\BackupScope;
use App\Modules\Backups\ForeignKeys;
use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Users\Models\CustomerGroup;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\DatabaseTestCase;
use Tests\Support\BackupFiles;

/**
 * A card limited to customer groups is never shown to everyone by a restore. A backup made before 0.11.2 holds no card's
 * groups: its restore keeps those of each card and group it brings back as they are now, drops those of a card or a
 * group made since (gone with the restore) — and switches off a card it brings back left so in none of its groups,
 * rather than show it to everyone —, and says so before restoring (one it brings back off is not one it switches off).
 * A file made since holds them, and its restore replaces them with its own: the shop as it was then.
 */
final class RestoreKeepsCardGroupsTest extends DatabaseTestCase
{
    use BackupFiles;

    private const WITH_GROUPS = 'گروه‌هایی که هر کارت بانکی به آن‌ها نشان داده می‌شود در این پشتیبان نیست (پیش از نسخه 0.11.2 ساخته شده): آنچه الان برای کارت‌ها و گروه‌هایی که پشتیبان برمی‌گرداند تنظیم شده، می‌ماند. «زیرمجموعه‌ها هم عضو شوند» هم در آن نیست و گروه‌ها با آن خاموش برمی‌گردند.';

    public function testAShopsRestoreOfAFileMadeBeforeTheCardGroupsKeepsThoseOfWhatItBringsBack(): void
    {
        $bot = $this->agentBot();
        [$method, $vip, $gold] = CurrentBot::run($bot, fn(): array => [$this->cardMethod(), $this->customerGroup('VIP'), $this->customerGroup('طلایی')]);
        [$everyone, $vipCard, $goldCard, $soloCard] = CurrentBot::run($bot, fn(): array => [
            $method->cards()->firstOrFail(),
            $this->paymentCard($method, ['number' => '5892101012345670']),
            $this->paymentCard($method, ['number' => '6104337812345674']),
            $this->paymentCard($method, ['number' => '6273530011220004']),
        ]);
        $path = $this->beforeCardGroups($this->backup(BackupScope::shop($bot->id)));

        // Since the backup: a group made, each card limited to groups, a card made.
        [$fresh, $newCard] = CurrentBot::run($bot, function () use ($method, $vip, $gold, $vipCard, $goldCard, $soloCard): array {
            $fresh = $this->customerGroup('تازه');
            $vipCard->groups()->attach($vip->id);
            $goldCard->groups()->attach([$gold->id, $fresh->id]);
            $soloCard->groups()->attach($fresh->id);
            $newCard = $this->paymentCard($method, ['number' => '6037997700000004']);
            $newCard->groups()->attach($vip->id);

            return [$fresh, $newCard];
        });
        // Another shop's card is never touched.
        $mainCard = $this->cardMethod()->cards()->firstOrFail();
        $mainCard->groups()->attach($this->customerGroup('اصلی')->id);
        $limited = $this->limited();

        [$restored, $warnings] = $this->restore($path);

        self::assertSame(0, $restored['payment_card_groups'] ?? 0);
        self::assertContains(self::WITH_GROUPS, $warnings, 'said before restoring');
        self::assertContains('خاموش می‌شود: ۱ کارت بانکی، که فقط برای گروه‌هایی است که پشتیبان برنمی‌گرداند؛ تا به همه نشان داده نشود.', $warnings);
        self::assertSame([null, null], [CustomerGroup::query()->withoutGlobalScope(CurrentBot::SCOPE)->find($fresh->id), PaymentCard::query()->withoutGlobalScope(CurrentBot::SCOPE)->find($newCard->id)], 'made since: not in the file');
        self::assertSame([[$vipCard->id, $vip->id], [$goldCard->id, $gold->id], [$mainCard->id, $mainCard->groups()->allRelatedIds()->first()]], $this->rows(), 'each card\'s groups the file brought back as they were; the main shop\'s untouched');
        self::assertSame([true, true, true, false], array_map(static fn(PaymentCard $card): bool => (bool) PaymentCard::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($card->id)->enabled, [$everyone, $vipCard, $goldCard, $soloCard]), 'the card left in none of its groups switched off');
        $this->assertNoneOpenedUp($limited);
    }

    public function testTheWholeInstallationsRestoreOfAFileMadeBeforeTheCardGroupsKeepsThemAndAFileMadeSinceReplacesThem(): void
    {
        $method = $this->cardMethod();
        $everyone = $method->cards()->firstOrFail();
        $vipCard = $this->paymentCard($method, ['number' => '5892101012345670']);
        $vip = $this->customerGroup('VIP');
        $gold = $this->customerGroup('طلایی');
        $vipCard->groups()->attach($vip->id);
        $since = $this->backup(BackupScope::installation());
        $before = $this->beforeCardGroups($since);
        // Since the backup: the card for everyone limited to Gold, VIP's card for Gold too.
        $everyone->groups()->attach($gold->id);
        $vipCard->groups()->sync([$gold->id]);

        [, $warnings] = $this->restore($before);
        self::assertSame([self::WITH_GROUPS], $warnings, 'nothing switched off: every group is in the file');
        self::assertSame([[$everyone->id, $gold->id], [$vipCard->id, $gold->id]], $this->rows(), 'the file holds none: kept as they are now');

        // A group the file does not hold, made since, with a card limited to it alone.
        $fresh = $this->customerGroup('تازه');
        $vipCard->groups()->sync([$fresh->id]);
        $limited = $this->limited();
        [, $warnings] = $this->restore($before);
        self::assertSame([self::WITH_GROUPS, 'خاموش می‌شود: ۱ کارت بانکی، که فقط برای گروه‌هایی است که پشتیبان برنمی‌گرداند؛ تا به همه نشان داده نشود.'], $warnings);
        self::assertSame([[$everyone->id, $gold->id]], $this->rows());
        self::assertFalse(PaymentCard::query()->findOrFail($vipCard->id)->enabled);
        $this->assertNoneOpenedUp($limited);

        [, $warnings] = $this->restore($since);
        self::assertSame([], $warnings);
        self::assertSame([[$vipCard->id, $vip->id]], $this->rows(), 'the file\'s own: VIP\'s card for VIP, the other for everyone as then');
    }

    public function testACardTheFileBringsBackOffIsNotCountedAsSwitchedOff(): void
    {
        $method = $this->cardMethod();
        $onThen = $this->paymentCard($method, ['number' => '5892101012345670']);
        $offThen = $this->paymentCard($method, ['number' => '6104337812345674', 'enabled' => false]);
        $before = $this->beforeCardGroups($this->backup(BackupScope::installation()));
        // Since the backup: a group made, both cards limited to it alone, one switched off and the other on.
        $fresh = $this->customerGroup('تازه');
        $onThen->groups()->attach($fresh->id);
        $offThen->groups()->attach($fresh->id);
        $onThen->forceFill(['enabled' => false])->save();
        $offThen->forceFill(['enabled' => true])->save();
        $limited = $this->limited();

        [, $warnings] = $this->restore($before);

        self::assertSame([self::WITH_GROUPS, 'خاموش می‌شود: ۱ کارت بانکی، که فقط برای گروه‌هایی است که پشتیبان برنمی‌گرداند؛ تا به همه نشان داده نشود.'], $warnings, 'the one the file brings back on: the other comes back off as it was');
        self::assertSame([false, false], [PaymentCard::query()->findOrFail($onThen->id)->enabled, PaymentCard::query()->findOrFail($offThen->id)->enabled]);
        self::assertSame([], $this->rows());
        $this->assertNoneOpenedUp($limited);
    }

    public function testAFileMadeSinceBringsBackEachCardsGroupsAsTheyWere(): void
    {
        $bot = $this->agentBot();
        [$vipCard, $vip, $gold] = CurrentBot::run($bot, function (): array {
            $card = $this->paymentCard($this->cardMethod(), ['number' => '5892101012345670']);
            $vip = $this->customerGroup('VIP');
            $card->groups()->attach($vip->id);

            return [$card, $vip, $this->customerGroup('طلایی')];
        });
        $path = $this->backup(BackupScope::shop($bot->id));
        CurrentBot::run($bot, static fn() => $vipCard->groups()->sync([$gold->id]));

        [$restored, $warnings] = $this->restore($path);

        self::assertSame([1, []], [$restored['payment_card_groups'], $warnings]);
        self::assertSame([[$vipCard->id, $vip->id]], $this->rows());
    }

    /**
     * Outside any transaction of a test's — the keys switched off for the work, no ON DELETE rule applied, as on MySQL —
     * the same: no card limited to groups is shown to everyone after it, and every key holds.
     */
    #[RunInSeparateProcess]
    public function testAShopsRestoreOutsideAnyTransactionKeepsTheCardGroupsAsWell(): void
    {
        $this->db()->rollBack();
        try {
            $bot = $this->agentBot();
            [$vipCard, $soloCard, $vip] = CurrentBot::run($bot, function (): array {
                $method = $this->cardMethod();

                return [$this->paymentCard($method, ['number' => '5892101012345670']), $this->paymentCard($method, ['number' => '6104337812345674']), $this->customerGroup('VIP')];
            });
            $path = $this->beforeCardGroups($this->backup(BackupScope::shop($bot->id)));
            CurrentBot::run($bot, function () use ($vipCard, $soloCard, $vip): void {
                $vipCard->groups()->attach($vip->id);
                $soloCard->groups()->attach($this->customerGroup('تازه')->id);
            });
            $limited = $this->limited();
            self::assertFalse(ForeignKeys::deleteActs($this->db()), 'no transaction: the production path');

            $this->restore($path);

            self::assertSame([[$vipCard->id, $vip->id]], $this->rows());
            self::assertFalse((bool) PaymentCard::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($soloCard->id)->enabled);
            $this->assertNoneOpenedUp($limited);
        } finally {
            $this->db()->beginTransaction();
        }
    }

    /**
     * The cards limited to groups now, by id.
     *
     * @return list<int>
     */
    private function limited(): array
    {
        return array_values(array_unique(array_map(intval(...), $this->db()->table('payment_card_groups')->pluck('payment_card_id')->all())));
    }

    /**
     * The fail-closed rule: each card of `$limited` that is still there is limited to a group still — or switched off.
     *
     * @param list<int> $limited
     */
    private function assertNoneOpenedUp(array $limited): void
    {
        foreach (PaymentCard::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereIn('id', $limited)->get() as $card) {
            self::assertTrue($card->groups()->allRelatedIds()->isNotEmpty() || !$card->enabled, "card #{$card->id} is shown to everyone");
        }
    }

    /**
     * Every card's groups, as [card, group] by card then group.
     *
     * @return list<array{int, int}>
     */
    private function rows(): array
    {
        return array_values(array_map(static fn(object $row): array => [(int) $row->payment_card_id, (int) $row->customer_group_id], $this->db()->table('payment_card_groups')->orderBy('payment_card_id')->orderBy('customer_group_id')->get()->all()));
    }

    /** The file as 0.11.1 wrote it: no `payment_card_groups`, no `customer_groups.with_referrals`. */
    private function beforeCardGroups(string $path): string
    {
        return $this->olderFile($path, '0.11.1', ['payment_card_groups'], ['with_referrals']);
    }
}
