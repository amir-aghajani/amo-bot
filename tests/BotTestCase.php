<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Telegram\Update\Dispatcher;
use App\Modules\Telegram\Update\ReceivedUpdates;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Database\Events\QueryExecuted;
use Tests\Support\FakeTelegram;

/**
 * Drives the bot the way Telegram would: hand the Dispatcher (the container's, wired from routes/bot.php
 * and talking to the fake Telegram) an update, then look at what the bot sent back. `send()` forgets the
 * previous step's calls first, so `calls()` / `params()` describe the last thing the customer did. The
 * report group's updates have builders of their own (groupTap(), groupText(), groupReply(), botMembership()).
 */
abstract class BotTestCase extends DatabaseTestCase
{
    /** The customer's chat (= Telegram user id) in these tests: the `customer()` fixture's. */
    protected const CHAT = self::TELEGRAM_ID;

    /** In the report group: a bot admin's Telegram account (@boss, groupAdminActor()'s), and a member who is not one. */
    protected const GROUP_ADMIN = self::BOSS_TELEGRAM_ID;
    protected const GROUP_MEMBER = 9090;

    /** The management's owner in these tests: the Telegram account owner() links as the shop's owner. */
    protected const OWNER = 7001;

    /**
     * The message a tap is on unless its test names another: for a button of the management's, the chat's live window
     * (windowIs()). A test of an older window names a message of its own.
     */
    protected const WINDOW = 77;

    /** The last update id handed out: each update a test makes is new to the bot, as each Telegram sends is. */
    private static int $updateId = 0;

    /** Whether this test floods the bot on purpose: an update left unanswered as a flood then fails nothing (send()). */
    protected bool $floods = false;

    /** The updates this test sent. */
    private int $sent = 0;

