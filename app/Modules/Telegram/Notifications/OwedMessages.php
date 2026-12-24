<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Core\Database\Ledger;
use App\Core\Database\Unreachable;
use App\Modules\Notifications\Services\CustomerChats;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Telegram\Session\ChatSession;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Users\Models\User;
use Psr\Log\LoggerInterface;

/**
 * Telling a customer of what was done for them — an order paid and delivered, a test made, money sent —, apart from the
 * doing: a message Telegram does not take is no failure of what it tells of, so tell() never throws for one and never
 * leaves the customer with «try again», which would have them pay twice. A message that certainly did not go is owed: kept
 * in the chat's own facts (ChatSession::OWED) and sent once — by itself when Telegram only asked for patience or was out
 * of reach (sendDue(), every minute), or with the customer's next message when they had turned the bot away (sendKept()).
 * One that may have arrived is never sent again.
 */
final class OwedMessages
{
    /** Set while some chat of the shop waits for sendDue(), so a minute with none asks nothing of the chats. */
    private const WAITING = 'telegram.messages_owed';

    /** The wait when Telegram named none. */
    private const PAUSE_SECONDS = 60;

    /** How long one is tried by itself; after that it waits for the customer's next message. */
    private const TRIED_SECONDS = 86400;

    /** The most one chat is owed: the oldest goes. */
    private const MOST = 10;

    /** Telegram's longest popup. */
    private const POPUP = 200;

