<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Telegram\Context;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Support\Input;
use App\Support\Prices\PriceCurrency;
use App\Support\Prices\PriceStyle;
use App\Support\Unit;

/**
 * A whole number typed at a step that awaits one — GB, days or devices to buy («۲۰ گیگ» is fine, Input::amountOf()), or
 * Toman to charge or send, read in the unit the bot's messages show it in («۸۸۰», «۸۸۰ هزار تومان»: PriceStyle::read())
 * —, read and judged the one way every such step does.
 */
final class TypedAmounts
{
    /** Said under the refusal of an amount of Rial that is no whole Toman (notWholeToman()), as the mini app says it. */
    public const NOT_WHOLE_TOMAN = 'رقم آخر مبلغ ریالی باید صفر باشد.';

    public function __construct(private readonly Buttons $buttons) {}

    /**
     * The number of `$unit` the customer typed — whole Toman for a price style —, while `$allowed` takes it; null after
     * replying `$refusal` (what may be typed) with «بازگشت» to `$back` — the step still awaits one. Another unit's word
     * («۲۰ روز» where GB are awaited) is refused as any text that is no amount; an amount of Rial that is no whole Toman
     * says why too (NOT_WHOLE_TOMAN).
     *
     * @param \Closure(int): bool $allowed
     */
    public function read(Context $ctx, Unit|PriceStyle $unit, \Closure $allowed, string $refusal, string $back): ?int
    {
        $typed = $ctx->update->text();
        $amount = $unit instanceof PriceStyle ? $unit->read($typed) : Input::amountOf($typed, $unit);
        if ($amount !== null && $allowed($amount)) {
            return $amount;
        }
        if ($amount === null && $unit instanceof PriceStyle && self::notWholeToman($unit, $typed)) {
            $refusal .= "\n" . self::NOT_WHOLE_TOMAN;
        }

        $ctx->reply($refusal, ['reply_markup' => $this->buttons->backOnly($back)]);

        return null;
    }

    /**
     * Whether `$typed`, refused in `$style`, is a count of Rial that is no whole Toman («۸۸۰۰۰۵»): only where every Rial
     * shows — Rial with no zero dropped; one dropping zeros shows whole Toman or more —, the same text read as Toman (the
     * style's zeros and unit, its currency swapped) coming to no multiple of ten. The mini app judges it alike
     * (resources/panel/src/apps/app/lib/prices.ts, notWholeToman()).
     */
    private static function notWholeToman(PriceStyle $style, ?string $typed): bool
    {
        if ($style->currency !== PriceCurrency::Rial || $style->zeros !== 0) {
            return false;
        }
        $toman = (new PriceStyle(PriceCurrency::Toman, $style->zeros, $style->unit))->read($typed);

        return $toman !== null && $toman % 10 !== 0;
    }
}
