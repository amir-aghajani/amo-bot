<?php

declare(strict_types=1);

namespace App\Modules\Rates\Drivers;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Modules\Rates\Contracts\RateSource;
use App\Modules\Rates\DTO\RateQuote;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateSide;
use App\Modules\Rates\Exceptions\RateSourceException;
use App\Modules\Rates\Support\Decimal;
use GuzzleHttp\ClientInterface;

/**
 * Sarfe (sarfe.erfjab.com): one flat object of prices (`/api/prices`, no key). A crypto is «BTC/IRT» (Toman, as text)
 * or «BTC/USDT» (crossed with the same answer's «USDT/IRT», always that key); money is two numbers in Toman, «usd1» and
 * «usd2», which it does not name — so they are read by value alone, the higher and the lower (RateSide::Higher, Lower)
 * and their middle, from the symbol «usd» (or one of them alone, «usd1»). Any other key (gold, an index, the ounce in
 * dollars) is read as no currency of the catalog.
 */
final class SarfeSource implements RateSource
{
    public const KEY = 'sarfe';

    private const NAME = 'Sarfe';

    private const URL = 'https://sarfe.erfjab.com/api/prices';

    /** Its prices in Toman, by the catalog's currency (TON's coin by its old name, the one it still lists). */
    private const SYMBOLS = [
        'USD' => 'usd', 'EUR' => 'eur', 'GBP' => 'gbp', 'AED' => 'aed', 'TRY' => 'try', 'USDT' => 'USDT/IRT', 'USDC' => 'USDC/IRT',
        'BTC' => 'BTC/IRT', 'ETH' => 'ETH/IRT', 'TRX' => 'TRX/IRT', 'TON' => 'TON/IRT', 'LTC' => 'LTC/IRT', 'DOGE' => 'DOGE/IRT',
    ];

    /** The price a price in Tether is crossed with. */
    private const LEG = 'USDT/IRT';

    /** A crypto's key: its ticker, then the unit it is priced in. */
    private const COIN = '~^([A-Z0-9]+)/(IRT|USDT)$~D';

    /** Money's keys: its code in lower case, then 1 or 2 — or the code alone, for both. */
    private const MONEY = '~^([a-z]{3})([12])?$~D';

    public function __construct(private readonly ClientInterface $http) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: self::NAME,
            description: 'قیمت‌های سایت sarfe.erfjab.com: رمزارزها به تومان (مثل USDT/IRT) یا به تتر (مثل BTC/USDT) که در قیمت تتر همان لحظه ضرب می‌شود، و ارزهای خارجی مثل دلار و یورو به تومان. برای هر ارز خارجی دو قیمت می‌دهد و نمی‌گوید کدام خرید است و کدام فروش؛ «قیمت بالاتر»، «قیمت پایین‌تر» یا میانه آن‌ها را انتخاب کنید.',
            form: new Form(self::KEY, []),
            notes: ['کلید لازم ندارد. هر بار کل فهرست قیمت‌ها با یک درخواست خوانده می‌شود؛ زمان قیمت‌ها را نمی‌گوید.'],
            traits: ['sides' => [RateSide::Last->value, RateSide::Mid->value, RateSide::Higher->value, RateSide::Lower->value]],
        );
    }

    public function symbols(): array
    {
        return self::SYMBOLS;
    }

    public function quotes(array $values, array $symbols): array
    {
        [$status, $answer] = RateHttp::get($this->http, self::NAME, self::URL);
        if ($status !== 200) {
            throw RateSourceException::refused(self::NAME, $status, is_array($answer) ? ($answer['detail'] ?? $answer['message'] ?? null) : null);
        }
        if (!is_array($answer) || $answer === [] || array_is_list($answer)) {
            throw RateSourceException::unreadable(self::NAME, 'no object of prices');
        }

        $leg = self::read($answer, Currency::USDT, self::LEG);

        return Quotes::of(self::NAME, $symbols, static fn(Currency $currency, string $symbol): ?RateQuote => self::read($answer, $currency, $symbol, $leg));
    }

    /**
     * `$symbol`'s price as Toman: a crypto of `$currency`'s ticker in Toman — or in Tether, crossed with `$leg` (a Toman
     * price itself) —, or money of `$currency`'s code (its two numbers, or the one named); null when it is missing, of
     * another currency, in another unit, or no price.
     *
     * @param array<array-key, mixed> $prices
     */
    private static function read(array $prices, Currency $currency, string $symbol, ?RateQuote $leg = null): ?RateQuote
    {
        if (preg_match(self::COIN, $symbol, $coin) === 1) {
            $price = Decimal::of($prices[$symbol] ?? null);

            return match (true) {
                // By its code or its ticker: TON's coin, renamed, may be listed by either.
                $price === null || !in_array($coin[1], [$currency->value, $currency->unit()], true) => null,
                $coin[2] === 'IRT' => RateQuote::single($currency, $symbol, $price),
                $leg !== null && $currency !== Currency::USDT => RateQuote::single($currency, $symbol, $price)->crossed($leg),
                default => null,
            };
        }
        if (preg_match(self::MONEY, $symbol, $money) !== 1 || $money[1] !== strtolower($currency->value)) {
            return null;
        }
        if (($money[2] ?? '') !== '') {
            $price = Decimal::of($prices[$symbol] ?? null);

            return $price === null ? null : RateQuote::single($currency, $symbol, $price);
        }
        [$first, $second] = [Decimal::of($prices[$money[1] . '1'] ?? null), Decimal::of($prices[$money[1] . '2'] ?? null)];

        return $first === null || $second === null ? null : RateQuote::pair($currency, $symbol, $first, $second);
    }
}
