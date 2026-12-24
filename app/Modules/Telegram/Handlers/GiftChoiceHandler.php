<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Update\CallbackData;

/**
 * A gift picked under a checkout whose offer lets the customer choose one («هدیه همراه خرید»):
 *   gift:{item}:{checkout} → the checkout drawn again with that gift in the place of the one picked of its offer
 * `{checkout}` is the checkout's own callback data, whose handler redraws it (Checkouts) and keeps the gift for it
 * (CheckoutScreen::picked()); one its offer no longer gives changes nothing, and the checkout is drawn as it is now.
 */
final class GiftChoiceHandler implements Handler
{
    public const PREFIX = 'gift:';

    public function __construct(
        private readonly Checkouts $checkouts,
        private readonly BotTexts $texts,
    ) {}

    /** The button picking the gift `$itemId` under the checkout `$checkout` (its callback data). */
    public static function pickCallback(int $itemId, string $checkout): string
    {
        return CallbackData::build(self::PREFIX, $itemId, $checkout);
    }

    public function handle(Context $ctx): void
    {
        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        $item = (int) array_shift($args);
        $checkout = implode(':', $args);
        if (!$this->checkouts->knows($checkout)) {
            $ctx->notUnderstood($this->texts->get(BotText::Unknown));

            return;
        }
        $this->checkouts->draw($ctx, $checkout, gift: $item);
    }
}
