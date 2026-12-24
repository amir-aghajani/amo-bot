<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\DTO\EarlyGifts;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Support\Persian;
use App\Support\Prices\PriceStyle;

/**
 * «هدیه همراه خرید» as the bot words it to a customer, a line for each offer or gift: what a plan brings under its
 * details (ofPlan()), what the order does under its checkout (ofOrder()), and what it gave — or why not — under its
 * delivery (given()), amounts in the message style given. Before the order an offer's line starts with its name, as a
 * sale's does; the delivery, a card's caption, says the gifts alone. A gift's own words are GiftLine's, the website's too; a
 * wording the admin emptied leaves its line out, and with no line left there is no paragraph (''). What a message has no
 * room for is counted (GiftsMore): one over Telegram's length would not be sent at all.
 */
final class GiftLines
{
    private const BULLET = '• ';

    /** The most the lines of a paragraph show, visible characters. */
    private const MOST = 2000;

    /** The most the gifts of one line do. */
    private const LINE = 700;

    /** The most those of an early renewal do: a service's screen and its reminder say much else. */
    private const EARLY = 1200;

    /** Room kept for what comes under the gifts: in a plan's details, the paragraph's title and the servers to pick. */
    private const UNDER_PLAN = 200;

    /** In a checkout, its title, the plan's note, what a renewal replaces and the ways to pay. */
    private const UNDER_CHECKOUT = 900;

    public function __construct(private readonly BotTexts $texts) {}

    /**
     * What buying the plan brings, for its details (`$text`, which has room for so much of it): the gifts every server it
     * can be picked on promises (`$promises`), then those only some of them do (the checkout says which: every server's
     * names its own) — of an offer that gives all its gifts, each where it belongs —, with when an offer ends and that it
     * is a first purchase's alone, as that is where the customer weighs it.
     *
     * @param array<int, GiftPromise> $promises By server
     */
    public function ofPlan(array $promises, PriceStyle $style, string $text): Html
    {
        $offers = [];
        foreach ($promises as $promise) {
            foreach ($promise->deals as $deal) {
                $offers[$deal->offerId][] = $deal;
            }
        }
        // The shop's order, whichever server names an offer first.
        ksort($offers);
        $everywhere = $somewhere = [];
        foreach ($offers as $deals) {
            [$shared, $others] = self::shared($deals, count($deals) === count($promises));
            $everywhere = [...$everywhere, ...array_map(fn(GiftDeal $deal): string => $this->offered($deal, $style), $shared)];
            $somewhere = [...$somewhere, ...array_map(fn(GiftDeal $deal): string => $this->offered($deal, $style), $others)];
        }
        $all = $this->under(BotText::PlanGifts, $everywhere, room: self::roomUnder($text, self::UNDER_PLAN));

        return Html::of(BotTexts::paragraphs($all, $this->under(BotText::PlanGiftsSomeServers, $somewhere, room: self::roomUnder($text . $all, self::UNDER_PLAN))));
    }

    /**
     * What the order of this checkout (`$text`, which has room for so much of it) brings: the gift picked of a choice, each
     * to pick from being a button under it.
     */
    public function ofOrder(GiftPromise $promise, PriceStyle $style, string $text): Html|string
    {
        return $this->under(BotText::CheckoutGifts, array_map(fn(GiftDeal $deal): string => match (true) {
            $deal->mode === GiftMode::Choice && count($deal->lines) > 1 => $this->named(BotText::CheckoutGiftPicked, $deal, $deal->certain(), $style),
            default => $this->deal($deal, $style),
        }, $promise->deals), room: self::roomUnder($text, self::UNDER_CHECKOUT));
    }

    /** What renewing a service early brings, with the moment it must be by: RenewEarlyGifts. */
    public function early(EarlyGifts $gifts, PriceStyle $style): Html|string
    {
        return $this->under(BotText::RenewEarlyGifts, array_map(fn(GiftDeal $deal): string => $this->deal($deal, $style), $gifts->promise->deals), ['date' => Persian::date($gifts->until, withTime: true)], self::EARLY);
    }