    /** @var array<int, list<list<array<string, mixed>>>> The buttons the bot last set under each of its messages, before the last send(). */
    private array $buttonsSet = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Up front, so every service a test resolves — the dispatcher first of all — is already wired to the fake.
        $this->telegram();
    }

    /** The bot: the container's dispatcher, talking to this test's fake Telegram (`telegram()`, under its transport). */
    protected function bot(): Dispatcher
    {
        return $this->service(Dispatcher::class);
    }

    /**
     * The customer does something: one update in, whatever the bot answers recorded fresh. The clock stands still in a
     * test, so a chat's 21st update of one moment is a flood the bot leaves unanswered (ReceivedUpdates): said here, not
     * left to an assertion about something else.
     */
    protected function send(Update $update): void
    {
        foreach ($this->telegram()->history as $call) {
            if ($call['method'] === 'editMessageReplyMarkup') {
                $this->buttonsSet[(int) ($call['params']['message_id'] ?? 0)] = FakeTelegram::markupOf($call['params'])['inline_keyboard'] ?? [];
            }
        }
        $this->telegram()->reset();
        if ($update->messageId() === self::WINDOW && str_starts_with((string) $update->callbackData(), Nav::PREFIX)) {
            $this->windowIs((int) $update->chatId(), self::WINDOW);
        }
        $this->bot()->dispatch($update);

        if (++$this->sent > ReceivedUpdates::FLOOD_UPDATES && !$this->floods && $this->service(ReceivedUpdates::class)->lately($update) > ReceivedUpdates::FLOOD_UPDATES) {
            self::fail(sprintf(
                'Update %d of this test went unanswered as a flood: the chat sent over %d in %d seconds. Move the clock between them, as a person takes their time (Carbon::setTestNow(now()->addSeconds(…))), or set $floods in a test of the flood itself.',
                $this->sent,
                ReceivedUpdates::FLOOD_UPDATES,
                ReceivedUpdates::FLOOD_SECONDS,
            ));
        }
    }

    /** Message `$messageId` is the chat's live window of the management, as AdminHandler keeps it. */
    protected function windowIs(int $chat, int $messageId): void
    {
        $session = $this->service(SessionStore::class)->load($chat);
        $fact = $session->get(Admin::FACT, []);
        $session->put(Admin::FACT, ['msg' => $messageId] + (is_array($fact) ? $fact : []));
        $session->save();
    }

    /**
     * The management's owner (OWNER, «Amir»): made the first time — with `$role` if given (UserRole::Admin: a bot admin
     * too) —, then linked as the shop's owner (linkOwner()).
     */
    protected function owner(?UserRole $role = null): User
    {
        $owner = User::query()->where('telegram_id', self::OWNER)->first() ?? $this->customer(['telegram_id' => self::OWNER, 'first_name' => 'Amir'] + ($role !== null ? ['role' => $role] : []));
        $this->linkOwner(self::OWNER);

        return $owner;
    }

    /** The owner (OWNER) taps an inline button. */
    protected function tapAs(string $data): void
    {
        $this->send($this->tap($data, chat: self::OWNER));
    }

    /** The owner (OWNER) writes to the bot. */
    protected function sayAs(string $text): void
    {
        $this->send($this->message($text, chat: self::OWNER));
    }

    /** The customer does something in an agent's bot: the update served in its shop, as bot:poll or its webhook would. */
    protected function sendTo(Bot $bot, Update $update): void
    {
        CurrentBot::run($bot, fn() => $this->send($update));
    }

    /**
     * The customer does something while their service is handed to `$to` — given away, or by support, in another
     * process — the moment the bot first reads it: what it read is still theirs, the row is not.
     */
    protected function sendWhileTheServiceMovesOn(Update $update, User $to): void
    {
        $moved = false;
        $this->whileListening('eloquent.retrieved: ' . Subscription::class, static function (Subscription $read) use (&$moved, $to): void {
            if (!$moved) {
                $moved = true;
                Subscription::query()->whereKey($read->id)->update(['user_id' => $to->id]);
            }
        }, fn() => $this->send($update));
    }

    /**
     * Another update of the chat, served in the same moment (a webhook takes both together): `$other` runs once, right
     * after this one (`$act`) read `$table` — before it acts on what it read.
     *
     * @param \Closure(): mixed $other
     * @param \Closure(): mixed $act
     */
    protected function whileAnotherUpdateArrives(string $table, \Closure $other, \Closure $act): void
    {
        $waiting = true;
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use ($table, $other, &$waiting): void {
            if ($waiting && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from ' . self::sqlTable($table))) {
                $waiting = false;
                $other();
            }
        }, $act);

        self::assertFalse($waiting, "the other update's moment came");
    }

    /** @return list<string> Bot API methods the bot called since the last send(). */
    protected function calls(): array
    {
        return $this->telegram()->calls();
    }

    /** @return array<string, string> The parameters of the n-th call since the last send(). */
    protected function params(int $index): array
    {
        return $this->telegram()->params($index);
    }

    /** @return array<mixed> The reply markup the n-th call carried, decoded: `remove_keyboard`, `force_reply`, a keyboard… */
    protected function markup(int $call): array
    {
        return $this->telegram()->markup($call);
    }

    /** @return list<list<array<string, mixed>>> The inline buttons the n-th call put under its message, row by row. */
    protected function inlineKeyboard(int $call): array
    {
        return $this->markup($call)['inline_keyboard'] ?? [];
    }

    /** @return list<string> The callback data of the n-th call's inline buttons, row after row. */
    protected function callbacks(int $call): array
    {
        return array_values(array_filter(array_column(array_merge(...$this->inlineKeyboard($call)), 'callback_data')));
    }

    /**
     * The callback data of every inline button since the last send(), call after call: what the window offers now,
     * whichever call put it there (after a popup, the edit is the second).
     *
     * @return list<string>
     */
    protected function offered(): array
    {
        $offered = [];
        foreach (array_keys($this->calls()) as $call) {
            $offered = [...$offered, ...$this->callbacks($call)];
        }

        return $offered;
    }

    /**
     * The button `$data` offered since the last send() with the mark of what it is about (Admin\Ui\Button::about()): what
     * a tap of it sends.
     */
    protected function marked(string $data): string
    {
        foreach ($this->offered() as $offered) {
            if (preg_match('/^' . preg_quote($data, '/') . ':[0-9a-f]{8}\z/', $offered) === 1) {
                return $offered;
            }
        }
        self::fail("No «{$data}» with a mark is offered, only: " . implode(', ', $this->offered()));
    }

    /**
     * The button offered since the last send() whose data is `$data` with more after it — what a yes carries of what it
     * was asked (a payment's status, a refund's fingerprint).
     */
    protected function carrying(string $data): string
    {
        foreach ($this->offered() as $offered) {
            if (str_starts_with($offered, $data . ':')) {
                return $offered;
            }
        }
        self::fail("No «{$data}» that carries what it was asked is offered, only: " . implode(', ', $this->offered()));
    }

    /** What a button about `$subject` carries of it (Admin\Ui\Button::about()), for one built by hand. */
    protected static function mark(string|int ...$subject): string
    {
        return hash('crc32b', implode("\n", $subject));
    }

    /** @return list<string> The labels of the n-th call's inline buttons, row after row. */
    protected function buttonLabels(int $call): array
    {
        return array_values(array_column(array_merge(...$this->inlineKeyboard($call)), 'text'));
    }

    /** The last call since the last send() that carried inline buttons (a popup's answer comes before it); with none the test fails. */
    protected function buttonsCall(): int
    {
        $last = array_key_last(array_filter($this->calls(), fn(int $index): bool => $this->inlineKeyboard($index) !== [], ARRAY_FILTER_USE_KEY));

        return $last ?? self::fail('Nothing with buttons was sent, only: ' . implode(', ', $this->calls()));
    }

    /**
     * The last call since the last send() that drew a message or a picture (a management screen's window); with none the
     * test fails — what a screen does not offer is asked of a screen that was drawn.
     */
    protected function windowCall(): int
    {
        $last = array_key_last(array_intersect($this->calls(), ['sendMessage', 'editMessageText', 'sendPhoto', 'editMessageMedia']));

        return $last ?? self::fail('No window was drawn, only: ' . implode(', ', $this->calls()));
    }

    /** @return list<string> The window's buttons now, their data: those of the last call that carried any (buttonsCall()) */
    protected function windowButtons(): array
    {
        return $this->callbacks($this->buttonsCall());
    }

    /** @return list<string> The window's buttons now, their labels */
    protected function windowLabels(): array
    {
        return $this->buttonLabels($this->buttonsCall());
    }

    /**
     * The window's button of `$data` now as Telegram has it — its label, its style —; without one the test fails.
     *
     * @return array<string, mixed>
     */
    protected function windowButton(string $data): array
    {
        foreach (array_merge(...$this->inlineKeyboard($this->buttonsCall())) as $button) {
            if (($button['callback_data'] ?? null) === $data) {
                return $button;
            }
        }
        self::fail("No «{$data}» in the window, only: " . implode(', ', $this->windowButtons()));
    }

    /** @return list<list<string>> The labels of the reply keyboard the n-th call showed, row by row as Telegram lays them out. */
    protected function replyKeyboard(int $call): array
    {
        $rows = $this->markup($call)['keyboard'] ?? [];

        return array_map(static fn(array $row): array => array_column($row, 'text'), $rows);
    }

    /**
     * What the bot wrote since the last send(), in order, wherever it wrote it: the text of each message it sent or
     * edited, the caption of each picture, film or file, an album's among them — so a test asks what the customer read,
     * not which call carried it.
     *
     * @return list<string>
     */
    protected function said(): array
    {
        $said = [];
        foreach ($this->telegram()->history as $call) {
            $params = $call['params'];
            $said = [...$said, ...match ($call['method']) {
                'sendMessage', 'editMessageText' => [$params['text'] ?? ''],
                'editMessageMedia' => [json_decode($params['media'] ?? '{}', true)['caption'] ?? null],
                'sendMediaGroup' => array_map(static fn(array $item): ?string => $item['caption'] ?? null, json_decode($params['media'] ?? '[]', true)),
                default => [$params['caption'] ?? null],
            }];
        }

        return array_values(array_filter($said, static fn(?string $text): bool => $text !== null));
    }

    /** The last thing the bot wrote since the last send() (said()): the window as it reads now; '' for nothing. */
    protected function lastSaid(): string
    {
        $said = $this->said();

        return (string) end($said);
    }

    /**
     * What the bot says of a card transfer of `$amount` Toman, in place of the checkout: the card's instructions — the
     * card of the fixtures' cardMethod() unless told otherwise —, then the line asking for the receipt (`$suffix`; while
     * the shop listens to its bank SMS, the one asking the exact sum: PayInstructionsAuto).
     */
    protected function cardInstructions(string $amount, string $card = '6037997700001119', string $holder = 'AmoBot', string $instructions = '', BotText $suffix = BotText::PayInstructionsSuffix): string
    {
        return BotTexts::paragraphs(trim(self::text(BotText::CardInstructions, [
            'amount' => Money::format($amount),
            'amount_digits' => $amount,
            'amount_rial' => Money::rials($amount),
            'card' => $card,
            'holder' => $holder,
            'bank' => '',
            'instructions' => $instructions,
        ])), self::text($suffix));
    }

    /** What the bot's answer to the tap said — a popup or a toast — since the last send(); null when it said nothing. */
    protected function popup(): ?string
    {
        $index = array_search('answerCallbackQuery', $this->calls(), true);
        $text = $index === false ? null : ($this->params($index)['text'] ?? null);

        return $text === '' ? null : $text;
    }

    /**
     * The buttons the bot last put under its message `$messageId` since the last send(), row by row — none when it took
     * them off —, or null when it left them alone (a report in the group whose buttons a press changed, say).
     *
     * @return list<list<array<string, mixed>>>|null
     */
    protected function buttonsUnder(int $messageId): ?array
    {
        $buttons = null;
        foreach ($this->telegram()->history as $call) {
            if ($call['method'] === 'editMessageReplyMarkup' && ($call['params']['message_id'] ?? null) === (string) $messageId) {
                $buttons = FakeTelegram::markupOf($call['params'])['inline_keyboard'] ?? [];
            }
        }

        return $buttons;
    }

    /**
     * A message from the customer: text, or something else (`['photo' => …]`, `['document' => …]`).
     *
     * @param array<string, mixed> $extra Other message fields
     */
    protected function message(?string $text, array $extra = [], ?int $chat = null): Update
    {
        $chat ??= static::CHAT;
        $id = self::nextUpdateId();

        return new Update([
            'update_id' => $id,
            'message' => ($text !== null ? ['text' => $text] : []) + $extra + [
                // Past the messages a test names (WINDOW) and those the fake Telegram numbers from 101.
                'message_id' => 1_000_000 + $id,
                'date' => now()->getTimestamp(),
                'chat' => ['id' => $chat, 'type' => 'private'],
                'from' => ['id' => $chat, 'first_name' => 'Ali'],
            ],
        ]);
    }

    /**
     * A tap on an inline button — of a text message, or of what `$message` makes it (`['photo' => …]`).
     *
     * @param array<string, mixed> $message Other fields of the button's message
     */
    protected function tap(string $data, ?int $chat = null, array $message = []): Update
    {
        $chat ??= static::CHAT;
        $id = self::nextUpdateId();

        return new Update([
            'update_id' => $id,
            'callback_query' => [
                'id' => "cb-{$id}",
                'data' => $data,
                'from' => ['id' => $chat, 'first_name' => 'Ali'],
                'message' => $message + ['message_id' => self::WINDOW, 'chat' => ['id' => $chat, 'type' => 'private']],
            ],
        ]);
    }

    /** The checkout of `$plan` on `$server`: the tap on the server that asks how to pay. */
    protected function checkoutOf(Plan $plan, Server $server): string
    {
        return PurchaseHandler::serverCallback($plan->id, $server->id);
    }

    /** That checkout's button that pays `$plan` on `$server` with `$method`. */
    protected function payButton(Plan $plan, Server $server, PaymentMethod $method): string
    {
        return CallbackData::build($this->checkoutOf($plan, $server), $method->id);
    }

    /** A shared contact card; `$userId` is whose number it is (the sender's own, or someone else's). */
    protected function contact(string $phone, int $userId): Update
    {
        return $this->message(null, ['contact' => ['phone_number' => $phone, 'first_name' => 'Ali', 'user_id' => $userId]]);
    }

    /** A press on a button under a post of the bot's in a topic of the report group — by a bot admin unless told otherwise. */
    protected function groupTap(string $data, int $post, int $thread, int $from = self::GROUP_ADMIN): Update
    {
        $id = self::nextUpdateId();

        return new Update([
            'update_id' => $id,
            'callback_query' => [
                'id' => "cb-{$id}",
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Boss', 'username' => 'boss'],
                'data' => $data,
                'message' => [
                    'message_id' => $post,
                    'chat' => self::reportGroupChat(),
                    'message_thread_id' => $thread,
                    'is_topic_message' => true,
                    'date' => now()->getTimestamp(),
                ] + $this->markupUnder($post),
            ],
        ]);
    }

    /**
     * The buttons under one of the bot's group messages, as Telegram sends them with a press on it: as last set — since
     * the last send(), else in an earlier step —, else as its report went out; none known, none sent.
     *
     * @return array<string, mixed>
     */
    private function markupUnder(int $post): array
    {
        $rows = $this->buttonsUnder($post) ?? $this->buttonsSet[$post] ?? ReportMessage::query()->withoutGlobalScopes()->where('message_id', $post)->latest('id')->first()?->keyboard;

        return $rows === null || $rows === [] ? [] : ['reply_markup' => ['inline_keyboard' => $rows]];
    }

    /**
     * A message in a group — the report group unless told otherwise, a supergroup with topics — by a bot admin.
     *
     * @param array<string, mixed> $chat Chat fields that differ (null takes one away)
     */
    protected function groupText(string $text, array $chat = [], int $chatId = self::REPORT_GROUP): Update
    {
        return new Update([
            'update_id' => self::nextUpdateId(),
            'message' => [
                'message_id' => 9,
                'date' => now()->getTimestamp(),
                'from' => ['id' => self::GROUP_ADMIN, 'first_name' => 'Boss'],
                'chat' => array_filter($chat + ['id' => $chatId] + self::reportGroupChat(), static fn(mixed $value): bool => $value !== null),
                'text' => $text,
            ],
        ]);
    }

    /**
     * A message in a topic of the report group answering a post (`$repliedPost`, of the bot's unless told otherwise)
     * that Telegram hands back with its text, `$repliedText`.
     *
     * @param array<string, mixed> $extra Other fields of the message
     */
    protected function groupReply(string $repliedText, ?string $text, int $thread, int $repliedPost, int $from = self::GROUP_ADMIN, array $extra = [], int $repliedFrom = FakeTelegram::BOT_ID): Update
    {
        return new Update([
            'update_id' => self::nextUpdateId(),
            'message' => ($text !== null ? ['text' => $text] : []) + $extra + [
                'message_id' => 77,
                'date' => now()->getTimestamp(),
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Boss'],
                'chat' => self::reportGroupChat(),
                'message_thread_id' => $thread,
                'is_topic_message' => true,
                'reply_to_message' => [
                    'message_id' => $repliedPost,
                    'from' => ['id' => $repliedFrom, 'is_bot' => $repliedFrom === FakeTelegram::BOT_ID, 'first_name' => 'AmoBot'],
                    'chat' => self::reportGroupChat(),
                    'text' => $repliedText,
                ],
            ],
        ]);
    }

    /**
     * The bot's own membership in a group changed.
     *
     * @param array<string, mixed> $member The bot's new ChatMember
     */
    protected function botMembership(array $member, int $chatId = self::REPORT_GROUP): Update
    {
        $bot = ['id' => FakeTelegram::BOT_ID, 'is_bot' => true, 'first_name' => 'AmoBot'];

        return new Update([
            'update_id' => self::nextUpdateId(),
            'my_chat_member' => [
                'chat' => ['id' => $chatId] + self::reportGroupChat(),
                'from' => ['id' => self::GROUP_ADMIN, 'first_name' => 'Boss'],
                'date' => now()->getTimestamp(),
                'old_chat_member' => ['status' => 'administrator', 'user' => $bot],
                'new_chat_member' => $member + ['user' => $bot],
            ],
        ]);
    }

    /** @return array{id: int, type: string, title: string, is_forum: bool} The report group as Telegram describes it. */
    private static function reportGroupChat(): array
    {
        return ['id' => self::REPORT_GROUP, 'type' => 'supergroup', 'title' => 'گزارش فروشگاه', 'is_forum' => true];
    }

    /** An update id no update of this process had: the bot serves each id once (a redelivery is not served again). */
    private static function nextUpdateId(): int
    {
        return ++self::$updateId;
    }
}
