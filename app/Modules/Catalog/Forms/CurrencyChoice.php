<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Forms;

use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\FieldType;
use App\Modules\Rates\Enums\Currency;
use App\Support\Input;

/**
 * «ارز قیمت» of a price list the bot settings keep (the shop's extras, the builder's tiers): a currency of the catalog
 * by its code (Rates\Enums\Currency), Toman (IRT) at first. Left out or blank it keeps its value. A change to a currency
 * whose rate is not usable now is refused with why (`$unusable`): nothing priced in it would sell. One kept that grows
 * unusable stays — what is priced in it waits for its rate. The list's prices are read in the currency the same save
 * leaves (sent()).
 *
 * @extends Field<string>
 */
final class CurrencyChoice extends Field
{
    public const REFUSED = 'ارز قیمت را از میان ارزهای «نرخ ارز» انتخاب کنید.';

    /** @param \Closure(Currency): ?string $unusable Why `$currency` may not be picked now, in the owner's words; null when it may */
    public function __construct(string $name, string $key, private readonly \Closure $unusable)
    {
        parent::__construct($name, $key, Currency::IRT->value);
    }

    public function type(): FieldType
    {
        return FieldType::Choice;
    }

    public function read(array $input, mixed $kept): string
    {
        $was = $this->cast($kept);
        $sent = Input::text($input, $this->name);
        if ($sent === '') {
            return $was;
        }
        $currency = Currency::tryFrom(strtoupper($sent)) ?? throw new FieldRefused(self::REFUSED);
        if ($currency->value !== $was) {
            $why = ($this->unusable)($currency);
            if ($why !== null) {
                throw new FieldRefused($why);
            }
        }

        return $currency->value;
    }

    public function cast(mixed $kept): string
    {
        return is_string($kept) && Currency::tryFrom($kept) !== null ? $kept : $this->default;
    }

    /**
     * The currency a save of its form reads the list's prices in: the one sent while it is a currency of the catalog,
     * else `$kept` (a refused one refuses the save itself).
     *
     * @param array<string, mixed> $input
     */
    public function sent(array $input, Currency $kept): Currency
    {
        $sent = $input[$this->name] ?? null;

        return is_string($sent) ? Currency::tryFrom(strtoupper(trim($sent))) ?? $kept : $kept;
    }
}