    /**
     * What came of the gifts of a delivered order, for its message: the days, traffic and devices as gone on the service —
     * devices from its next period, where the renewal's own wait for it —; wallet credit; a code under a tap that copies
     * it, with its end and whom it is for; what a lucky box came to; a free service, whose card comes next; one not given
     * yet, as on its way; one not given, with why. Nothing of one its refund took back. For a free service that is itself
     * a gift: whose.
     */
    public function given(Order $order, PriceStyle $style): Html|string
    {
        if ($order->pricing === OrderPricing::Gift) {
            $with = OrderGift::query()->where('gift_order_id', $order->id)->value('order_id');

            return $with === null ? '' : $this->texts->part(BotText::GiftService, ['order' => (int) $with]);
        }
        // Read as they are now: the order may have been read before they were given.
        $none = $order->relationLoaded('gifts') && $order->gifts->isEmpty();
        $gifts = $none ? $order->gifts : $order->load(['gifts.discountCode', 'gifts.giftOrder'])->gifts;
        // The terms' in one line: a card's caption is short.
        $counted = $gifts->filter(static fn(OrderGift $gift): bool => $gift->mode !== GiftMode::Random && self::isCounted($gift));
        [$later, $now] = $counted->partition(static fn(OrderGift $gift): bool => self::waits($gift, $order));
        $lines = [];
        foreach ([$now, $later] as $those) {
            $lines[] = $those->isEmpty() ? '' : $this->counted($this->list(array_values($those->map(fn(OrderGift $gift): string => $this->wordsOf($gift, $style))->all()), 'و'), $those === $later ? $order : null);
        }
        foreach ($gifts->diff($counted) as $gift) {
            $line = $this->outcome($gift, $order, $style);
            $lines[] = $gift->mode === GiftMode::Random && $gift->status !== OrderGiftStatus::Void && $line !== ''
                ? (string) $this->texts->part(BotText::OrderGiftBox, ['gift_words' => Html::of($line)])
                : $line;
        }

        return $this->under(BotText::OrderGifts, $lines);
    }

    /**
     * Gifts given apart from their order's message, each on a line of its own: its words, a discount code as code() says it.
     *
     * @param list<OrderGift> $gifts
     */
    public function late(array $gifts, PriceStyle $style): Html
    {
        return $this->fitted(array_map(fn(OrderGift $gift): string => $this->line($gift, $style), $gifts), self::MOST);
    }

    /**
     * Gifts by their words alone, one after another: «A، B، C».
     *
     * @param list<OrderGift> $gifts
     */
    public function together(array $gifts, PriceStyle $style): string
    {
        return $this->list(array_map(fn(OrderGift $gift): string => $this->wordsOf($gift, $style), $gifts), '');
    }

    /** A gift in words (GiftLine::words()), a free service's plan set apart as a name in a line is (PremiumText::inLine()). */
    public static function say(GiftLine $line, PriceStyle $style): string
    {
        return self::withName($line, $line->words($style));
    }

    private function line(OrderGift $gift, PriceStyle $style): string
    {
        return $gift->kind === GiftKind::Code ? $this->code($gift, $style) : htmlspecialchars($this->wordsOf($gift, $style));
    }

    /**
     * A discount code given: its words, the code under a tap that copies it, its last day — and, one for a friend, that it
     * is to be sent on.
     */
    private function code(OrderGift $gift, PriceStyle $style): string
    {
        $code = $gift->loadMissing('discountCode')->discountCode;
        $words = htmlspecialchars($this->wordsOf($gift, $style));
        if ($code === null) {
            return $words;
        }
        $friend = $gift->code_for_friend ? (string) $this->texts->part(BotText::OrderGiftForFriend) : '';

        return $words . ': <code>' . htmlspecialchars($code->code) . '</code>' . ($code->ends_at === null ? '' : ' (تا ' . Persian::date($code->ends_at) . ')') . ($friend === '' ? '' : "\n" . $friend);
    }

    /** A gift of a delivered order by where it stands, as given() says; '' for one with nothing to say. */
    private function outcome(OrderGift $gift, Order $order, PriceStyle $style): string
    {
        $words = $this->wordsOf($gift, $style);

        return match ($gift->status) {
            OrderGiftStatus::Given => match (true) {
                self::isCounted($gift) => $this->counted($words, self::waits($gift, $order) ? $order : null),
                // Its card comes next once it is delivered; one its panel did not make yet comes when it does.
                $gift->kind === GiftKind::Service => $this->words($gift->giftOrder?->status === OrderStatus::Fulfilled ? BotText::OrderGiftComing : BotText::OrderGiftDue, $words),
                default => $this->line($gift, $style),
            },
            OrderGiftStatus::Promised, OrderGiftStatus::Due => $this->words(BotText::OrderGiftDue, $words),
            OrderGiftStatus::Void => (string) $this->texts->part(BotText::OrderGiftNotGiven, ['gift_words' => $words, 'reason' => $gift->reason?->words() ?? '']),
            OrderGiftStatus::TakenBack => '',
        };
    }

