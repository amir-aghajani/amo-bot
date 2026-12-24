<?php

declare(strict_types=1);

namespace App\Modules\Metering\Services;

use App\Core\Forms\Fields\Amount;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\Form;
use App\Modules\Bots\CurrentBot;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Settings\DeclaresSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * «پرداخت به ازای مصرف»'s rules (the `payg` group, each shop its own, off by default), and where a service stands by
 * them now.
 */
final class MeteringSettings implements DeclaresSettings
{
    /** The most the balance a service stops at, and the least charge, may be: Toman. */
    public const AMOUNT_MOST = '100000000';

    private readonly Toggle $enabled;
    private readonly Amount $stopBalance;
    private readonly Amount $leastCharge;
    private readonly Number $warnGb;
    private readonly Number $deleteAfterDays;

    public function __construct(private readonly Settings $settings)
    {
        $this->enabled = new Toggle('payg_enabled', 'payg.enabled', default: false);
        $this->stopBalance = new Amount('payg_stop_balance', 'payg.stop_balance', '0', label: 'موجودی خاموش شدن سرویس', min: '0', max: self::AMOUNT_MOST);
        $this->leastCharge = new Amount('payg_least_charge', 'payg.least_charge', '1000', label: 'کمترین مبلغ هر برداشت', min: '1', max: self::AMOUNT_MOST);
        $this->warnGb = new Number('payg_warn_gb', 'payg.warn_gb', default: 1, label: 'یادآوری کم شدن موجودی', min: 0, max: 1_000, unit: 'گیگابایت');
        $this->deleteAfterDays = new Number('payg_delete_after_days', 'payg.delete_after_days', default: 0, label: 'حذف سرویس خاموش‌شده', min: 0, max: 365, unit: 'روز');
    }

    public function groups(): array
    {
        return [new Form('payg', [$this->enabled, $this->stopBalance, $this->leastCharge, $this->warnGb, $this->deleteAfterDays])];
    }

    /**
     * Whether the shop — the current one, or the bot `$bot` (a list of several shops' plans) — has the sale of its usage
     * plans switched on; off, none is offered, and the services sold go on being charged.
     */
    public function enabled(?int $bot = null): bool
    {
        return $this->settings->read($this->enabled, $bot);
    }

    /**
     * Whether that shop's wallet is on as a way to pay: it is what pays for a usage plan's service, so none is sold while
     * it is switched off — and the services sold go on being charged. A query each time: a list asks it once a shop.
     */
    public function walletOn(?int $bot = null): bool
    {
        return PaymentMethod::walletOn($bot ?? CurrentBot::id());
    }

    /** Whether that shop sells its usage plans now: their sale switched on, and the wallet that pays for them. */
    public function sells(?int $bot = null): bool
    {
        return $this->enabled($bot) && $this->walletOn($bot);
    }

    /**
     * The balance (Toman, what the wallet can pay: an agent's credit counted) at or below which a usage service is
     * switched off on its panel; 0 by default.
     *
     * @return numeric-string
     */
    public function stopBalance(): string
    {
        return $this->settings->read($this->stopBalance);
    }

    /**
     * The least a wallet line of usage charges, in Toman: what is owed waits until it comes to this much (or the last
     * line is a day old, Meter::CHARGE_EVERY_SECONDS, or the balance would reach stopBalance()).
     *
     * @return numeric-string
     */
    public function leastCharge(): string
    {
        return $this->settings->read($this->leastCharge);
    }

    /** The low-balance reminder: told once the balance pays for fewer GB than this at the service's price; 0 — never. */
    public function warnGb(): int
    {
        return $this->settings->read($this->warnGb);
    }

    /** The days a service switched off for the balance is kept before it is deleted from its panel; 0 — kept. */
    public function deleteAfterDays(): int
    {
        return $this->settings->read($this->deleteAfterDays);
    }

    /**
     * Where the metered service stands (Meter::standsAt()) by the current shop's rules, `$spendable` what its customer's
     * wallet can pay now (User::spendable()).
     */
    public function stateOf(Subscription $service, string $spendable): MeterState
    {
        return Meter::standsAt($service, Money::normalize($spendable), $this->stopBalance(), $this->leastCharge());
    }

    /**
     * When the current shop deletes the metered service by itself: deleteAfterDays() after its customer's wallet switched
     * it off (Meter::offForBalanceSince()) — Tasks\RollupUsageTask deletes it then —, but one gone from its panel not while
     * it would be taken back (ProvisioningService::backUntil()); null while the shop keeps them, or while it is not off for
     * the wallet. `$left`: their wallet as a list worked it out (Meter::walletsLeft()).
     *
     * @param numeric-string|null $left
     */
    public function removesAt(Subscription $service, User $customer, ?string $left = null): ?Carbon
    {
        $days = $this->deleteAfterDays();
        $at = $days > 0 ? Meter::offForBalanceSince($service, $customer, $this->stopBalance(), $this->leastCharge(), $left)?->addDays($days) : null;

        return $at?->max(ProvisioningService::backUntil($service) ?? $at);
    }
}
