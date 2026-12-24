<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Providers\Models\Server;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Broadcasts\Audience;
use App\Modules\Telegram\Broadcasts\BroadcastControl;
use App\Modules\Telegram\Broadcasts\BroadcastMode;
use App\Modules\Telegram\Broadcasts\BroadcastService;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\ForAdmins;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\Broadcast;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Telegram\Update\Dispatcher;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Services\CustomerGroups;
use App\Support\Persian;

/**
 * /broadcast (the bot's admins and whoever manages the shop from it — AdminSeats —; anyone else gets no answer, and a
 * message of theirs at its step is one at no step), or «➕ پیام همگانی تازه» in the management's «📣 ارسال همگانی»
 * (compose()): the admin sends any message, and the bot answers with a draft card kept in the session:
 *   broadcast:mode            copy (from the bot, with link buttons) or forward (from its first sender)
 *   broadcast:aud[:key[:id]]  the audience (Broadcasts\Audience), each option with its size (a group's or a server's
 *                             list paged: broadcast:aud:{key}:p:{page})
 *   broadcast:pin             pin each message in its chat
 *   broadcast:btn[:clear]     link buttons typed a row a line (state broadcast.buttons), or removed
 *   broadcast:ask             asked once more, saying what goes and to how many
 *   broadcast:send:{mark}     start it (the draft claimed once, so a double tap sends once), while the draft is still what
 *                             the question said, whole (CallbackData::mark() of its message and every setting: subject());
 *                             otherwise nothing goes and the card comes as it is now
 *   broadcast:drop            drop it
 * Once sent, the card is the run's live progress message with its controls (pause, resume, cancel, and «لغو پین» once a
 * pinned run is over). The first INLINE_LIMIT customers are sent here; SendBroadcastsTask carries on.
 */
final class BroadcastHandler implements Handler, ForAdmins
{
    public const COMMAND = 'broadcast';
    public const STATE = 'broadcast';
    public const CALLBACK = 'broadcast:';

    /** A finished pinned run's button: its pins taken off. */
    public const UNPIN = 'unpin';

    private const COMPOSE = 'broadcast.compose';
    private const DRAFT = 'broadcast.draft';
    private const BUTTONS = 'broadcast.buttons';

    /** Said in the management's window the message was asked from, once it is in. */
    private const ARRIVED = "<b>📣 پیام همگانی تازه</b>\n✅ پیام رسید؛ پیش‌نویسش زیر همین پیام است. مخاطب، کپی یا فوروارد، پین و دکمه‌ها را همان‌جا انتخاب کنید و بعد بفرستید.\n\n<i>اگر پیش از ارسال به مدیریت برگردید، پیش‌نویس کنار گذاشته می‌شود.</i>";

    /** The draft, as the session keeps it. */
    private const KEY = 'broadcast';

    /** Customers handled before the bot answers the admin; the scheduler takes it from there. */
    private const INLINE_LIMIT = 50;

    /** `broadcast:aud:{key}:p:{page}`: that page of the groups or servers to pick, past one keyboard's worth. */
    private const PAGE = 'p';

    public function __construct(
        private readonly BroadcastService $broadcasts,
        private readonly CustomerGroups $groups,
        private readonly BotTexts $texts,
        private readonly Buttons $buttons,
        private readonly AdminSeats $seats,
        private readonly Dispatcher $dispatcher,
    ) {}

    /** A run's control on its progress message: `broadcast:<pause|resume|cancel|unpin>:<id>`. */
    public static function controlCallback(string $action, int $broadcastId): string
    {
        return CallbackData::build(self::CALLBACK, $action, $broadcastId);
    }

