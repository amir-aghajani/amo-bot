<?php

declare(strict_types=1);

namespace Tests\Unit\Rewards;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/** What a checkout promises (GiftPromise): its fingerprint, what surely goes into a service's terms, a line as it is kept. */
final class GiftPromiseTest extends TestCase
{
    public function testOnlyTheGiftsSurelyTheOrdersGoIntoItsTerms(): void
    {
        $days = new GiftLine(GiftKind::Days, 1, '5');
        $traffic = new GiftLine(GiftKind::Traffic, 2, bytes: 3 * Traffic::GIGABYTE);
        $devices = new GiftLine(GiftKind::Devices, 3, '1');
        $promise = new GiftPromise([
            new GiftDeal(1, 'همه', GiftMode::All, [$days, new GiftLine(GiftKind::Wallet, 9, '1000')]),
            new GiftDeal(2, 'انتخابی', GiftMode::Choice, [$days, $traffic], picked: 2),
            new GiftDeal(3, 'جعبه', GiftMode::Random, [$devices]),
        ]);

        $added = $promise->added(new Package(30 * 24, 10 * Traffic::GIGABYTE, 2));

        self::assertSame([35 * 24, 13 * Traffic::GIGABYTE, 2], [$added->hours, $added->bytes, $added->ipLimit]);
    }

    public function testNothingIsAddedToWhatHasNoLimit(): void
    {
        $added = (new Package(0, 0, 0))->plus(5, Traffic::GIGABYTE, 1);

        self::assertSame([0, 0, 0], [$added->hours, $added->bytes, $added->ipLimit]);
    }

    public function testTheFingerprintFollowsWhatWasShownNotWhatWasPicked(): void
    {
        $lines = [new GiftLine(GiftKind::Days, 1, '5'), new GiftLine(GiftKind::Days, 2, '7')];
        $first = new GiftPromise([new GiftDeal(1, 'هدیه', GiftMode::Choice, $lines, picked: 1)]);
        $second = new GiftPromise([new GiftDeal(1, 'هدیه', GiftMode::Choice, $lines, picked: 2)]);
        $fewer = new GiftPromise([new GiftDeal(1, 'هدیه', GiftMode::Choice, [$lines[0]], picked: 1)]);

        self::assertSame($first->key(), $second->key());
        self::assertNotSame($first->key(), $fewer->key());
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}\z/', GiftPromise::none()->key());
    }

    /** What a checkout shows changes the fingerprint; what it never shows — a gift's cost, a box's odds — does not. */
    public function testTheFingerprintIsOfWhatACheckoutShowsAlone(): void
    {
        $key = static fn(GiftLine $line, GiftMode $mode = GiftMode::Random, bool $firstOnly = false, ?Carbon $endsAt = null, int $offer = 1): string
            => (new GiftPromise([new GiftDeal($offer, 'جعبه', $mode, [$line], firstOnly: $firstOnly, endsAt: $endsAt)]))->key();
        $shown = $key(new GiftLine(GiftKind::Days, 1, '5'));

        self::assertSame($shown, $key(new GiftLine(GiftKind::Days, 1, '5', worth: '9000.00', weight: 7)), 'the page a customer opened still stands');
        self::assertNotSame($shown, $key(new GiftLine(GiftKind::Days, 1, '6')), 'a day more');
        self::assertNotSame($shown, $key(new GiftLine(GiftKind::Days, 2, '5')), 'another gift, though it reads the same');
        self::assertNotSame($shown, $key(new GiftLine(GiftKind::Days, 1, '5'), GiftMode::All), 'every gift, not one drawn');
        self::assertNotSame($shown, $key(new GiftLine(GiftKind::Days, 1, '5'), firstOnly: true));
        self::assertNotSame($shown, $key(new GiftLine(GiftKind::Days, 1, '5'), endsAt: Carbon::parse('2026-10-01 00:00:00')), 'an end it did not have');
        self::assertNotSame($shown, $key(new GiftLine(GiftKind::Days, 1, '5'), offer: 2));
    }

    /** A choice whose picked gift is gone since gives nothing — never the first of what is left. */
    public function testAChoiceWhosePickIsNoLongerThereAddsNothing(): void
    {
        $deal = new GiftDeal(1, 'انتخابی', GiftMode::Choice, [new GiftLine(GiftKind::Days, 1, '5'), new GiftLine(GiftKind::Days, 2, '7')], picked: 3);

        self::assertSame([], (new GiftPromise([$deal]))->certain());
        self::assertSame(['7'], array_column((new GiftPromise([$deal->picking(2)]))->certain(), 'amount'));
    }

    public function testALineComesBackAsItWasKept(): void
    {
        $line = new GiftLine(GiftKind::Code, 4, '20.00', percent: true, maxAmount: '50000.00', codeDays: 30, codeForFriend: true, weight: 3);

        self::assertEquals($line, GiftLine::of($line->columns() + ['weight' => 3]));
        self::assertSame('کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید اول یک دوست', $line->words());
    }

    public function testPicksAreKeptInOrderEachOnce(): void
    {
        self::assertSame('12,45', (new GiftAsk([45, 12, 45]))->text());
        self::assertSame([12, 45], GiftAsk::picksOf('12,45')->picks);
        self::assertNull((new GiftAsk())->text());
    }

    public function testARequestSaysThePicksAndThePromiseItsPageShowed(): void
    {
        self::assertEquals(new GiftAsk([12, 45], 'a1b2c3d4'), GiftAsk::read(['gift_picks' => ['45', 12], 'expected_gifts' => 'a1b2c3d4']));
        self::assertEquals(new GiftAsk(), GiftAsk::read(['expected_gifts' => '']), 'a page that shows none');
        foreach (['12', ['x'], [[12]], range(1, 21)] as $picks) {
            try {
                GiftAsk::read(['gift_picks' => $picks]);
                self::fail('No list of gifts.');
            } catch (ValidationException $e) {
                self::assertSame(['gift_picks'], array_keys($e->errors()));
            }
        }
    }
}
