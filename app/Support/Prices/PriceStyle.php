<?php

declare(strict_types=1);

namespace App\Support\Prices;

use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Unit;

/**
 * How a price is shown to a customer («نمایش قیمت»): in Toman or Rial, so many trailing zeros dropped, and the words
 * after the number the admin's («۸۸۰ ت», «۸۸۰ هزار تومان»). Amounts stay kept in Toman — a style only shows them —, and
 * what a customer types is read in the unit they are shown (read()). Digit strings throughout, never a float: the panel's
 * mirror (resources/panel/src/lib/prices.ts) agrees byte for byte, both held to tests/Fixtures/prices.json.
 */
final readonly class PriceStyle
{
    /** The most trailing zeros a style drops, and the longest unit (characters). */
    public const ZEROS_MAX = 6;
    public const UNIT_MAX = 16;

    /** Between a number, its scale and its word: spaces or a zero-width non-joiner, as Input::amountOf() reads them. */
    private const GAP = '[\s\x{200C}]*';

    /** The words a customer writes after an amount of Rial, as read() lowers them. */
    private const RIAL_WORDS = 'ریال|rial|irr';

    public PriceCurrency $currency;
    public int $zeros;
    public string $unit;

    /** @throws \LogicException for zeros or a unit out of bounds — a style is checked where it is typed (PriceSettings) */
    public function __construct(PriceCurrency $currency, int $zeros, string $unit)
    {
        $unit = trim($unit);
        if ($zeros < 0 || $zeros > self::ZEROS_MAX || mb_strlen($unit) > self::UNIT_MAX) {
            throw new \LogicException("A price style drops 0 to 6 zeros and has a unit of up to 16 characters, not {$zeros} and \"{$unit}\".");
        }
        $this->currency = $currency;
        $this->zeros = $zeros;
        $this->unit = $unit;
    }

    /** Full Toman, «۱۲۰٬۰۰۰ تومان»: what Money::format() shows. */
    public static function canonical(): self
    {
        return new self(PriceCurrency::Toman, 0, Money::UNIT);
    }

    /**
     * A style as toArray() gave it, or as a client or a row sent it — or, when any field of it is not right, `$fallback`
     * whole (canonical() by default): never a style mixed field by field, whose zeros could stand under another unit.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data, ?self $fallback = null): self
    {
        $currency = is_string($data['currency'] ?? null) ? PriceCurrency::tryFrom($data['currency']) : null;
        $zeros = Input::integerOf($data['zeros'] ?? null);
        $unit = $data['unit'] ?? null;
        $fits = is_string($unit) && mb_check_encoding($unit, 'UTF-8') && mb_strlen(trim($unit)) <= self::UNIT_MAX && preg_match('/[\x00-\x1F\x7F]/', trim($unit)) !== 1;
        if ($currency === null || $zeros === null || $zeros > self::ZEROS_MAX || !$fits) {
            return $fallback ?? self::canonical();
        }

        return new self($currency, $zeros, $unit);
    }

    /** An amount of Toman as the style shows it: «۸۸۰ ت», «۸۸۰٫۵ هزار تومان»; the number alone when it has no unit. */
    public function format(string|int|float $toman): string
    {
        $number = $this->number($toman);
        if ($this->unit === '') {
            return $number;
        }

        // A Latin unit is isolated, so right-to-left text keeps the number before it.
        return preg_match('/[A-Za-z]/', $this->unit) === 1 ? Text::isolated("{$number} {$this->unit}") : "{$number} {$this->unit}";
    }

    /**
     * The number alone, «۸۸۰», for where the unit stands apart: the whole Toman as Money rounds it, in the style's currency,
     * its last `zeros` digits split off as a fraction with its trailing zeros dropped — never rounded —, grouped by three.
     * Below zero a leading «-», as Persian::number() writes it; zero is «۰».
     */
    public function number(string|int|float $toman): string
    {
        $whole = Money::digits($toman);
        $digits = bcmul(ltrim($whole, '-'), (string) $this->currency->factor(), 0);
        $length = strlen($digits);
        $integer = $length > $this->zeros ? substr($digits, 0, $length - $this->zeros) : '0';
        $fraction = $this->zeros === 0 ? '' : rtrim(str_pad(substr($digits, -$this->zeros), $this->zeros, '0', STR_PAD_LEFT), '0');
        $shown = preg_replace('/(?<=[0-9])(?=(?:[0-9]{3})+\z)/', '٬', $integer) . ($fraction === '' ? '' : '٫' . $fraction);

        return (str_starts_with($whole, '-') && $digits !== '0' ? '-' : '') . Persian::digits($shown);
    }

    /**
     * What a customer typed, as whole Toman: NUMBER [SCALE] [WORD] — Persian or Arabic digits, thousands set apart by «,»
     * «٬» «،» «'» or spaces; «هزار» or «میلیون»; the style's unit (tried first, before any scale or word), a word of Toman
     * (Unit::Toman) or of Rial; direction marks dropped. A number alone or with the unit counts in the unit shown —
     * × 10^zeros of the style's currency —; a scale, or a word of Toman or Rial that is not the unit, counts absolutely in
     * the currency it names («۲۰۰٬۰۰۰ تومان» is 200,000 Toman in any style whose unit is not «تومان»: a slip lands under a
     * flow's least, not a thousand times over it). A fraction after «.» or «٫»: with an absolute word, «.0» or «.00»
     * alone; else at most `zeros` digits where the style scales, «.0» or «.00» alone where it does not, as
     * Input::amountOf() reads them. Null for anything else: a fraction of a Toman, two numbers, any other word, a sign,
     * more than twelve digits, more than Input::AMOUNT_MOST. Each flow bounds it further.
     */
    public function read(mixed $typed): ?int
    {
        $text = self::normalized($typed);
        $number = '(' . Input::WHOLE . ')(?:\.([0-9]+))?' . self::GAP;
        $scale = '(' . implode('|', array_keys(Unit::Toman->scales())) . ')' . self::GAP;
        $unit = $this->unitPattern();

        // The unit alone first — «۸۸۰ هزار تومان» is that unit's 880 —, then a scale with a word of a currency, which
        // names its currency even where it is the unit too, and last a scale before a unit that is none («۸۸۰ هزار T»).
        if ($unit !== null && preg_match('/^' . $number . '(?:' . $unit . ')\z/u', $text, $match) === 1) {
            return $this->toman($match[1], $match[2] ?? '', '', null);
        }
        if (preg_match('/^' . $number . '(?:' . $scale . ')?(?:(' . Unit::Toman->words() . ')|(' . self::RIAL_WORDS . '))?\z/u', $text, $match) === 1) {
            $named = match (true) {
                ($match[4] ?? '') !== '' => PriceCurrency::Toman,
                ($match[5] ?? '') !== '' => PriceCurrency::Rial,
                default => null,
            };

            return $this->toman($match[1], $match[2] ?? '', $match[3] ?? '', $named);
        }
        if ($unit !== null && preg_match('/^' . $number . $scale . '(?:' . $unit . ')\z/u', $text, $match) === 1) {
            return $this->toman($match[1], $match[2], $match[3], null);
        }

        return null;
    }

    /**
     * Whether the style shows every amount exactly as full Toman does («۸۸۰٬۰۰۰ تومان»): Toman with no zero dropped, or
     * Rial with one, under the unit «تومان». Where it does not, what moves money shows the full Toman beside it.
     */
    public function showsFullToman(): bool
    {
        return $this->zeros === strlen((string) $this->currency->factor()) - 1 && $this->unit === Money::UNIT;
    }

    /** @return array{currency: string, zeros: int, unit: string} */
    public function toArray(): array
    {
        return ['currency' => $this->currency->value, 'zeros' => $this->zeros, 'unit' => $this->unit];
    }

    /**
     * read()'s number in Toman: `$scale` («هزار», «میلیون») or a word of a currency, `$named` (not the unit: read() tries
     * that first), counts absolutely in the currency it names (else the style's); anything else is × 10^zeros of the
     * style's currency. Each a power of ten, so the decimal point is moved on the digits; null for a fraction read() does
     * not take (with a word alone, or where the style shows Toman digits, any but «.0» and «.00», as Input::amountOf() —
     * «880.000» is no 880 —; else more digits than its zeros), a fraction of a Toman left, or more than AMOUNT_MOST.
     */
    private function toman(string $whole, string $fraction, string $scale, ?PriceCurrency $named): ?int
    {
        $whole = str_replace([',', ' '], '', $whole);
        $absolute = $scale === '' && $named !== null;
        $scales = $this->currency !== PriceCurrency::Toman || $this->zeros > 0;
        if (strlen($whole) > 12 || ($fraction !== '' && (!$absolute && $scales ? strlen($fraction) > $this->zeros : preg_match('/^0{1,2}\z/', $fraction) !== 1))) {
            return null;
        }
        [$currency, $shift] = match (true) {
            $scale !== '' => [$named ?? $this->currency, strlen((string) Unit::Toman->scales()[$scale]) - 1],
            $named !== null => [$named, 0],
            default => [$this->currency, $this->zeros],
        };
        $point = strlen($whole) + $shift - (strlen((string) $currency->factor()) - 1);

        $digits = $whole . $fraction;
        if ($point < 0) {
            $digits = str_repeat('0', -$point) . $digits;
            $point = 0;
        }
        $digits = str_pad($digits, $point, '0');
        if (trim(substr($digits, $point), '0') !== '') {
            return null;
        }
        $toman = ltrim(substr($digits, 0, $point), '0');

        return strlen($toman) <= strlen((string) Input::AMOUNT_MOST) && (int) $toman <= Input::AMOUNT_MOST ? (int) $toman : null;
    }

    /**
     * The style's unit as read() matches it — its words apart as typed text may hold them —; null for none. A unit that
     * starts with a figure («۱۰۰۰») stands apart from the number, so it never takes a bare number's last digits.
     */
    private function unitPattern(): ?string
    {
        $words = preg_split('/[\s\x{200C}]+/u', self::normalized($this->unit), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return null;
        }

        return (preg_match('/^[0-9.,]/', $words[0]) === 1 ? '[\s\x{200C}]' : '') . implode(self::GAP, array_map(static fn(string $word): string => preg_quote($word, '/'), $words));
    }

    /**
     * Typed text as read() matches it: Input::numberOf()'s — the isolates format() puts around a Latin unit dropped with
     * every direction mark, so a price copied from a message reads back —, «ي» and «ك» as «ی» and «ک», «'» a comma, Latin
     * in lower case.
     */
    private static function normalized(mixed $typed): string
    {
        return strtolower(str_replace("'", ',', Persian::letters(Input::numberOf($typed))));
    }
}