    /** Gifts (`$words`) that went on the order's service: at once, or — `$later`, the renewal — from its next period. */
    private function counted(string $words, ?Order $later): string
    {
        $from = $later?->subscription?->period_ends_at;

        return $from === null
            ? $this->words(BotText::OrderGiftCounted, $words)
            : (string) $this->texts->part(BotText::OrderGiftCountedLater, ['gift_words' => $words, 'date' => Persian::date($from)]);
    }

    /** Whether the gift's devices wait for the service's next period with the device limit of the renewal they came with. */
    private static function waits(OrderGift $gift, Order $order): bool
    {
        $service = $order->subscription;

        return $gift->kind === GiftKind::Devices && $order->ip_limit_queued && $service?->next_period_ip_limit !== null && $service->period_ends_at !== null;
    }

    /** Whether the gift went into the terms of the service its order delivered. */
    private static function isCounted(OrderGift $gift): bool
    {
        return $gift->status === OrderGiftStatus::Given && $gift->kind?->onTerms() === true;
    }

    /** What the gift gives, in words; a lucky box not drawn, what it may. */
    private function wordsOf(OrderGift $gift, PriceStyle $style): string
    {
        $line = $gift->line();

        return $line !== null ? self::say($line, $style) : $this->list(array_map(static fn(GiftLine $option): string => self::say($option, $style), $gift->boxLines()), 'یا');
    }

    private static function withName(GiftLine $line, string $words): string
    {
        return $line->planName === null ? $words : str_replace("«{$line->planName}»", '«' . PremiumText::name($line->planName, null)->inLine() . '»', $words);
    }

    /**
     * One offer as the servers that have it promise it (`$deals`, one of each): what is on every server of the plan —
     * nothing unless `$all` of them have it —, and what only some give. An offer that gives all its gifts is split between
     * the two; a choice or a lucky box is told whole, as one of its gifts is given.
     *
     * @param non-empty-list<GiftDeal> $deals
     * @return array{list<GiftDeal>, list<GiftDeal>}
     */
    private static function shared(array $deals, bool $all): array
    {
        if ($deals[0]->mode !== GiftMode::All) {
            $kinds = [];
            foreach ($deals as $deal) {
                if (!in_array($deal->lines, array_column($kinds, 'lines'), false)) {
                    $kinds[] = $deal;
                }
            }

            return $all && count($kinds) === 1 ? [$kinds, []] : [[], $kinds];
        }
        $lines = [];
        foreach ($deals as $deal) {
            $lines = [...$lines, ...array_filter($deal->lines, static fn(GiftLine $line): bool => !in_array($line, $lines, false))];
        }
        $shared = $others = [];
        foreach ($lines as $line) {
            $everywhere = $all;
            foreach ($deals as $deal) {
                $everywhere = $everywhere && in_array($line, $deal->lines, false);
            }
            $everywhere ? $shared[] = $line : $others[] = $line;
        }

        return [$shared === [] ? [] : [$deals[0]->only($shared)], $others === [] ? [] : [$deals[0]->only($others)]];
    }

    /** An offer's line in a plan's details: what it gives, then in brackets a first purchase's alone and its end. */
    private function offered(GiftDeal $deal, PriceStyle $style): string
    {
        $words = $this->deal($deal, $style);
        $when = array_filter([
            $deal->firstOnly ? (string) $this->texts->part(BotText::GiftFirstPurchase) : '',
            $deal->endsAt === null ? '' : (string) $this->texts->part(BotText::GiftUntil, ['date' => Persian::date($deal->endsAt, withTime: true)]),
        ], static fn(string $piece): bool => $piece !== '');

        return $words === '' || $when === [] ? $words : $words . ' (' . implode('، ', $when) . ')';
    }

