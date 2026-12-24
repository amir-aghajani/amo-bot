<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Update\CallbackData;

/**
 * «🏷 کد تخفیف دارم» under a discountable checkout:
 *   dcode:a:{checkout}        → the code awaited (state `dcode`); one that holds redraws the checkout with it, one that
 *                               does not is said why and another is awaited. Over «بازگشت», a button for each code the
 *                               customer was given with their purchases for themselves (DiscountCodes::ownOf())
 *   dcode:o:{code id}:{checkout} → one of those applied; one that does not hold there is said why in a popup
 *   dcode:x:{checkout}        → the code removed, the checkout redrawn
 * `{checkout}` is the checkout's own callback data, whose handler redraws it (Checkouts). Wrong codes count against the
 * customer's budget (DiscountCodes::tried()), so codes cannot be guessed.
 */
final class DiscountCodeHandler implements Handler
{
    public const PREFIX = 'dcode:';
    public const STATE = 'dcode';

    private const ASK = 'a';
    private const REMOVE = 'x';
    private const OWN = 'o';

    /** At most this many of the customer's own codes to tap, the soonest to end; any other is typed. */
    private const OWN_MOST = 8;

    public function __construct(
        private readonly Checkouts $checkouts,
        private readonly CheckoutScreen $screen,
        private readonly DiscountCodes $codes,
        private readonly BotTexts $texts,
        private readonly PriceDisplay $prices,
    ) {}

    /** «🏷 کد تخفیف دارم» under the checkout `$checkout` (its callback data). */
    public static function askCallback(string $checkout): string
    {
        return CallbackData::build(self::PREFIX, self::ASK, $checkout);
    }

    /** «❌ حذف کد تخفیف» under the checkout `$checkout`. */
    public static function removeCallback(string $checkout): string
    {
        return CallbackData::build(self::PREFIX, self::REMOVE, $checkout);
    }

    public function handle(Context $ctx): void
    {
        if (!$ctx->update->isCallback()) {
            $this->checkouts->typed($ctx, BotText::DiscountCodeRefused, fn(string $checkout, string $code) => $this->typed($ctx, $checkout, $code));

            return;
        }

        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        $action = array_shift($args);
        $own = $action === self::OWN ? (int) array_shift($args) : 0;
        $checkout = implode(':', $args);

        match (true) {
            !$this->checkouts->knows($checkout) => $ctx->notUnderstood($this->texts->get(BotText::Unknown)),
            $action === self::ASK => $this->ask($ctx, $checkout),
            $action === self::OWN => $this->own($ctx, $checkout, $own),
            $action === self::REMOVE => $this->remove($ctx, $checkout),
            default => $ctx->notUnderstood($this->texts->get(BotText::Unknown)),
        };
    }

    /** The code awaited, the customer's own a tap each — a friend's is not theirs to use (DiscountCodes::gift()). */
    private function ask(Context $ctx, string $checkout): void
    {
        $style = $this->prices->buttons();
        $own = array_map(fn(DiscountCode $code): array => InlineKeyboard::callback($this->texts->render(BotText::DiscountCodeOwnButton, [
            'gift_discount' => DiscountCodes::own($code, $style)['words'],
            'gift_code' => $code->code,
        ]), CallbackData::build(self::PREFIX, self::OWN, $code->id, $checkout)), array_slice($this->theirs($ctx), 0, self::OWN_MOST));

        $this->checkouts->ask($ctx, self::STATE, $checkout, BotText::DiscountCodeAsk, $own === [] ? '' : $this->texts->part(BotText::DiscountCodeOwn), $own);
    }

    /**
     * One of the customer's own codes tapped: the checkout drawn again with it, or — not good for this order, or good for
     * none any more — why, in a popup, the code still awaited.
     */
    private function own(Context $ctx, string $checkout, int $id): void
    {
        $code = array_values(array_filter($this->theirs($ctx), static fn(DiscountCode $code): bool => $code->id === $id))[0] ?? null;
        try {
            $this->checkouts->draw($ctx, $checkout, $code->code ?? throw new DiscountCodeRefusedException(DiscountCodes::NOT_FOUND));
        } catch (DiscountCodeRefusedException $e) {
            $ctx->answer($e->getMessage(), alert: true);
        }
    }

    /** @return list<DiscountCode> The codes given to the customer for themselves that are still good, soonest to end first */
    private function theirs(Context $ctx): array
    {
        return array_values(array_filter($this->codes->ownOf($ctx->user), static fn(DiscountCode $code): bool => $code->user_id !== null));
    }

    /** The code taken off: the checkout drawn again without it. */
    private function remove(Context $ctx, string $checkout): void
    {
        $this->screen->keepCode($ctx, $checkout, null);
        $this->checkouts->draw($ctx, $checkout);
    }

    /**
     * State `dcode`: the code typed — the checkout drawn again with it, as a new message — judged against the
     * customer's budget of wrong codes.
     */
    private function typed(Context $ctx, string $checkout, string $code): void
    {
        if ($code === '') {
            throw new DiscountCodeRefusedException(DiscountCodes::NOT_FOUND);
        }
        $this->codes->tried($ctx->user, fn() => $this->checkouts->draw($ctx, $checkout, $code));
    }
}
