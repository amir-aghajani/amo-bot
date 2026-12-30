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
 * Wallex (wallex.ir), an exchange: its whole market list in one public call (`/v1/markets`, no key, about 430 KB). A
 * market is its symbol («USDTTMN»): a base asset priced in Toman (TMN) or in Tether (USDT, crossed with the same
 * answer's USDTTMN — always that market, whatever symbol the owner reads Tether by), each price a string — "-" where it
 * has none (a market with no trade: those of the name TON, whose coin is read by the name it has now, GRAM).
 */
final class WallexSource implements RateSource
{
    public const KEY = 'wallex';

    private const NAME = 'والکس';

    private const URL = 'https://api.wallex.ir/v1/markets';

    /** Its markets priced in Toman, by the catalog's currency. */
    private const SYMBOLS = [
        'USDT' => 'USDTTMN', 'USDC' => 'USDCTMN', 'BTC' => 'BTCTMN', 'ETH' => 'ETHTMN', 'TRX' => 'TRXTMN', 'TON' => 'GRAMTMN',
        'LTC' => 'LTCTMN', 'DOGE' => 'DOGETMN',
    ];

    /** The market a price in Tether is crossed with. */
    private const TETHER = 'USDTTMN';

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
            description: 'قیمت رمزارزها در صرافی والکس: از بازار تومانی (مثل USDTTMN)، یا از بازار تتری (مثل BTCUSDT) که در قیمت تتر همان لحظه ضرب می‌شود. دلار، یورو و ارزهای خارجی دیگر را ندارد.',
            form: new Form(self::KEY, []),
            notes: ['کلید لازم ندارد. هر بار کل فهرست بازارها با یک درخواست خوانده می‌شود.'],
            traits: ['sides' => array_map(static fn(RateSide $side): string => $side->value, RateSide::cases())],
        );
    }

    public function symbols(): array
    {
        return self::SYMBOLS;
    }

    public function quotes(array $values, array $symbols): array
    {
        [$status, $answer] = RateHttp::get($this->http, self::NAME, self::URL);
        if ($status !== 200 || !is_array($answer) || ($answer['success'] ?? null) !== true) {
            throw RateSourceException::refused(self::NAME, $status, is_array($answer) ? ($answer['message'] ?? null) : null);
        }
        $markets = $answer['result']['symbols'] ?? null;
        if (!is_array($markets) || array_is_list($markets)) {
            throw RateSourceException::unreadable(self::NAME, 'no result.symbols object');
        }

        $leg = self::market($markets, Currency::USDT, self::TETHER);

        return Quotes::of(self::NAME, $symbols, static fn(Currency $currency, string $symbol): ?RateQuote => self::market($markets, $currency, $symbol, $leg));
    }

    /**
     * The market `$symbol` as Toman: of `$currency` (its base asset), priced in Toman — or in Tether, crossed with
     * `$leg` (a Toman market itself); null when it is missing, of another asset, in another unit, or without a price.
     *
     * @param array<array-key, mixed> $markets
     */
    private static function market(array $markets, Currency $currency, string $symbol, ?RateQuote $leg = null): ?RateQuote
    {
        $market = $markets[$symbol] ?? null;
        if (!is_array($market) || ($market['baseAsset'] ?? null) !== $currency->unit() || !is_array($market['stats'] ?? null)) {
            return null;
        }
        $stats = $market['stats'];
        $quote = RateQuote::book($currency, $symbol, Decimal::of($stats['lastPrice'] ?? null), Decimal::of($stats['bidPrice'] ?? null), Decimal::of($stats['askPrice'] ?? null));

        return match (true) {
            $quote === null => null,
            ($market['quoteAsset'] ?? null) === 'TMN' => $quote,
            ($market['quoteAsset'] ?? null) === 'USDT' && $leg !== null && $currency !== Currency::USDT => $quote->crossed($leg),
            default => null,
        };
    }
}
