<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Rewards\DTO\Spun;
use App\Modules\Rewards\Enums\WheelRefusal;
use App\Modules\Rewards\Exceptions\WheelRefusedException;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Rewards\Services\LuckyWheel;
use App\Modules\Rewards\Services\WheelSettings;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\OwedMessage;
use App\Modules\Telegram\Notifications\OwedMessages;
use App\Modules\Telegram\Notifications\WheelResult;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Update\CallbackData;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Support\Carbon;

/**
 * «🎡 گردونه شانس»: home() shows the prizes, the cost and «🎡 بچرخان» (or when the next spin is), and the chat waits on
 * that one spin at that cost (STATE). `wheel:spin:<cost>` claims it, so a second tap spins nothing, and spins it through
 * Rewards\Services\LuckyWheel, which refuses a cost other than the button's. It answers at once, in one message: the
 * wheel's slices with the one it landed on marked, and what came of it under them. There is no animation: a handler never
 * sleeps, since under bot:poll every other chat would wait. A spin refused before anything was spent says why (too soon, a
 * short wallet, off, nothing to win).
 */
final class WheelHandler implements Handler
{
    public const PREFIX = 'wheel:';

    private const SPIN = 'spin';

    /** The chat's state while the wheel is on screen with «بچرخان», the cost it shows after it. */
    private const STATE = 'wheel.spin.';

    public function __construct(
        private readonly LuckyWheel $wheel,
        private readonly WheelSettings $settings,
        private readonly MainMenu $menu,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly WheelResult $results,
        private readonly PriceDisplay $prices,
        private readonly OwedMessages $owed,
    ) {}

    public function handle(Context $ctx): void
    {
        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        if (($args[0] ?? '') === self::SPIN) {
            $this->spin($ctx, $args[1] ?? '');

            return;
        }

        $this->home($ctx);
    }

    /** The menu's «🎡 گردونه شانس»: the slices, the cost, and «بچرخان» — or when the next spin is. */
    public function home(Context $ctx): void
    {
        $ctx->session->clear();
        try {
            $state = $this->wheel->state($ctx->user);
        } catch (WheelRefusedException $e) {
            $this->menu->screen($ctx, $this->refusal($e->reason));

            return;
        }
        if ($state->prizes === []) {
            $this->menu->screen($ctx, $this->texts->get(BotText::WheelEmpty));

            return;
        }

        $lines = array_map(fn(WheelPrize $prize): Html => $this->texts->part(BotText::WheelPrizeLine, ['prize' => $prize->label]), $state->prizes);
        $every = Messages::duration($state->cooldownHours);
        $text = $this->texts->render(BotText::WheelScreen, [
            'prizes' => Html::lines(...$lines),
            'cost' => $state->cost > 0
                ? $this->texts->part(BotText::WheelCost, ['amount' => $this->prices->messages()->format($state->cost), 'every' => $every])
                : $this->texts->part(BotText::WheelFree, ['every' => $every]),
            'turn' => $this->turn($state->nextAt),
        ]);
        $keyboard = null;
        if ($state->nextAt === null) {
            $ctx->session->enter(self::STATE . $state->cost);
            $keyboard = InlineKeyboard::make()->row(InlineKeyboard::callback($this->texts->get(BotText::WheelSpinButton), CallbackData::build(self::PREFIX, self::SPIN, $state->cost), 'success'));
        }

        $this->menu->screen($ctx, $text, $keyboard);
    }