    public function __construct(
        private readonly BotApi $api,
        private readonly CustomerChats $chats,
        private readonly ServiceCard $card,
        private readonly BotTexts $texts,
        private readonly Settings $settings,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Tell the customer being served of what was just done for them. When Telegram does not take `$send`'s message:
     * one that will come later is said to in a popup (`$coming`; null: MessageComing); one Telegram refused as it is, or that
     * may have arrived, is followed by the short `$unsent`. So is whatever else breaks here (a message that could not be made,
     * or kept): logged, never thrown. What breaks after this call is told as done too (Context::done()).
     *
     * @param OwedMessage|null $owed What is owed when it did not go; null: another tells them of it
     * @param \Closure(): mixed $send
     * @param string $unsent One plain line (Telegram HTML): it was done, and where it is
     * @param array<string, mixed> $options sendMessage options of `$unsent`
     */
    public function tell(Context $ctx, ?OwedMessage $owed, \Closure $send, string $unsent, array $options = [], ?string $coming = null): void
    {
        if ($ctx->doneWords() === null) {
            $ctx->done($unsent);
        }
        $popup = strip_tags($unsent);
        try {
            if ($this->went($ctx->user, $owed, $send, $later)) {
                return;
            }
            if ($later) {
                $popup = $coming ?? $this->texts->get(BotText::MessageComing);
            } elseif ($this->went($ctx->user, $owed, static fn(): array => $ctx->reply($unsent, $options))) {
                return;
            }
        } catch (\Throwable $e) {
            $this->broke($ctx->user, $owed, $e);
        }
        $words = PlainWording::shown($popup);
        $ctx->answer(mb_strlen($words) > self::POPUP ? mb_substr($words, 0, self::POPUP - 1) . '…' : $words, alert: true);
    }

    /**
     * Whether `$send`'s message went; when not, `$later` says whether it comes later (missed()).
     *
     * @param \Closure(): mixed $send
     * @param-out bool $later
     */
    private function went(User $customer, ?OwedMessage $owed, \Closure $send, ?bool &$later = null): bool
    {
        $later = false;
        try {
            $send();

            return true;
        } catch (TelegramApiException $e) {
            $later = $this->missed($customer, $owed, $e);
        } catch (\Throwable $e) {
            $this->broke($customer, $owed, $e);
        }

        return false;
    }

    /**
     * A notice of this did not reach the customer (CustomerNotifier): owed, tried again from the next minute on. Never
     * throws: what it tells of is done.
     */
    public function owe(User $customer, OwedMessage $owed): void
    {
        try {
            $this->keep($customer, $owed->from($customer->bot_blocked ? null : now()->getTimestamp() + self::PAUSE_SECONDS));
        } catch (\Throwable $e) {
            $this->broke($customer, $owed, $e);
        }
    }

    /** What the current shop's chats are owed and may be sent by now, until `$until` (microtime): each once. */
    public function sendDue(float $until): void
    {
        if ($this->settings->get(self::WAITING) === null) {
            return;
        }
        // Forgotten before the chats are read: one owed from here on sets it again.
        $this->settings->forget(self::WAITING);
        $left = false;
        foreach (TelegramSession::query()->whereNotNull('data->' . ChatSession::OWED)->orderBy('id')->pluck('chat_id') as $chat) {
            if (microtime(true) >= $until) {
                $left = true;
                break;
            }
            try {
                $customer = User::query()->where('telegram_id', $chat)->first();
                if ($customer !== null) {
                    $this->send($customer, static fn(OwedMessage $owed): bool => $owed->at !== null && $owed->at <= now()->getTimestamp());
                }
                $left = $left || array_filter(self::kept($chat), static fn(OwedMessage $owed): bool => $owed->at !== null) !== [];
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('What chat {chat} is owed was not sent; the next run tries it: {message}', ['chat' => $chat, 'message' => $e->getMessage(), 'exception' => $e]);
                $left = true;
            }
        }
        if ($left) {
            $this->settings->set(self::WAITING, true);
        }
    }

    /** The customer wrote, and was answered: what their chat is owed goes now, once — but what Telegram asked to wait with. */
    public function sendKept(User $customer): void
    {
        if (!$customer->isBanned()) {
            $this->send($customer, static fn(OwedMessage $owed): bool => $owed->at === null || $owed->at <= now()->getTimestamp());
        }
    }

    /**
     * The chat's messages `$now` lets go, taken off it before they are sent: of two workers one sends each, and one that
     * dies sends none twice. One that did not go is owed again.
     *
     * @param \Closure(OwedMessage): bool $now
     */
    private function send(User $customer, \Closure $now): void
    {
        $taken = [];
        $this->change((int) $customer->telegram_id, static function (array $kept) use ($now, &$taken): array {
            $taken = array_filter($kept, $now);

            return array_values(array_diff_key($kept, $taken));
        });
        foreach ($taken as $owed) {
            try {
                $this->sayOrOwe($customer, $owed);
            } catch (\Throwable $e) {
                $this->broke($customer, $owed, $e);
            }
        }
    }

    /** say(), or — Telegram not taking it — owed again, or its short line once. */
    private function sayOrOwe(User $customer, OwedMessage $owed): void
    {
        try {
            $this->say($customer, $owed);
        } catch (TelegramApiException $e) {
            if ($this->missed($customer, $owed, $e)) {
                return;
            }
            $order = $owed->kind === OwedMessage::ORDER ? Order::query()->find($owed->what) : null;
            $short = match (true) {
                $owed->kind === OwedMessage::WORDS => BotText::DoneUnsent,
                $order !== null => self::unsentText($order),
                default => BotText::DeliveryUnsent,
            };
            $order?->status === OrderStatus::Failed || $this->say($customer, OwedMessage::words($this->texts->get($short)), quietly: true);
        }
    }

    /**
     * The message, worded as things now are; nothing for what is no longer there to tell of: an order refunded, a service
     * deleted, ended or handed on.
     *
     * @throws TelegramApiException unless `$quietly`
     */
    private function say(User $customer, OwedMessage $owed, bool $quietly = false): void
    {
        $chat = (int) $customer->telegram_id;
        try {
            if ($owed->kind === OwedMessage::WORDS) {
                $this->api->sendMessage($chat, (string) $owed->what);

                return;
            }
            if ($owed->kind === OwedMessage::ORDER) {
                $order = Order::query()->where('user_id', $customer->id)->find($owed->what);
                if ($order?->status === OrderStatus::Failed) {
                    $this->api->sendMessage($chat, $this->card->failedText($order));
                } elseif ($order?->status === OrderStatus::Fulfilled && (!self::ofService($order) || self::holds($customer, $order->subscription))) {
                    $this->card->sendSettled($chat, $order);
                }

                return;
            }
            $service = Subscription::query()->find($owed->what);
            if ($service !== null && self::holds($customer, $service)) {
                $this->card->deliver($chat, $service, $owed->kind === OwedMessage::TEST ? BotText::TestDelivered : BotText::LinkRotated);
            }
        } catch (TelegramApiException $e) {
            if (!$quietly) {
                throw $e;
            }
        }
    }

    /** The short line for an order Telegram would not take the message of: its service and where it is, or only that it is done. */
    public static function unsentText(Order $order): BotText
    {
        return self::ofService($order) ? BotText::DeliveryUnsent : BotText::DoneUnsent;
    }

    private static function ofService(Order $order): bool
    {
        return $order->type === OrderType::Purchase || $order->type->forService();
    }

    private static function holds(User $customer, ?Subscription $service): bool
    {
        return $service !== null && $service->user_id === $customer->id && !$service->hasEnded();
    }

    /**
     * Telegram did not take a message: owed when it certainly did not go — from when Telegram allows, or, to a customer
     * who turned the bot away, once they write. Whether it comes later: not for one that could not be kept (logged).
     */
    private function missed(User $customer, ?OwedMessage $owed, TelegramApiException $e): bool
    {
        try {
            return $this->oweMissed($customer, $owed, $e);
        } catch (\Throwable $failure) {
            $this->broke($customer, $owed, $failure);

            return false;
        }
    }

    private function oweMissed(User $customer, ?OwedMessage $owed, TelegramApiException $e): bool
    {
        $away = $this->chats->turnedAway($customer, $e);
        $later = $away || $e->didNothing();
        $this->logger->warning('User {user} was not told of what was done for them ({kind} {what}): {message}', [
            'user' => $customer->id,
            'kind' => $owed->kind ?? 'told elsewhere',
            'what' => is_int($owed?->what) ? $owed->what : '',
            'message' => $e->getMessage(),
        ]);
        if ($later && $owed !== null) {
            $tired = now()->getTimestamp() - $owed->since >= self::TRIED_SECONDS;
            $this->keep($customer, $owed->from($away || $tired ? null : now()->getTimestamp() + max(1, $e->retryAfter() ?? self::PAUSE_SECONDS)));
        }

        return $later;
    }

    /** The telling broke, or what is owed could not be kept: logged, since what it tells of is done. */
    private function broke(User $customer, ?OwedMessage $owed, \Throwable $e): void
    {
        $this->logger->error('Telling user {user} of what was done for them ({kind} {what}) broke: {message}', [
            'user' => $customer->id,
            'kind' => $owed->kind ?? 'told elsewhere',
            'what' => is_int($owed?->what) ? $owed->what : '',
            'message' => $e->getMessage(),
            'exception' => $e,
        ]);
    }

    /** Down in the customer's chat, in place of one about the same; a customer without Telegram has none. */
    private function keep(User $customer, OwedMessage $owed): void
    {
        if ($customer->telegram_id === null) {
            return;
        }
        $this->change($customer->telegram_id, static fn(array $kept): array => array_slice([...array_filter($kept, static fn(OwedMessage $other): bool => !$other->about($owed)), $owed], -self::MOST));
        if ($owed->at !== null) {
            $this->settings->set(self::WAITING, true);
        }
    }

    /** @return list<OwedMessage> */
    private static function kept(int $chat): array
    {
        return self::read(TelegramSession::of($chat));
    }

    /** @return list<OwedMessage> */
    private static function read(?TelegramSession $session): array
    {
        $kept = $session?->data[ChatSession::OWED] ?? null;

        return is_array($kept) ? array_values(array_map(OwedMessage::of(...), array_filter($kept, is_array(...)))) : [];
    }

    /**
     * What the chat is owed, changed under a lock on its row: a notice and an update of the same chat write it at once.
     *
     * @param \Closure(list<OwedMessage>): list<OwedMessage> $change
     */
    private function change(int $chat, \Closure $change): void
    {
        TelegramSession::query()->createOrFirst(['chat_id' => $chat], ['data' => []]);
        $chats = TelegramSession::query()->where('chat_id', $chat);
        $chats->getConnection()->transaction(static function () use ($chats, $change): void {
            $session = $chats->lockForUpdate()->firstOrFail();
            $owed = $change(self::read($session));
            $data = $session->data ?? [];
            unset($data[ChatSession::OWED]);
            $session->data = $owed === [] ? $data : $data + [ChatSession::OWED => array_map(static fn(OwedMessage $each): array => $each->toArray(), $owed)];
            $session->save();
        }, Ledger::ATTEMPTS);
    }
}