    /** What an offer gives, on one line after its name: every gift of it, or the ones one is picked or drawn among. */
    private function deal(GiftDeal $deal, PriceStyle $style): string
    {
        // One gift left of a choice or a box is what the order gets.
        $mode = count($deal->lines) === 1 ? GiftMode::All : $deal->mode;

        return match ($mode) {
            GiftMode::All => $this->named(BotText::GiftOffer, $deal, $deal->lines, $style),
            GiftMode::Choice => $this->named(BotText::GiftChoice, $deal, $deal->lines, $style, 'یا'),
            GiftMode::Random => $this->named(BotText::GiftBox, $deal, $deal->lines, $style, 'یا'),
        };
    }

    /**
     * `$text` with the offer's name, set apart as a name in a line is (PremiumText::inLine()), and `$lines` in words.
     *
     * @param iterable<GiftLine> $lines
     */
    private function named(BotText $text, GiftDeal $deal, iterable $lines, PriceStyle $style, string $last = 'و'): string
    {
        $words = [];
        foreach ($lines as $line) {
            $words[] = self::withName($line, $line->offered($style));
        }

        return (string) $this->texts->part($text, ['gift_name' => PremiumText::name($deal->name, null)->inLine(), 'gift_words' => $this->list($words, $last)]);
    }

    private function words(BotText $text, string $words): string
    {
        return (string) $this->texts->part($text, ['gift_words' => $words]);
    }

    /**
     * «A، B و C» (`$last` before the last; '' for a comma there too) — those past a line's room counted.
     *
     * @param list<string> $words
     */
    private function list(array $words, string $last): string
    {
        $fit = $this->fitting($words, self::LINE);
        if ($fit < count($words)) {
            return implode('، ', array_slice($words, 0, $fit)) . ' ' . TelegramHtml::visible($this->more(count($words) - $fit));
        }
        $end = $last !== '' && count($words) > 1 ? " {$last} " . array_pop($words) : '';

        return implode('، ', $words) . $end;
    }

    /**
     * The paragraph `$text` with a line for each of `$lines` that says something, as many as `$room` visible characters
     * hold and the rest counted; '' when none does, or there is no room for one.
     *
     * @param array<string> $lines Telegram HTML
     * @param array<string, string> $values The paragraph's own
     */
    private function under(BotText $text, array $lines, array $values = [], int $room = self::MOST): Html|string
    {
        $lines = array_values(array_filter($lines, static fn(string $line): bool => $line !== ''));

        return $this->fitting($lines, $room) === 0 ? '' : $this->texts->part($text, $values + ['gifts' => $this->fitted($lines, $room)]);
    }

    /** @param list<string> $lines Telegram HTML, each on a line of its own */
    private function fitted(array $lines, int $room): Html
    {
        $fit = $this->fitting($lines, $room);
        $more = $fit < count($lines) ? $this->more(count($lines) - $fit) : '';

        return Html::of(implode("\n", array_map(static fn(string $line): string => self::BULLET . $line, [...array_slice($lines, 0, $fit), ...$more === '' ? [] : [$more]])));
    }

    /**
     * How many of `$pieces` (HTML), one after another, fit `$room` visible characters: all, or as many as leave room for
     * the word of the rest.
     *
     * @param list<string> $pieces
     */
    private function fitting(array $pieces, int $room): int
    {
        $lengths = array_map(static fn(string $piece): int => TelegramHtml::visibleLength($piece) + strlen(self::BULLET), $pieces);
        $fit = count($pieces);
        // No pieces fit any room, a negative one too: the message above may have used it up.
        if ($fit > 0 && array_sum($lengths) > $room) {
            $room -= TelegramHtml::visibleLength($this->more($fit)) + strlen(self::BULLET);
            do {
                $fit--;
            } while ($fit > 0 && array_sum(array_slice($lengths, 0, $fit)) > $room);
        }

        return $fit;
    }

    private function more(int $count): string
    {
        return (string) $this->texts->part(BotText::GiftsMore, ['count' => Persian::number($count)]);
    }

    /** The visible characters the gifts may take under a screen's `$text`, with `$after` kept for what comes under them. */
    private static function roomUnder(string $text, int $after): int
    {
        return min(self::MOST, Limits::MESSAGE - $after - TelegramHtml::visibleLength($text));
    }
}