    public function handle(Context $ctx): void
    {
        $update = $ctx->update;
        if (!$ctx->isAdmin() && $this->seats->of($ctx->user) === null) {
            // As if there were no such command or button; a message at its step (left by one who manages no more) is one
            // at no step.
            if (!$update->isCommand() && !$update->isCallback()) {
                $this->dispatcher->atNoStep($ctx);
            }

            return;
        }
        if ($update->isCommand()) {
            $this->begin($ctx);

            return;
        }

        $args = $update->callbackArgs(self::CALLBACK);
        if ($args === null) {
            $ctx->session->inState(self::BUTTONS) ? $this->typedButtons($ctx) : $this->capture($ctx);

            return;
        }

        $action = $args[0] ?? '';
        $control = BroadcastControl::tryFrom($action);
        if ($control !== null || $action === self::UNPIN) {
            $this->control($ctx, $control, (int) ($args[1] ?? 0));

            return;
        }
        if ($action === 'drop') {
            $this->drop($ctx);

            return;
        }

        /** @var array<string, \Closure(array<string, mixed>): void> $steps The draft card's buttons */
        $steps = [
            'mode' => fn(array $draft) => $this->redraw($ctx, ['mode' => $draft['mode'] === BroadcastMode::Forward->value ? BroadcastMode::Copy->value : BroadcastMode::Forward->value] + $draft),
            'pin' => fn(array $draft) => $this->redraw($ctx, ['pin' => !$draft['pin']] + $draft),
            'aud' => fn(array $draft) => ($args[2] ?? null) === self::PAGE
                ? $this->audience($ctx, $draft, $args[1] ?? null, null, (int) ($args[3] ?? 1))
                : $this->audience($ctx, $draft, $args[1] ?? null, isset($args[2]) ? (int) $args[2] : null),
            'btn' => fn(array $draft) => ($args[1] ?? '') === 'clear' ? $this->redraw($ctx, ['buttons' => []] + $draft) : $this->askButtons($ctx, $draft),
            'card' => fn(array $draft) => $this->redraw($ctx, $draft),
            'ask' => fn(array $draft) => $this->ask($ctx, $draft),
            'send' => fn(array $draft) => $this->confirmed($ctx, $draft, $args),
        ];
        if (isset($steps[$action])) {
            $this->withDraft($ctx, $steps[$action]);
        }
    }

    private function begin(Context $ctx): void
    {
        $this->compose($ctx);
        $ctx->reply(Messages::BROADCAST_ASK, ['reply_markup' => InlineKeyboard::make()->row($this->dropButton())->build()]);
    }

    /**
     * The chat waits for the message to broadcast — asked by whoever calls (/broadcast, the management's screen). Asked
     * from the management's window `$window`, that window's «✖️ انصراف» becomes the way back (`$back`, its button's data)
     * once the message is in.
     */
    public function compose(Context $ctx, ?int $window = null, ?string $back = null): void
    {
        $ctx->session->enter(self::COMPOSE, $window !== null && $back !== null ? AskingWindow::scratch($window, $back) : []);
    }

    /** The admin sent the message to broadcast (or a new one in place of the draft's, keeping its settings): a fresh card. */
    private function capture(Context $ctx): void
    {
        $messageId = $ctx->update->messageId();
        $message = $ctx->update->message() ?? [];
        if ($messageId === null || $message === []) {
            $ctx->reply(Messages::BROADCAST_ASK, ['reply_markup' => InlineKeyboard::make()->row($this->dropButton())->build()]);

            return;
        }

        $text = $message['text'] ?? $message['caption'] ?? null;
        $previous = $this->draft($ctx);
        AskingWindow::answered($ctx, self::ARRIVED);

        $this->freshCard($ctx, [
            'message_id' => $messageId,
            'content' => $ctx->update->contentKind(),
            'excerpt' => is_string($text) ? trim($text) : null,
            // A channel post forwarded here goes on as a forward unless the admin says otherwise.
            'mode' => $previous['mode'] ?? (isset($message['forward_origin']) ? BroadcastMode::Forward->value : BroadcastMode::Copy->value),
            'audience' => $previous['audience'] ?? Audience::ALL,
            'audience_id' => $previous['audience_id'] ?? null,
            'pin' => $previous['pin'] ?? false,
            'buttons' => $previous['buttons'] ?? [],
            'card' => $previous['card'] ?? null,
        ]);
    }

    /** State broadcast.buttons: the link buttons typed — kept on a fresh card, or the bad line said. */
    private function typedButtons(Context $ctx): void
    {
        $draft = $this->draft($ctx);
        if ($draft === null) {
            $ctx->session->clear();
            $ctx->reply(Messages::BROADCAST_EXPIRED);

            return;
        }

        $typed = trim((string) $ctx->update->text());
        if ($typed === '') {
            $ctx->reply(Messages::BROADCAST_BUTTONS_ASK);

            return;
        }

        try {
            $buttons = BroadcastService::parseButtons($typed);
        } catch (ValidationException $e) {
            // The instructions above keep their «بازگشت»; the admin types the lines again.
            $ctx->reply($e->getMessage());

            return;
        }

        $this->freshCard($ctx, ['buttons' => $buttons] + $draft);
    }

