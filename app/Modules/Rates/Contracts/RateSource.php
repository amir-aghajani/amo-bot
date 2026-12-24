<?php

declare(strict_types=1);

namespace App\Modules\Rates\Contracts;

use App\Core\Drivers\Driver;
use App\Modules\Rates\DTO\RateQuote;
use App\Modules\Rates\Exceptions\RateSourceException;

/**
 * Where exchange rates are read from (Rates\Drivers): an exchange's or a price site's public API, or the owner's own
 * number (manual). A family of `rates.drivers` in bootstrap/container.php; its form is its own settings (tgju's address).
 * Only RateUpdater asks one — the task, the owner's «دریافت دوباره» and «تست» —, never a customer's request.
 */
interface RateSource extends Driver
{
    /**
     * The symbol it names each catalog currency by unless the owner names another, by currency code («USDT» =>
     * «USDTTMN»); a currency it has no market for is not in it.
     *
     * @return array<string, string>
     */
    public function symbols(): array;

    /**
     * One answer of the source (one call; Nobitex two), read as Toman per unit: a quote for each currency of `$symbols`
     * it priced — one in Tether or dollars crossed with the same answer's Tether or dollar, read by that currency's own
     * symbol here —; a currency it gave nothing for, or gave in a unit it does not know, is left out. Asked over HTTP
     * with short timeouts, no redirect followed and the answer capped (Drivers\RateHttp).
     *
     * @param array<string, mixed> $values Its form's values by field name (Form::values())
     * @param array<string, string> $symbols By currency code: every currency it is to read, by its symbol
     * @return list<RateQuote>
     * @throws RateSourceException when it gave no prices at all
     */
    public function quotes(array $values, array $symbols): array;
}