    /**
     * `wheel:spin:<cost>`: the wheel turned at the cost its screen showed and what came of it — or why it did not turn. A
     * second tap, or a button of a screen the chat left (one drawn before the button named a cost too), turns nothing: too
     * soon is said so, else the wheel is shown as it now is, to spin from.
     */
    private function spin(Context $ctx, string $cost): void
    {
        if (!ctype_digit($cost) || !$ctx->session->claim(self::STATE . $cost)) {
            $ctx->session->clear();
            $next = $this->wheel->nextSpinAt($ctx->user);
            $next === null ? $this->changed($ctx) : $this->tooSoon($ctx, $next);

            return;
        }
        try {
            $spun = $this->wheel->spin($ctx->user, shown: (int) $cost);
        } catch (WheelRefusedException $e) {
            $this->refused($ctx, $e);

            return;
        }

        $ctx->done();
        $words = BotTexts::paragraphs($this->landing($spun), $this->result($ctx, $spun));
        $back = ['reply_markup' => $this->buttons->backOnly(MainMenu::WHEEL)];
        $this->owed->tell($ctx, OwedMessage::words($words), static fn(): ?int => $ctx->edit($words, $back), $this->texts->get(BotText::DoneUnsent), $back);
    }

    /** A spin refused before anything was spent on it. */
    private function refused(Context $ctx, WheelRefusedException $e): void
    {
        $style = $this->prices->messages();
        match ($e->reason) {
            WheelRefusal::TooSoon => $this->tooSoon($ctx, $e->nextAt ?? now()),
            WheelRefusal::Repriced => $this->changed($ctx),
            WheelRefusal::Short => $ctx->edit($this->texts->render(BotText::WheelShort, [
                'amount' => $style->format($this->settings->cost()),
                'missing' => $style->format(Money::subtract($this->settings->cost(), $e->balance ?? '0')),
            ]), ['reply_markup' => InlineKeyboard::make()->row($this->buttons->topUp())->row($this->buttons->back(MainMenu::WHEEL))->build()]),
            default => $ctx->edit($this->refusal($e->reason), ['reply_markup' => $this->buttons->backOnly(MainMenu::WHEEL)]),
        };
    }

    private function tooSoon(Context $ctx, Carbon $next): void
    {
        $ctx->answer($this->texts->render(BotText::WheelTooSoon, ['left' => self::left($next)]), alert: true);
    }

    /** The screen the button was on is no longer the wheel's: said, and the wheel as it now is. */
    private function changed(Context $ctx): void
    {
        $ctx->answer($this->texts->get(BotText::WheelChanged), alert: true);
        $this->home($ctx);
    }

    /** The wheel's slices, one a line, the one it landed on marked. */
    private function landing(Spun $spun): Html
    {
        $lines = [];
        foreach ($spun->slices as $index => $label) {
            $lines[] = $this->texts->part($index === $spun->landed ? BotText::WheelSliceCurrent : BotText::WheelSlice, ['prize' => $label]);
        }

        return Html::lines(...$lines);
    }

    /** What came of the spin, with when the next one is. */
    private function result(Context $ctx, Spun $spun): string
    {
        $label = $spun->spin->label;
        if ($spun->unsure()) {
            return $this->texts->render(BotText::WheelUnsure, ['prize' => $label, 'turn' => $this->turn($this->wheel->nextSpinAt($ctx->user))]);
        }
        if ($spun->given === null) {
            return $this->results->failed($label, (string) $spun->failure, $spun->refunded);
        }

        return $this->results->won($ctx->user, $label, $spun->given, $this->prices->messages(), $this->turn($this->wheel->nextSpinAt($ctx->user)));
    }

    /** When the next spin is — or nothing, while one may spin now. */
    private function turn(?Carbon $at): Html|string
    {
        return $at === null ? '' : $this->texts->part(BotText::WheelNext, ['when' => Persian::date($at, withTime: true), 'left' => self::left($at)]);
    }

    private function refusal(WheelRefusal $reason): string
    {
        return $this->texts->get(match ($reason) {
            WheelRefusal::Off => BotText::WheelOff,
            WheelRefusal::BuyersOnly => BotText::WheelBuyersOnly,
            default => BotText::WheelEmpty,
        });
    }

    /** The time until `$at` worded for the customer: «۴۵ دقیقه», «۵ ساعت», «۱ روز و ۶ ساعت». */
    private static function left(Carbon $at): string
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($at, absolute: true) / 60));

        return $minutes < 60 ? Persian::minutes($minutes) : Messages::duration((int) ceil($minutes / 60));
    }
}