    /**
     * The draft card sent again at the bottom of the chat (the old one deleted), the draft waiting on it.
     *
     * @param array<string, mixed> $draft
     */
    private function freshCard(Context $ctx, array $draft): void
    {
        if (is_int($draft['card'] ?? null)) {
            $ctx->deleteMessage($draft['card']);
        }

        [$text, $keyboard] = $this->card($draft);
        $sent = $ctx->reply($text, ['reply_markup' => $keyboard]);
        $ctx->session->enter(self::DRAFT, [self::KEY => ['card' => isset($sent['message_id']) ? (int) $sent['message_id'] : null] + $draft]);
    }

    /**
     * The draft card drawn again in place (a setting changed), the draft waiting on it.
     *
     * @param array<string, mixed> $draft
     */
    private function redraw(Context $ctx, array $draft): void
    {
        $ctx->session->enter(self::DRAFT, [self::KEY => $draft]);
        [$text, $keyboard] = $this->card($draft);
        $ctx->edit($text, ['reply_markup' => $keyboard]);
    }

    /**
     * broadcast:aud: the audience picker with each one's size; `group` or `server` without an id lists what to pick (at
     * `$page` of it); anything else sets that audience and goes back to the card.
     *
     * @param array<string, mixed> $draft
     */
    private function audience(Context $ctx, array $draft, ?string $key, ?int $id, int $page = 1): void
    {
        if ($key === null) {
            // An agent's bot has no agents of its own to write to.
            $keys = [Audience::ALL, Audience::BUYERS, Audience::NON_BUYERS, Audience::INACTIVE, ...(CurrentBot::isMain() ? [Audience::AGENTS] : [])];
            $choices = array_map(fn(string $simple): array => InlineKeyboard::callback(self::option(Audience::LABELS[$simple], Audience::of($simple)?->users()->count() ?? 0), $this->audienceCallback($simple)), $keys);
            $choices[] = InlineKeyboard::callback('👥 ' . Audience::LABELS[Audience::GROUP] . '…', $this->audienceCallback(Audience::GROUP));
            $choices[] = InlineKeyboard::callback('🖥 ' . Audience::LABELS[Audience::SERVER] . '…', $this->audienceCallback(Audience::SERVER));
            $ctx->edit(Messages::BROADCAST_AUDIENCE_ASK, ['reply_markup' => InlineKeyboard::make()->grid($choices, 1)->row($this->buttons->back(self::callback('card')))->build()]);

            return;
        }

        if (in_array($key, Audience::WITH_ID, true) && $id === null) {
            $this->pickOne($ctx, $key, $page);

            return;
        }

        $audience = Audience::of($key, $id);
        if ($audience === null) {
            $ctx->answer(Messages::BROADCAST_AUDIENCE_GONE, alert: true);

            return;
        }

        $this->redraw($ctx, ['audience' => $audience->key, 'audience_id' => $audience->id] + $draft);
    }

    /**
     * The admin's groups, or the servers this bot's customers are on, at `$page` of them past one keyboard's worth, each
     * with how many customers it would reach.
     */
    private function pickOne(Context $ctx, string $key, int $page): void
    {
        $choices = array_values(($key === Audience::GROUP ? $this->groups->ordered() : Audience::servers())->all());
        if ($choices === []) {
            $ctx->edit($key === Audience::GROUP ? Messages::BROADCAST_NO_GROUPS : Messages::BROADCAST_NO_SERVERS, ['reply_markup' => $this->buttons->backOnly(self::callback('aud'))]);

            return;
        }

        [$shown, $page, $pages] = Buttons::slice($choices, $page);
        $sizes = Audience::sizes($key, array_map(static fn(CustomerGroup|Server $named): int => $named->id, $shown));
        $keyboard = InlineKeyboard::make()->grid(array_map(
            fn(CustomerGroup|Server $named): array => InlineKeyboard::callback(self::option($named->name, $sizes[$named->id]), $this->audienceCallback($key, $named->id)),
            $shown,
        ), 1);
        $text = $this->buttons->paged(
            $keyboard,
            $key === Audience::GROUP ? Messages::BROADCAST_GROUP_ASK : Messages::BROADCAST_SERVER_ASK,
            $page,
            $pages,
            fn(int $at): string => $at > 1 ? self::callback('aud', $key, self::PAGE, $at) : $this->audienceCallback($key),
        );
        $ctx->edit($text, ['reply_markup' => $keyboard->row($this->buttons->back(self::callback('aud')))->build()]);
    }

