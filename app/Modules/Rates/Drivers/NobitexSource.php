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
 * Nobitex (nobitex.ir), an exchange: its markets' statistics (`/market/stats`, no key), one call for every market in
 * Rial (`dstCurrency=rls`) and, only when a symbol asks one in Tether, another for those (`dstCurrency=usdt`). A market
 * is «btc-rls»: Rial, divided by ten; «btc-usdt»: crossed with the same answer's «usdt-rls» (always that market). A
 * closed market (`isClosed`) is no price. It may say it failed with HTTP 200 (`status: failed`), and asks a client that
 * calls too often to wait (429, `backOff`). The Tether call failing costs only the Tether markets.
 */
final class NobitexSource implements RateSource
{
    public const KEY = 'nobitex';

    private const NAME = 'نوبیتکس';

    private const URL = 'https://apiv2.nobitex.ir/market/stats';

    /** Its markets in Rial, by the catalog's currency. */
    private const SYMBOLS = ['USDT' => 'usdt-rls', 'USDC' => 'usdc-rls', 'BTC' => 'btc-rls', 'ETH' => 'eth-rls', 'TRX' => 'trx-rls', 'TON' => 'gram-rls', 'LTC' => 'ltc-rls', 'DOGE' => 'doge-rls'];

    /** What the symbols end in, by the unit the market counts in. */
    private const RIAL = 'rls';
    private const TETHER = 'usdt';

    /** The market a price in Tether is crossed with. */
    private const LEG = 'usdt-rls';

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
            description: 'قیمت رمزارزها در صرافی نوبیتکس: از بازار ریالی (مثل usdt-rls) که به تومان تبدیل می‌شود، یا از بازار تتری (مثل btc-usdt) که در قیمت تتر همان لحظه ضرب می‌شود. دلار، یورو و ارزهای خارجی دیگر را ندارد.',
            form: new Form(self::KEY, []),
            notes: ['کلید لازم ندارد. همه بازارهای ریالی با یک درخواست خوانده می‌شوند؛ اگر نماد تتری انتخاب کنید، یک درخواست دیگر هم فرستاده می‌شود.'],
            traits: ['sides' => array_map(static fn(RateSide $side): string => $side->value, RateSide::cases())],
        );
    }

    public function symbols(): array
    {
        return self::SYMBOLS;
    }

    public function quotes(array $values, array $symbols): array
    {
        $markets = $this->stats(self::RIAL);
        $leg = self::market($markets, Currency::USDT, self::LEG);
        $tether = array_filter($symbols, static fn(string $symbol): bool => str_ends_with($symbol, '-' . self::TETHER));
        if ($tether !== []) {
            try {
                $markets += $this->stats(self::TETHER);
            } catch (RateSourceException) {
                // The Rial markets stand; the Tether ones are left out, each a currency it gave nothing for.
            }
        }

        return Quotes::of(self::NAME, $symbols, static fn(Currency $currency, string $symbol): ?RateQuote => self::market($markets, $currency, $symbol, $leg));
    }

    /**
     * Every market counted in `$unit`, by its symbol.
     *
     * @return array<array-key, mixed>
     * @throws RateSourceException
     */
    private function stats(string $unit): array
    {
        [$status, $answer, $retryAfter] = RateHttp::get($this->http, self::NAME, self::URL, ['dstCurrency' => $unit]);
        if ($status === 429) {
            throw RateSourceException::limited(self::NAME, RateHttp::wait(is_array($answer) && isset($answer['backOff']) ? $answer['backOff'] : ($retryAfter !== '' ? $retryAfter : null)));
        }
        // Its own failure may come with HTTP 200.
        if ($status !== 200 || !is_array($answer) || ($answer['status'] ?? null) !== 'ok') {
            throw RateSourceException::refused(self::NAME, $status, is_array($answer) ? ($answer['message'] ?? $answer['code'] ?? null) : null);
        }
        $stats = $answer['stats'] ?? null;
        if (!is_array($stats) || ($stats !== [] && array_is_list($stats))) {
            throw RateSourceException::unreadable(self::NAME, 'no stats object');
        }

        return $stats;
    }

    /**
     * The market `$symbol` as Toman: of `$currency` («btc-…»), open, in Rial — or in Tether, crossed with `$leg`; null
     * when it is missing, closed, of another asset, in another unit, or without a price.
     *
     * @param array<array-key, mixed> $markets
     */
    private static function market(array $markets, Currency $currency, string $symbol, ?RateQuote $leg = null): ?RateQuote
    {
        $market = $markets[$symbol] ?? null;
        [$asset, $unit] = array_pad(explode('-', $symbol, 2), 2, '');
        if (!is_array($market) || ($market['isClosed'] ?? true) !== false || $asset !== strtolower($currency->unit())) {
            return null;
        }
        // bestBuy is the highest bid, bestSell the lowest ask.
        $quote = RateQuote::book($currency, $symbol, Decimal::of($market['latest'] ?? null), Decimal::of($market['bestBuy'] ?? null), Decimal::of($market['bestSell'] ?? null));

        return match (true) {
            $quote === null => null,
            $unit === self::RIAL => $quote->fromRial(),
            $unit === self::TETHER && $leg !== null && $currency !== Currency::USDT => $quote->crossed($leg),
            default => null,
        };
    }
}
