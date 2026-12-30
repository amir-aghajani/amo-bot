<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Http\ApiController;
use App\Modules\Auth\Principal;
use App\Modules\Auth\PrincipalKind;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateStatus;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateSettings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The currencies a price may be written in, as a price form offers them (a plan's «ارز قیمت» and «قیمت ثابت ارزی», the
 * extras list's and the builder's currency), on both panels — the owner's rates («نرخ ارز») serve every shop: each with
 * whether its rate is usable now, why not — in the owner's words to the owner, plainly to an agent, whose rates are the
 * owner's to make —, and the pricing rate a price in it comes to Toman at; and the owner's rounding step. A form says
 * with them what a price comes to before it is saved; the save works it out itself.
 */
final class CurrenciesController extends ApiController
{
    /** A currency the owner has not switched on, as an agent reads it. */
    public const AGENT_OFF = 'این ارز را فروشگاه اصلی روشن نکرده است.';

    /** A currency whose rate is not usable now, as an agent reads it: the owner makes the rates («نرخ ارز»). */
    public const AGENT_WAITING = 'نرخ این ارز الان آماده نیست؛ نرخ‌ها را فروشگاه اصلی تنظیم می‌کند و تا آماده شود، چیزی به آن فروخته نمی‌شود.';

    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly RateSettings $settings,
    ) {}

    /** GET /currencies — Toman first, then the catalog in its order, usable or not */
    public function __invoke(Request $request, Response $response): Response
    {
        $owner = Principal::of($request)->kind === PrincipalKind::Owner;

        return $this->json($response, [
            'currencies' => array_map(fn(Currency $currency): array => $this->option($currency, $owner), Currency::catalog()),
            'rounding_step' => $this->settings->read()->roundingStep,
        ]);
    }

    /**
     * One currency as a form offers it. A rate held past the spike bound is usable (the accepted one stands): its state's
     * reason is not why it is unusable, so none is given while it is usable. Why not, to the `$owner` (the owner, or a bot
     * admin in the owner's seat) as the rates page says it; to anyone else plainly — the owner's own words («منتظر تایید
     * شماست») are not theirs.
     *
     * @return array<string, mixed>
     */
    private function option(Currency $currency, bool $owner): array
    {
        $usable = $this->rates->usable($currency);
        $state = $usable ? null : $this->rates->state($currency);
        $reason = match (true) {
            $state === null => null,
            $owner => $state->reason,
            $state->status === RateStatus::Off => self::AGENT_OFF,
            default => self::AGENT_WAITING,
        };

        return [
            'code' => $currency->value,
            'name' => $currency->title(),
            'symbol' => $currency->symbol(),
            'scale' => $currency->scale(),
            'usable' => $usable,
            'reason' => $reason,
            'pricing_rate' => $usable ? $this->rates->pricingRate($currency) : null,
        ];
    }
}