    /** @param array<string, mixed> $draft */
    private function askButtons(Context $ctx, array $draft): void
    {
        $ctx->session->enter(self::BUTTONS, [self::KEY => $draft]);
        $keyboard = InlineKeyboard::make();
        if ($draft['buttons'] !== []) {
            $keyboard->row(InlineKeyboard::callback(Messages::BROADCAST_BUTTONS_CLEAR, self::callback('btn', 'clear'), 'danger'));
        }
        $ctx->edit(Messages::BROADCAST_BUTTONS_ASK, ['reply_markup' => $keyboard->row($this->buttons->back(self::callback('card')))->build()]);
    }

    /**
     * The card's «ارسال»: asked once more in the card's place — what goes, to whom and how many, pinned or not, and that
     * a message once received stays —, «✔️ بله، ارسال شود» doing it (send()) and «✖️ انصراف» back to the card. An
     * audience gone or empty is said as send() says it, nothing asked.
     *
     * @param array<string, mixed> $draft
     */
    private function ask(Context $ctx, array $draft): void
    {
        $audience = Audience::of((string) $draft['audience'], $draft['audience_id']);
        // The count the run goes through (BroadcastService::start()'s total), as the card's «ارسال» says it — those who
        // blocked the bot among them said too, as the card says them: counted, never reached.
        ['total' => $total, 'blocked' => $blocked] = $audience?->size() ?? ['total' => 0, 'blocked' => 0];
        if ($audience === null || $total === 0) {
            $ctx->answer($audience === null ? Messages::BROADCAST_AUDIENCE_GONE : Messages::BROADCAST_EMPTY_AUDIENCE, alert: true);

            return;
        }
        $text = Messages::fill(Messages::BROADCAST_CONFIRM, [
            'count' => Persian::number($total),
            'content' => self::content($draft),
            'audience' => htmlspecialchars($audience->label()),
            'blocked' => self::blocked($blocked),
            'pin' => $draft['pin'] ? Messages::BROADCAST_CONFIRM_PIN : '',
        ]);
        $ctx->edit($text, ['reply_markup' => InlineKeyboard::make()->row(
            InlineKeyboard::callback(Messages::BROADCAST_CONFIRM_NO, self::callback('card')),
            InlineKeyboard::callback(Messages::BROADCAST_CONFIRM_YES, self::callback('send', CallbackData::mark(...self::subject($draft))), 'success'),
        )->build()]);
    }

    /**
     * «✔️ بله، ارسال شود»: the draft sent (send()) while it is what the question asked about. One changed since — another
     * message, another audience picked on a card further up —, or a button that does not say (an older version's), sends
     * nothing: it is said so, over the card as it is now.
     *
     * @param array<string, mixed> $draft
     * @param list<string> $args The button's
     */
    private function confirmed(Context $ctx, array $draft, array $args): void
    {
        if (CallbackData::isAbout($args, ...self::subject($draft))) {
            $this->send($ctx, $draft);

            return;
        }
        $ctx->answer(Words::CHANGED_SINCE, alert: true);
        $this->redraw($ctx, $draft);
    }

    /**
     * What a send of the draft does, whole: its message, how it goes, to whom, pinned or not, with which buttons.
     *
     * @param array<string, mixed> $draft
     * @return list<string|int>
     */
    private static function subject(array $draft): array
    {
        return [(int) $draft['message_id'], (string) $draft['mode'], (string) $draft['audience'], (int) $draft['audience_id'], (int) $draft['pin'], (string) json_encode($draft['buttons'])];
    }

