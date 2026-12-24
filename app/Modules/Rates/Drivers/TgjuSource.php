<?php

declare(strict_types=1);

namespace App\Modules\Rates\Drivers;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Fields\Url;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Rates\Contracts\RateSource;
use App\Modules\Rates\DTO\RateQuote;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Exceptions\RateSourceException;
use App\Modules\Rates\Support\Decimal;
use App\Support\LocalTime;
use GuzzleHttp\ClientInterface;

/**
 * tgju-live-prices-api (github.com/sabernoori/tgju-live-prices-api): a server the owner runs themselves that reads
 * tgju.org's prices — no public address, so its own (`base_url`) is its form. One call, `/api/prices?symbols=…`. An item
 * is priced in Toman (unit «تومان»: the server has divided tgju's Rial by ten already) or in dollars («دلار»: a coin's
 * price in Tether's dollars, crossed with the same answer's Tether in Toman — always the item `crypto-tether-toman`,
 * never the cash dollar, which is another market); another unit, or an item the server marks stale, suspicious or in
 * error, is no price — and an answer of its demo mode (made-up prices) or one not `success` is none at all. A time it
 * gives is read in UTC; one past what the shop keeps is none.
 */
final class TgjuSource implements RateSource
{
    public const KEY = 'tgju';

    private const NAME = 'tgju';

    /** The units it prices in, as it words them. */
    private const TOMAN = 'تومان';
    private const DOLLAR = 'دلار';

    /** Its items priced in Toman, by the catalog's currency. */
    private const SYMBOLS = [
        'USD' => 'price_dollar_rl', 'EUR' => 'price_eur', 'GBP' => 'price_gbp', 'AED' => 'price_aed', 'TRY' => 'price_try',
        'USDT' => 'crypto-tether-toman', 'BTC' => 'crypto-bitcoin-toman',
    ];

    /** The item a price in dollars is crossed with: Tether in Toman. */
    private const LEG = 'crypto-tether-toman';

    /** A moment as it writes one (ISO 8601). */
    private const MOMENT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/D';

    public function __construct(private readonly ClientInterface $http) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'tgju (سرور خودتان)',
            description: 'قیمت‌های سایت tgju.org از سروری که برنامه متن‌باز tgju-live-prices-api را روی آن راه‌اندازی کرده‌اید: دلار، یورو، پوند، درهم، لیر، تتر و بیت‌کوین به تومان. رمزارزی که قیمتش به دلار است، در قیمت تتر همان لحظه ضرب می‌شود، نه در دلار بازار آزاد.',
            form: new Form(self::KEY, [
                new Url(
                    'base_url',
                    'base_url',
                    '',
                    label: 'آدرس سرور tgju',
                    refusal: 'آدرس سرور tgju را کامل بنویسید، مثل https://prices.example.com',
                    required: true,
                    max: 255,
                    credentials: 'آدرس سرور tgju نباید نام کاربری یا رمز داشته باشد.',
                    spec: new FieldSpec('آدرس سرور tgju', hint: 'آدرس سروری که tgju-live-prices-api روی آن کار می‌کند؛ این سرور را خودتان راه‌اندازی می‌کنید. اگر در حالت نمایشی (DEMO_MODE) باشد، قیمت‌هایش پذیرفته نمی‌شود.', placeholder: 'https://prices.example.com', ltr: true),
                ),
            ]),
            notes: ['سرویس عمومی ندارد؛ فقط با آدرس سرور خودتان کار می‌کند.'],
            traits: ['sides' => ['last']],
        );
    }

    public function symbols(): array
    {
        return self::SYMBOLS;
    }

    public function quotes(array $values, array $symbols): array
    {
        $base = is_string($values['base_url'] ?? null) ? rtrim($values['base_url'], '/') : '';
        if ($base === '') {
            throw RateSourceException::unset(self::NAME, 'آدرس سرور');
        }
        // One call takes 40 items at most: the catalog's currencies and the Tether item are well within it.
        $asked = array_unique([self::LEG, ...array_values($symbols)]);

        [$status, $answer, $retryAfter] = RateHttp::get($this->http, self::NAME, $base . '/api/prices', ['symbols' => implode(',', $asked)]);
        if ($status === 429) {
            throw RateSourceException::limited(self::NAME, RateHttp::wait($retryAfter !== '' ? $retryAfter : null));
        }
        if ($status !== 200 || !is_array($answer) || ($answer['success'] ?? null) !== true) {
            throw RateSourceException::refused(self::NAME, $status, is_array($answer) ? ($answer['error'] ?? null) : null);
        }
        // Its demo mode makes prices up.
        if (($answer['demoMode'] ?? false) !== false) {
            throw new RateSourceException('سرور tgju در حالت نمایشی (DEMO_MODE) است و قیمت‌هایش ساختگی است؛ حالت نمایشی را در آن خاموش کنید.', 'tgju answered in its demo mode');
        }
        $items = $answer['data'] ?? null;
        if (!is_array($items) || ($items !== [] && array_is_list($items))) {
            throw RateSourceException::unreadable(self::NAME, 'no data object');
        }

        $tether = self::item($items, Currency::USDT, self::LEG);
        $leg = $tether !== null && $tether[1] === self::TOMAN ? $tether[0] : null;

        return Quotes::of(self::NAME, $symbols, static function (Currency $currency, string $symbol) use ($items, $leg): ?RateQuote {
            [$quote, $unit] = self::item($items, $currency, $symbol) ?? [null, null];

            return match (true) {
                $quote === null => null,
                $unit === self::TOMAN => $quote,
                $unit === self::DOLLAR && $leg !== null && $currency !== Currency::USDT && $currency !== Currency::USD => $quote->crossed($leg),
                default => null,
            };
        });
    }

    /**
     * The item `$symbol` and the unit it is priced in; null when it is missing, the server marks it stale, suspicious or
     * in error, or it has no price.
     *
     * @param array<array-key, mixed> $items
     * @return array{RateQuote, string}|null
     */
    private static function item(array $items, Currency $currency, string $symbol): ?array
    {
        $item = $items[$symbol] ?? null;
        if (!is_array($item) || !empty($item['stale']) || !empty($item['suspicious']) || !empty($item['error'])) {
            return null;
        }
        $price = Decimal::of($item['value'] ?? null);
        if ($price === null || !is_string($item['unit'] ?? null)) {
            return null;
        }

        return [RateQuote::single($currency, $symbol, $price, self::moment($item['updatedAt'] ?? null)), trim($item['unit'])];
    }

    /** When the server says tgju priced it, in UTC; null for what is no moment, or one past what the shop keeps. */
    private static function moment(mixed $at): ?\DateTimeImmutable
    {
        if (!is_string($at) || preg_match(self::MOMENT, $at) !== 1) {
            return null;
        }

        try {
            $moment = (new \DateTimeImmutable($at))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        return LocalTime::tooLate($moment) ? null : $moment;
    }
}
