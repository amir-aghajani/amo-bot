<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rewards\DTO\Given;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Users\Models\User;
use App\Support\Prices\PriceStyle;

/**
 * What came of a spin of the lucky wheel as the bot words it to its customer: under the wheel, as it stops
 * (Handlers\WheelHandler), or in a notice of its own, when its prize was settled later (CustomerNotifier).
 */
final class WheelResult
{
    public function __construct(private readonly BotTexts $texts) {}

    /** The prize given and where it went, or «پوچ»; amounts in `$style`, with when the next spin is (`$turn`). */
    public function won(User $customer, string $label, Given $given, PriceStyle $style, Html|string $turn = ''): string
    {
        $reward = $given->reward;
        $plan = $reward->plan === null ? '' : PremiumText::plan($reward->plan);
        $went = match ($reward->kind) {
            RewardKind::Nothing => null,
            RewardKind::Wallet => $this->texts->part(BotText::WheelGivenWallet, [
                'amount' => $style->format($reward->amount ?? '0'),
                'balance' => Messages::balance($customer->balance(), $style),
            ]),
            RewardKind::Traffic, RewardKind::Days => $this->texts->part(BotText::WheelGivenService, [
                'extra' => $reward->words($style),
                'client' => (string) $given->subscription?->shownAs(),
            ]),
            RewardKind::Plan => $given->order?->status === OrderStatus::Fulfilled
                ? $this->texts->part(BotText::WheelGivenPlan, ['plan' => $plan])
                : $this->texts->part(BotText::WheelGivenPlanPending, ['plan' => $plan, 'order' => (string) $given->order?->id]),
        };

        return $went === null
            ? $this->texts->render(BotText::WheelNothing, ['turn' => $turn])
            : $this->texts->render(BotText::WheelWon, ['prize' => $label, 'given' => $went, 'turn' => $turn]);
    }

    /** The prize was not given, and why; the spin does not count, its cost back when it had one (`$refunded`). */
    public function failed(string $label, string $reason, bool $refunded): string
    {
        return $this->texts->render(BotText::WheelFailed, [
            'prize' => $label,
            'reason' => $reason,
            'refund' => $refunded ? $this->texts->part(BotText::WheelRefunded) : '',
        ]);
    }
}