    /**
     * The draft becomes a run — once, though pressed twice — and the card its progress message; the first INLINE_LIMIT
     * customers get it now.
     *
     * @param array<string, mixed> $draft
     */
    private function send(Context $ctx, array $draft): void
    {
        $audience = Audience::of((string) $draft['audience'], $draft['audience_id']);
        if ($audience === null || $audience->users()->count() === 0) {
            $ctx->answer($audience === null ? Messages::BROADCAST_AUDIENCE_GONE : Messages::BROADCAST_EMPTY_AUDIENCE, alert: true);

            return;
        }
        if (!$ctx->session->claim(self::DRAFT)) {
            return;
        }

        /** @var list<list<array{text: string, url: string}>> $buttons parseButtons()' rows, as the session kept them */
        $buttons = is_array($draft['buttons'] ?? null) ? $draft['buttons'] : [];

        try {
            $broadcast = $this->broadcasts->start($ctx->user, [
                'message_id' => (int) $draft['message_id'],
                'content' => is_string($draft['content'] ?? null) ? $draft['content'] : null,
                'excerpt' => is_string($draft['excerpt'] ?? null) ? $draft['excerpt'] : null,
                'mode' => BroadcastMode::from((string) $draft['mode']),
                'audience' => $audience->key,
                'audience_id' => $audience->id,
                'pin' => (bool) $draft['pin'],
                'buttons' => $buttons,
            ], $ctx->update->messageId());
        } catch (ValidationException $e) {
            // The audience went between the look and the start: the draft waits for another.
            $ctx->session->enter(self::DRAFT, [self::KEY => $draft]);
            $ctx->answer($e->getMessage(), alert: true);

            return;
        }

        // Answered now: the first batch takes seconds, and the button would spin through them.
        $ctx->answer();
        $this->broadcasts->showProgress($broadcast);
        $this->broadcasts->process($broadcast, self::INLINE_LIMIT);
    }

    private function drop(Context $ctx): void
    {
        // A card left further up the chat, tapped at another flow's step, leaves that one alone.
        if ($ctx->session->inState(self::STATE)) {
            $ctx->session->clear();
        }
        $ctx->edit(Messages::BROADCAST_CANCELLED);
    }

    /** A run's control on its progress message: pause, resume, cancel — or (`$control` null) take its pins off. */
    private function control(Context $ctx, ?BroadcastControl $control, int $id): void
    {
        $broadcast = Broadcast::query()->find($id);
        if ($broadcast === null) {
            $ctx->answer(Messages::BROADCAST_UNCHANGED, alert: true);

            return;
        }
        if ($control === null) {
            $this->unpin($ctx, $broadcast);

            return;
        }

        if (!$this->broadcasts->control($broadcast, $control)) {
            $ctx->answer(Messages::BROADCAST_UNCHANGED, alert: true);
            $this->broadcasts->showProgress($broadcast);

            return;
        }

        $ctx->answer(match ($control) {
            BroadcastControl::Pause => Messages::BROADCAST_PAUSED,
            BroadcastControl::Resume => Messages::BROADCAST_RESUMED,
            BroadcastControl::Cancel => Messages::BROADCAST_STOPPED,
        });
        if ($control === BroadcastControl::Resume) {
            $this->broadcasts->process($broadcast, self::INLINE_LIMIT);
        }
    }

    /** «لغو پین»: starts a run that takes the pins off, with a progress message of its own. */
    private function unpin(Context $ctx, Broadcast $broadcast): void
    {
        try {
            $run = $this->broadcasts->startUnpin($broadcast, $ctx->user, null);
        } catch (ValidationException) {
            $ctx->answer(Messages::BROADCAST_UNCHANGED, alert: true);
            $this->broadcasts->showProgress($broadcast);

            return;
        }

        $sent = $ctx->reply(Messages::BROADCAST_UNPINNING);
        $run->forceFill(['progress_message_id' => isset($sent['message_id']) ? (int) $sent['message_id'] : null])->save();
        $ctx->answer(Messages::BROADCAST_UNPINNING);
        $this->broadcasts->showProgress($broadcast);
        $this->broadcasts->showProgress($run);
        $this->broadcasts->process($run, self::INLINE_LIMIT);
    }

    /**
     * Run a step of the draft card, or say the draft is gone (the chat left it, or it was dropped) — on the card a run was
     * started from (a double tap's second), the run's progress stays there: told the draft is gone, the admin would send
     * the message again.
     *
     * @param \Closure(array<string, mixed>): void $step
     */
    private function withDraft(Context $ctx, \Closure $step): void
    {
        $draft = $this->draft($ctx);
        if ($draft === null || !($ctx->session->inState(self::DRAFT) || $ctx->session->inState(self::BUTTONS))) {
            $run = Broadcast::query()->where('user_id', $ctx->user->id)->where('progress_message_id', $ctx->update->messageId())->latest('id')->first();
            if ($run !== null) {
                $this->broadcasts->showProgress($run);
            } else {
                $ctx->edit(Messages::BROADCAST_EXPIRED);
            }

            return;
        }

        $step($draft);
    }

    /** @return array<string, mixed>|null The draft being put together, as the session keeps it. */
    private function draft(Context $ctx): ?array
    {
        $draft = $ctx->session->get(self::KEY);

        return is_array($draft) && is_int($draft['message_id'] ?? null) ? $draft : null;
    }

