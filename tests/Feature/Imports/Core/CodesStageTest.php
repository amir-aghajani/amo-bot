<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Discounts\Enums\DiscountType;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Imports\Choices;
use App\Modules\Imports\Contracts\Migrator;
use App\Modules\Imports\Migrators\Faoxima\FaoximaMigrator;
use App\Modules\Imports\Migrators\MirzaBot\MirzaBotMigrator;
use App\Modules\Imports\Records\ImportedCustomer;
use App\Modules\Imports\Records\ImportedDiscountCode;
use App\Modules\Imports\Records\ImportedGiftCode;
use App\Modules\Imports\Records\ImportedPlan;
use App\Modules\Imports\Writers\GiftCodeWriter;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Models\GiftCode;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fakes\ArrayStaged;
use Tests\Fakes\FakeMigrator;

/**
 * The codes' stages: a discount code made through the codes' form with the uses it has left, the plans, categories and
 * servers it was for — not made while all of them stayed behind —, and what does not come (used up, ended, taken); a gift code with
 * one redemption left made one of the shop's wallet codes, and what does not (used up, past, off, more than one use left,
 * a shape or amount the shop's codes cannot be, taken).
 */
final class CodesStageTest extends ImportTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-13 12:00:00');
    }

    public function testADiscountCodeComesWithTheUsesItHasLeftAndWhatItWasFor(): void
    {
        $this->fakePanel();
        $de = $this->fakeServer('آلمان');
        $this->migrator->panels = [self::fakePanelOf('p-de')];
        $this->migrator->plans = [new ImportedPlan('pl', 'یک‌ماهه', null, '100000', null, '30', 30)];
        $this->migrator->discountCodes = [new ImportedDiscountCode('d1', 'yalda-1404', 'percent', '20', usesLeft: 7, perUser: 1, firstPurchaseOnly: true, endsAt: new \DateTimeImmutable('2026-12-21 20:30:00'), orderTypes: [OrderType::Purchase, OrderType::WalletTopUp], planKeys: ['pl'], panelKeys: ['p-de'], note: 'یلدا')];

        $import = $this->importAll(['panels' => ['p-de' => ['action' => Choices::SERVER, 'server_id' => $de->id]]]);

        $code = DiscountCode::query()->sole();
        self::assertSame(['YALDA-1404', DiscountType::Percent, '20.00', 7, 1, true, true, 'یلدا'], [$code->code, $code->type, $code->value, $code->max_uses, $code->per_user, $code->first_purchase_only, $code->enabled, $code->note]);
        self::assertSame('2026-12-21 20:30:00', $code->ends_at?->format('Y-m-d H:i:s'));
        self::assertSame([OrderType::Purchase->value], $code->order_types, 'a top-up is nothing a code takes off here');
        self::assertSame([$de->id], $code->server_ids);
        self::assertCount(1, (array) $code->plan_ids);
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 0], self::counts($import)['discount_codes']);
    }

    public function testADiscountCodeWhoseScopeStayedBehindIsNotMadeUntilItComes(): void
    {
        $this->migrator->panels = [self::fakePanelOf('p-de')];
        $this->migrator->discountCodes = [
            new ImportedDiscountCode('d1', 'PANEL', 'fixed', '15000', panelKeys: ['p-de']),
            new ImportedDiscountCode('d2', 'PLANS', 'percent', '10', planKeys: ['nothing']),
            new ImportedDiscountCode('d3', 'TOPUP', 'percent', '10', orderTypes: [OrderType::WalletTopUp]),
            new ImportedDiscountCode('d4', 'SHELF', 'percent', '10', planKeys: [], categoryKeys: ['nothing']),
        ];

        $import = $this->importAll();

        self::assertSame(0, DiscountCode::query()->count(), 'the codes\' form cannot hold «none»: made, any of them would hold for the whole shop once switched on');
        self::assertSame([['d1', 'scope_lost', 'PANEL'], ['d2', 'scope_lost', 'PLANS'], ['d3', 'scope_lost', 'TOPUP'], ['d4', 'scope_lost', 'SHELF']], array_map(static fn(array $row): array => [$row['key'], $row['reason'], trim((string) $row['detail'], "\u{2068}\u{2069}")], self::problemRows($import)));
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 4], self::counts($import)['discount_codes']);

        // What it was for comes with a later import: so does the code, never linked before.
        $this->fakePanel();
        $de = $this->fakeServer('آلمان');
        $again = $this->importAll(['panels' => ['p-de' => ['action' => Choices::SERVER, 'server_id' => $de->id]]]);
        self::assertSame([[$de->id], null, true], [DiscountCode::query()->where('code', 'PANEL')->value('server_ids'), DiscountCode::query()->where('code', 'PANEL')->value('plan_ids'), DiscountCode::query()->where('code', 'PANEL')->value('enabled')]);
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 3], self::counts($again)['discount_codes']);
    }

    public function testACodeOfCategoriesHoldsForTheCategoriesItsPlansFileUnder(): void
    {
        $this->migrator->plans = [
            new ImportedPlan('pl', 'یک‌ماهه', 'ماهانه', '100000', null, '30', 30),
            new ImportedPlan('p2', 'دوماهه', 'دوماهه', '180000', null, '60', 60),
        ];
        $this->migrator->discountCodes = [
            new ImportedDiscountCode('d1', 'MONTHLY', 'percent', '10', planKeys: ['p2'], categoryKeys: ['ماهانه']),
            new ImportedDiscountCode('d2', 'GONE', 'percent', '10', planKeys: [], categoryKeys: ['ماهانه', 'رفته']),
        ];

        $this->importAll();

        $monthly = DiscountCode::query()->where('code', 'MONTHLY')->sole();
        $categories = PlanCategory::query()->pluck('id', 'name')->all();
        self::assertSame([[$categories['ماهانه']], 1], [$monthly->category_ids, count((array) $monthly->plan_ids)], 'its category, and a plan filed under another that it was listed under too');
        self::assertSame([[$categories['ماهانه']], null], [DiscountCode::query()->where('code', 'GONE')->value('category_ids'), DiscountCode::query()->where('code', 'GONE')->value('plan_ids')], 'the categories that came');

        // As a customer's order meets it: its categories' plans, never another's.
        $gone = DiscountCode::query()->where('code', 'GONE')->sole();
        $takes = Plan::query()->get()->mapWithKeys(static fn(Plan $plan): array => [$plan->name => $gone->takesPlan($plan->id, $plan->category_id)])->all();
        self::assertSame(['یک‌ماهه' => true, 'دوماهه' => false], $takes, 'a code of categories alone holds for nothing else');
    }

    public function testDiscountCodesUsedUpEndedOrTakenStayBehind(): void
    {
        $this->discountCode('MINE');
        $this->migrator->discountCodes = [
            new ImportedDiscountCode('d1', 'USED', 'percent', '10', usesLeft: 0),
            new ImportedDiscountCode('d2', 'OLD', 'percent', '10', endsAt: new \DateTimeImmutable('2026-01-01')),
            new ImportedDiscountCode('d3', 'mine', 'percent', '10'),
            new ImportedDiscountCode('d4', 'X', 'percent', '10'),
            new ImportedDiscountCode('d5', 'FREE', 'free', '0', enabled: false),
        ];

        $import = $this->importAll();

        self::assertSame(['MINE', 'FREE'], DiscountCode::query()->orderBy('id')->pluck('code')->all());
        self::assertFalse(DiscountCode::query()->where('code', 'FREE')->value('enabled'), 'off as it was');
        self::assertSame([['d3', 'code_taken'], ['d4', 'refused']], array_map(static fn(array $row): array => [$row['key'], $row['reason']], self::problemRows($import)));
        self::assertSame(['used_up' => 1, 'expired' => 1, 'code_taken' => 1, 'refused' => 1], array_column($this->imports()->present($import)['problems']['by_reason'], 'count', 'reason'));
    }

    /** What a code is worth, when it is no percent or amount a code may be: the code is refused and named, never made at another worth. */
    public function testACodeWorthWhatNoCodeMayBeIsNamedNotMade(): void
    {
        $worths = [['percent', '150'], ['percent', '0'], ['percent', '-10'], ['percent', 'ده'], ['percent', '1,5'], ['percent', ''], ['fixed', '0'], ['fixed', '-5000'], ['fixed', '50000x'], ['fixed', '99999999999']];
        foreach ($worths as $i => [$type, $value]) {
            $this->migrator->discountCodes[] = new ImportedDiscountCode("d{$i}", "CODE{$i}", $type, $value);
        }
        foreach (['-50000', 'پنجاه هزار', '50,00', '', '99999999999'] as $i => $amount) {
            $this->migrator->giftCodes[] = new ImportedGiftCode("g{$i}", "GIFT{$i}", $amount);
        }

        $import = $this->importAll();

        self::assertSame([0, 0], [DiscountCode::query()->count(), GiftCode::query()->count()]);
        $named = array_map(static fn(array $row): array => [$row['key'], $row['reason']], self::problemRows($import));
        self::assertSame([...array_map(static fn(int $i): array => ["d{$i}", 'refused'], array_keys($worths)), ...array_map(static fn(int $i): array => ["g{$i}", 'refused'], range(0, 4))], $named);
    }

    public function testAFractionOfAWorthIsCutAndUsesPastTheMostAreHeldToIt(): void
    {
        $this->migrator->discountCodes = [new ImportedDiscountCode('d1', 'CUT', 'percent', '10.9', usesLeft: PHP_INT_MAX, perUser: PHP_INT_MAX)];
        $this->migrator->giftCodes = [new ImportedGiftCode('g1', 'CUTGIFT', '50000.9')];

        $this->importAll();

        $code = DiscountCode::query()->sole();
        self::assertSame(['10.00', DiscountCodes::USES_MAX, DiscountCodes::USES_MAX], [$code->value, $code->max_uses, $code->per_user]);
        self::assertSame('50000.00', GiftCode::query()->sole()->amount);
    }

    public function testACodeOfFaoximaWithAnUnreadableLimitIsNeverMadeWithoutOne(): void
    {
        $staged = new ArrayStaged([
            'DiscountSell' => [['codeDiscount' => 'ODD', 'price' => '10', 'limitDiscount' => '1,5', 'usedDiscount' => '0', 'agent' => 'allusers', 'section' => 'all', 'status' => 'active']],
            'Discount' => [['code' => 'ODDGIFT', 'price' => '50000', 'limituse' => '1', 'limitused' => '1x', 'status' => 'active']],
        ]);
        $this->migrator->discountCodes = array_values(iterator_to_array((new FaoximaMigrator())->discountCodes($staged)));
        $this->migrator->giftCodes = array_values(iterator_to_array((new FaoximaMigrator())->giftCodes($staged)));

        $import = $this->importAll();

        self::assertSame([0, 0], [DiscountCode::query()->count(), GiftCode::query()->count()]);
        self::assertSame([['ODD', 'unreadable'], ['ODDGIFT', 'unreadable']], array_map(static fn(array $row): array => [$row['key'], $row['reason']], self::problemRows($import)));
    }

    /** A row without its code is counted in the review and named by its row's number, in both bots: nothing vanishes unnamed. */
    #[TestWith([FaoximaMigrator::class, 'DiscountSell', 'Discount'])]
    #[TestWith([MirzaBotMigrator::class, 'discountsell', 'discount'])]
    public function testACodeWithoutItsCodeIsNamedByItsRow(string $class, string $discounts, string $gifts): void
    {
        $migrator = new $class();
        self::assertInstanceOf(Migrator::class, $migrator);
        $staged = new ArrayStaged([
            $discounts => [['id' => '7', 'codeDiscount' => '', 'price' => '10'], ['id' => '8', 'codeDiscount' => 'none', 'price' => '10'], ['codeDiscount' => null, 'price' => '10']],
            $gifts => [['id' => '4', 'code' => ' ', 'price' => '50000', 'limituse' => '1', 'limitused' => '0', 'status' => 'active']],
        ]);
        $this->migrator->discountCodes = array_values(iterator_to_array($migrator->discountCodes($staged)));
        $this->migrator->giftCodes = array_values(iterator_to_array($migrator->giftCodes($staged)));

        self::assertSame([3, 1], [$migrator->survey($staged)->counts['discount_codes'], $migrator->survey($staged)->counts['gift_codes']]);
        $import = $this->importAll();

        self::assertSame([0, 0], [DiscountCode::query()->count(), GiftCode::query()->count()]);
        self::assertSame([['#7', 'unreadable'], ['#8', 'unreadable'], ['#3', 'unreadable'], ['#4', 'unreadable']], array_map(static fn(array $row): array => [$row['key'], $row['reason']], self::problemRows($import)));
    }

    public function testACodeWhoseLimitsCannotBeReadStaysBehindAndIsNamed(): void
    {
        $this->migrator->discountCodes = [
            new ImportedDiscountCode('d1', 'ODD', 'percent', '10', readable: false),
            new ImportedDiscountCode('d2', 'ODDNONE', 'percent', '10', usesLeft: 0, readable: false),
            new ImportedDiscountCode('d3', 'ODDPAST', 'percent', '10', endsAt: new \DateTimeImmutable('2026-01-01'), readable: false),
        ];
        $this->migrator->giftCodes = [
            new ImportedGiftCode('g1', 'ODDGIFT', '50000', readable: false),
            new ImportedGiftCode('g2', 'ODDOFF', '50000', enabled: false, readable: false),
        ];

        $import = $this->importAll();

        self::assertSame([0, 0], [DiscountCode::query()->count(), GiftCode::query()->count()]);
        self::assertSame([
            ['d1', 'unreadable', "\u{2068}ODD\u{2069}"],
            ['d2', 'unreadable', "\u{2068}ODDNONE\u{2069}"],
            ['g1', 'unreadable', "\u{2068}ODDGIFT\u{2069} — ۵۰٬۰۰۰ تومان"],
        ], array_map(static fn(array $row): array => [$row['key'], $row['reason'], $row['detail']], self::problemRows($import)), 'one past its end or switched off would not have come either way: only counted');
    }

    public function testAGiftCodeWithOneUseLeftBecomesOneOfTheShopsWalletCodes(): void
    {
        $this->migrator->giftCodes = [new ImportedGiftCode('g1', 'gift-2025', '50000', usesLeft: 1, expiresAt: new \DateTimeImmutable('2027-01-01'))];

        $import = $this->importAll();

        $gift = GiftCode::query()->sole();
        self::assertSame(['GIFT2025', GiftCodeKind::Wallet, '50000.00', sprintf(GiftCodeWriter::BATCH, FakeMigrator::LABEL), '2027-01-01'], [$gift->code, $gift->kind, $gift->amount, $gift->batch, $gift->expires_at?->format('Y-m-d')]);
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 0], self::counts($import)['gift_codes']);

        $again = $this->importAll();
        self::assertSame(1, GiftCode::query()->count());
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 0], self::counts($again)['gift_codes']);
    }

    public function testGiftCodesTheShopCannotKeepStayBehindAndAreNamed(): void
    {
        $this->giftCode('TAKEN1');
        $this->migrator->giftCodes = [
            new ImportedGiftCode('g1', 'USED', '50000', usesLeft: 0),
            new ImportedGiftCode('g2', 'PAST', '50000', expiresAt: new \DateTimeImmutable('2026-01-01')),
            new ImportedGiftCode('g3', 'OFF', '50000', enabled: false),
            new ImportedGiftCode('g4', 'MANY', '50000', usesLeft: 12),
            new ImportedGiftCode('g5', 'ENDLESS', '50000', usesLeft: null),
            new ImportedGiftCode('g6', 'کد', '50000'),
            new ImportedGiftCode('g7', 'SMALL', '500'),
            new ImportedGiftCode('g8', 'taken1', '50000'),
        ];

        $import = $this->importAll();

        self::assertSame(['TAKEN1'], GiftCode::query()->pluck('code')->all());
        self::assertSame([
            ['g4', 'multi_use_gift', "\u{2068}MANY\u{2069} — ۱۲ بار مانده"],
            ['g5', 'multi_use_gift', "\u{2068}ENDLESS\u{2069} — بدون محدودیت"],
            ['g6', 'refused'],
            ['g7', 'refused'],
            ['g8', 'code_taken', "\u{2068}TAKEN1\u{2069}"],
        ], array_map(static fn(array $row): array => in_array($row['reason'], ['refused'], true) ? [$row['key'], $row['reason']] : [$row['key'], $row['reason'], $row['detail']], self::problemRows($import)));
        self::assertSame(['used_up' => 1, 'expired' => 1, 'ended' => 1], array_intersect_key(array_column($this->imports()->present($import)['problems']['by_reason'], 'count', 'reason'), ['used_up' => 1, 'expired' => 1, 'ended' => 1]));
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 8], self::counts($import)['gift_codes']);
    }

    public function testAGiftCodeKeptForOneCustomerStaysBehindNamingWhoseItWas(): void
    {
        $this->migrator->customers = [new ImportedCustomer('c1', 1001)];
        $this->migrator->giftCodes = [
            new ImportedGiftCode('g1', 'FORALI', '50000', forCustomer: 'c1'),
            new ImportedGiftCode('g2', 'FORGONE', '20000', usesLeft: 3, forCustomer: 'nobody'),
            new ImportedGiftCode('g3', 'OLDONE', '20000', usesLeft: 0, forCustomer: 'c1'),
        ];

        $import = $this->importAll();

        self::assertSame(0, GiftCode::query()->count());
        self::assertSame([
            ['g1', 'one_customer', "\u{2068}FORALI\u{2069} — ۵۰٬۰۰۰ تومان — برای مشتری با شناسه تلگرام \u{2068}1001\u{2069}"],
            ['g2', 'one_customer', "\u{2068}FORGONE\u{2069} — ۲۰٬۰۰۰ تومان — برای مشتری \u{2068}nobody\u{2069} ربات قبلی"],
        ], array_map(static fn(array $row): array => [$row['key'], $row['reason'], $row['detail']], self::problemRows($import)), 'before more than one use is said; after a code used up');
        self::assertSame(['used_up' => 1, 'one_customer' => 2], array_column($this->imports()->present($import)['problems']['by_reason'], 'count', 'reason'));
    }

    public function testCodesTheOwnerDeletedSinceAreNeverBroughtBack(): void
    {
        $this->migrator->discountCodes = [new ImportedDiscountCode('YALDA', 'YALDA', 'percent', '20')];
        $this->migrator->giftCodes = [new ImportedGiftCode('GIFT-1', 'GIFT-1', '50000')];
        $this->importAll();
        DiscountCode::query()->delete();
        GiftCode::query()->delete();

        $again = $this->importAll();

        self::assertSame([0, 0], [DiscountCode::query()->count(), GiftCode::query()->count()], 'a gift code deleted is never redeemable again');
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 1], self::counts($again)['discount_codes']);
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 1], self::counts($again)['gift_codes']);
    }

    public function testWithoutCodesNoneComes(): void
    {
        $this->migrator->discountCodes = [new ImportedDiscountCode('d1', 'CODE', 'percent', '10')];
        $this->migrator->giftCodes = [new ImportedGiftCode('g1', 'GIFT', '50000')];

        $this->importAll(['discount_codes' => false, 'gift_codes' => false]);

        self::assertSame([0, 0], [DiscountCode::query()->count(), GiftCode::query()->count()]);
    }
}