    /**
     * The draft card: what goes, how, to whom (and how many), pinned or not, with which buttons; «ارسال» only while the
     * audience reaches someone.
     *
     * @param array<string, mixed> $draft
     * @return array{string, array<string, mixed>}
     */
    private function card(array $draft): array
    {
        $audience = Audience::of((string) $draft['audience'], $draft['audience_id']);
        ['total' => $total, 'blocked' => $blocked] = $audience?->size() ?? ['total' => 0, 'blocked' => 0];
        $forward = $draft['mode'] === BroadcastMode::Forward->value;

        $text = Messages::fill(Messages::BROADCAST_DRAFT, [
            'content' => self::content($draft),
            'mode' => $forward ? Messages::BROADCAST_MODE_FORWARD : Messages::BROADCAST_MODE_COPY,
            'audience' => htmlspecialchars($audience?->label() ?? Audience::labelOf((string) $draft['audience'], $draft['audience_id'])),
            'count' => Persian::number($total),
            'blocked' => self::blocked($blocked),
            'pin' => $draft['pin'] ? Messages::BROADCAST_ON : Messages::BROADCAST_OFF,
            'buttons' => match (true) {
                $forward => Messages::BROADCAST_FORWARD_NO_BUTTONS,
                $draft['buttons'] === [] => Messages::BROADCAST_NO_BUTTONS,
                default => Messages::fill(Messages::BROADCAST_BUTTON_COUNT, ['count' => Persian::number(array_sum(array_map('count', $draft['buttons'])))]),
            },
        ]);

        $keyboard = InlineKeyboard::make()->row(
            InlineKeyboard::callback(Messages::BROADCAST_BTN_AUDIENCE, self::callback('aud')),
            InlineKeyboard::callback(Messages::fill(Messages::BROADCAST_BTN_MODE, ['mode' => $forward ? Messages::BROADCAST_BTN_FORWARD : Messages::BROADCAST_BTN_COPY]), self::callback('mode')),
        );
        $pin = InlineKeyboard::callback(Messages::fill(Messages::BROADCAST_BTN_PIN, ['state' => $draft['pin'] ? Messages::BROADCAST_ON : Messages::BROADCAST_OFF]), self::callback('pin'), $draft['pin'] ? 'success' : null);
        // A forward takes no buttons of its own.
        $forward ? $keyboard->row($pin) : $keyboard->row(InlineKeyboard::callback(Messages::BROADCAST_BTN_BUTTONS, self::callback('btn')), $pin);
        $keyboard->row(...array_filter([
            $this->dropButton(),
            $total > 0 ? InlineKeyboard::callback(Messages::fill(Messages::BROADCAST_SEND, ['count' => Persian::number($total)]), self::callback('ask'), 'success') : null,
        ]));

        return [$text, $keyboard->build()];
    }

    /**
     * What the draft sends, as its card and its question say it: the kind of message, and the start of its words.
     *
     * @param array<string, mixed> $draft
     */
    private static function content(array $draft): string
    {
        $content = Messages::BROADCAST_CONTENT[(string) $draft['content']] ?? Messages::BROADCAST_CONTENT_OTHER;
        if (is_string($draft['excerpt']) && $draft['excerpt'] !== '') {
            $content .= ' — «' . htmlspecialchars(mb_strimwidth($draft['excerpt'], 0, 60, '…')) . '»';
        }

        return $content;
    }

    /** Those of the audience who blocked the bot, beside its count: counted, never reached; nothing for none. */
    private static function blocked(int $blocked): string
    {
        return $blocked > 0 ? Messages::fill(Messages::BROADCAST_DRAFT_BLOCKED, ['count' => Persian::number($blocked)]) : '';
    }

    /** @return array<string, mixed> «❌ انصراف»: the draft dropped. */
    private function dropButton(): array
    {
        return InlineKeyboard::callback($this->texts->get(BotText::Cancel), self::callback('drop'), 'danger');
    }

    private function audienceCallback(string $key, ?int $id = null): string
    {
        return $id === null ? self::callback('aud', $key) : self::callback('aud', $key, $id);
    }

    private static function callback(int|string ...$args): string
    {
        return CallbackData::build(self::CALLBACK, ...$args);
    }

    /** «خریداران (۱۲۰)». */
    private static function option(string $label, int $count): string
    {
        return Messages::fill(Messages::BROADCAST_AUDIENCE_OPTION, ['label' => $label, 'count' => Persian::number($count)]);
    }
}
