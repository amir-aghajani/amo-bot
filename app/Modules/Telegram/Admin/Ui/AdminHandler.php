<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Core\Support\FileLock;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\ForAdmins;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Handlers\FallbackHandler;
use App\Modules\Telegram\Texts\EntityHtml;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Telegram\Update\Dispatcher;

/**
 * The shop's management in its bot's private chat: `/admin` (or `/panel`) and the «⚙️ مدیریت» button open it, its
 * buttons (Nav::PREFIX) move through its screens, and the chat's answers to its questions (Admin::INPUT) go to the
 * screen that asked. Only a seat (AdminSeats: the owner's linked account and the main bot's admins, an agent in their
 * own bot and its admins) gets anything: anyone else is answered as an unknown command or button is.
 *
 * One message is the management's window: a tap edits it in place; a command, the button or a typed answer sends it
 * anew at the bottom of the chat and takes the last one away — and one Telegram would not take away does nothing any
 * more but show its screen (tapped()). A typed answer is deleted once read — a token, a password or a card number typed
 * into a settings card does not stay in the chat; a secret that does all the same is said to. A refusal of the panel's (ApiRefusal) is said
 * in a popup for a tap — over the window, whole, past what a popup holds (over()) —, and over the question for a typed
 * answer, which still waits. A button of an older window — its screen gone, its data unreadable, or no longer the
 * seat's — opens the home, saying so (Words::OLD_BUTTON). Admins read full Toman (ForAdmins): it runs outside the
 * customers' price style — but for one who is no seat, answered as a customer (Dispatcher::asCustomer()).
 */
final class AdminHandler implements Handler, ForAdmins
{
    /** The menu button that opens it (MainMenu adds it for a seat). */
    public const LABEL = '⚙️ مدیریت';

    /** What the chat keeps of the window: its message's id. */
    private const MESSAGE = 'msg';

    /** Set while that message does not show the chat's last screen (show()). */
    private const BEHIND = 'behind';

    /**
     * @param string $turns The folder of the chats' turns (a lock file a chat)
     */
    public function __construct(
        private readonly AdminSeats $seats,
        private readonly PanelBridge $bridge,
        private readonly Screens $screens,
        private readonly FallbackHandler $fallback,
        private readonly Dispatcher $dispatcher,
        private readonly string $turns,
    ) {}

    /**
     * The update in the chat's turn: a second tap at once (a webhook takes both together) waits for the first, then reads
     * the chat as the first left it — a draft the first saved and ended is gone for it, so nothing is done twice. What the
     * screens kept is saved whatever came of the update: a change the panel made and a Telegram call that failed after it
     * leave no draft to make it again. Someone with no seat waits for no turn: a stranger's /admin leaves no lock file.
     */
    public function handle(Context $ctx): void
    {
        if ($this->seats->of($ctx->user) === null) {
            $this->unknown($ctx);

            return;
        }
        $turn = FileLock::wait($this->turns . '/' . CurrentBot::id() . '-' . $ctx->chatId() . '.lock');
        try {
            $ctx->session->reload();
            // The question a tap of one of its own buttons finds waiting, for a tap the panel refuses (tapped()).
            $state = $ctx->session->state();
            $kept = $ctx->session->get('adm_prompt');
            $waiting = $ctx->update->isCallback() && $state !== null && $ctx->session->inState(Admin::INPUT) && self::asks($kept, $ctx->update->callbackData()) ? [$state, $kept] : null;
            // A tap, a command or the button is navigation: the flow the Dispatcher left — read again just now — is left,
            // a question waiting too. Any other message at a question is its answer.
            if ($ctx->update->isCallback() || $ctx->update->isCommand() || !$ctx->session->inState(Admin::INPUT) || trim((string) $ctx->update->text()) === self::LABEL) {
                $ctx->session->clear();
            }
            $this->serve($ctx, $waiting);
        } finally {
            $ctx->session->save();
            $turn?->release();
        }
    }

    /**
     * Whether `$data` is one of the waiting question's own buttons (Prompt::keep()) — a quick pick, «🗑 خالی کردن»,
     * «↩️ پیش‌فرض», a step's way on —: never its way out, nor a button of another window.
     */
    private static function asks(mixed $kept, ?string $data): bool
    {
        if (!is_array($kept) || $data === null) {
            return false;
        }
        $markups = [...(is_array($kept['choices'] ?? null) ? $kept['choices'] : []), $kept['clear'] ?? null, $kept['reset'] ?? null, ...(is_array($kept['ways'] ?? null) ? $kept['ways'] : [])];
        foreach ($markups as $markup) {
            if (is_array($markup) && ($markup['callback_data'] ?? null) === $data) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{0: string, 1: mixed}|null $waiting The question a tap of one of its own buttons found waiting: its
     *                                                 state and what it kept
     */
    private function serve(Context $ctx, ?array $waiting): void
    {
        $fact = $ctx->session->get(Admin::FACT, []);
        $shop = is_array($fact) && is_int($fact['shop'] ?? null) ? $fact['shop'] : null;
        $seat = $this->seats->of($ctx->user, $shop);
        if ($seat === null) {
            $this->unknown($ctx);

            return;
        }
        $admin = new Admin($ctx, $seat, $this->bridge->for($seat), $this->screens);
        if ($shop !== null && $seat->shop()->id !== $shop) {
            $this->shopGone($admin);

            return;
        }

        if ($ctx->update->isCallback()) {
            $this->tapped($admin, $waiting);
        } elseif ($ctx->session->inState(Admin::INPUT)) {
            $this->answered($admin);
        } else {
            $this->show($admin, $this->screens->home()->show($admin, []), fresh: true);
        }
    }

    /** No seat: any question left waiting ends, and the answer is an unknown command's, a customer's in their style. */
    private function unknown(Context $ctx): void
    {
        if ($ctx->session->inState(Admin::INPUT)) {
            $ctx->session->clear();
        }
        $this->dispatcher->asCustomer($ctx, $this->fallback);
    }

    /**
     * The shop the owner picked is gone (deleted since): the seat is back on its own (AdminSeats::of()), the pick and the
     * other shop's screens' state dropped (Admin::forgetShop()), and this update — a tap or an answer meant for the other
     * shop — is done nowhere: the home, saying so. A typed answer is deleted once read, as any answer is.
     */
    private function shopGone(Admin $admin): void
    {
        $ctx = $admin->ctx;
        $answer = !$ctx->update->isCallback() && $ctx->session->inState(Admin::INPUT);
        $ctx->session->clear();
        $admin->forgetShop();
        try {
            $this->show($admin, $this->screens->home()->show($admin, [])->notices(['⚠️ ' . Words::SHOP_GONE]), fresh: !$ctx->update->isCallback());
        } finally {
            if ($answer) {
                $ctx->deleteIncoming();
            }
        }
    }

    /**
     * A button of the window pressed: its screen's action, shown in place. Telegram keeps every message, its buttons
     * pressable, so an action does what it says from the live window alone (the chat's MESSAGE): from any other message —
     * or in a chat that knows of no window — it opens its screen as it now stands (Screen::opensAt()), saying so, and the
     * admin presses again. What only moves around (Nav::moves()) works from anywhere. Either way the message tapped is
     * the window from then on (keep()).
     *
     * Any question waiting was left (handle()): what is typed next is no answer to it — unless the panel refused a tap
     * of one of the question's own buttons (its «🗑 خالی کردن», a ready answer): nothing was done and the window still
     * shows the question, so it still waits (`$waiting`), and what is typed next is its answer, deleted once read as any
     * answer is. Its «✖️ انصراف» leaves it whatever comes of it.
     *
     * @param array{0: string, 1: mixed}|null $waiting The question a tap of one of its own buttons found waiting: its
     *                                                 state and what it kept
     */
    private function tapped(Admin $admin, ?array $waiting): void
    {
        $ctx = $admin->ctx;
        $route = Nav::parse($ctx->update->callbackData());
        $screen = $route === null ? null : $this->screens->get($route['screen']);
        if ($route === null || $screen === null || !$screen->allows($admin->seat)) {
            // A button of an older window — its screen gone, its data unreadable, or no longer the seat's —: the home,
            // never an error.
            $this->show($admin, $this->screens->home()->show($admin, [])->notices(['⚠️ ' . Words::OLD_BUTTON]), fresh: false);

            return;
        }

        try {
            if (!Nav::moves($route['action']) && !$this->isLive($ctx)) {
                $this->show($admin, $screen->show($admin, $screen->opensAt($route['args']))->notices(['⚠️ ' . Words::OLD_WINDOW]), fresh: false);

                return;
            }
            $view = $route['action'] === Nav::SHOW ? $screen->show($admin, $route['args']) : $screen->act($admin, $route['action'], $route['args']);
        } catch (ApiRefusal $refusal) {
            $words = $refusal->lines();
            $asked = $waiting !== null && !$ctx->session->inState(Admin::INPUT) && is_array($waiting[1]) ? $waiting[1] : null;
            if (!Admin::fits($words)) {
                // Too long for a popup: over the window, whole — the question asked again as it was, or the window as
                // it stands.
                if ($asked !== null) {
                    $this->show($admin, $admin->ask(Prompt::kept($asked), again: true)->notices(['⚠️ ' . $words]), fresh: false);

                    return;
                }
                if ($this->over($ctx, ['⚠️ ' . $words])) {
                    return;
                }
            }
            if ($asked !== null && $waiting !== null) {
                $ctx->session->enter($waiting[0], ['adm_prompt' => $asked]);
            }
            $ctx->answer($words, alert: true);

            return;
        }
        $this->show($admin, $view, fresh: false);
    }

    /**
     * Words too long for a popup (Admin::fits()) — a refusal, a tap's notices —, over the window tapped as it stands, as
     * a screen's notices are drawn (View): its words read back from the message (EntityHtml) and its buttons as they
     * are, the words atop it, whole — as a screen says a refusal over itself (ImportsScreen::refused()), for any screen.
     * A warning said over it before goes (the screen drawn again would not keep it either), so two never stack. The
     * words alone over the buttons when both would pass a message's length. False for a picture's window (its picture
     * is not at hand to draw again) and for an older one (its buttons would come alive again): the popup, cut, says it.
     *
     * @param list<string> $lines
     */
    private function over(Context $ctx, array $lines): bool
    {
        $message = $ctx->update->isCallback() ? $ctx->update->message() ?? [] : [];
        if (!is_string($message['text'] ?? null) || !$this->isLive($ctx)) {
            return false;
        }
        $text = implode("\n", array_map(static fn(string $line): string => '<b>' . Fmt::e($line) . '</b>', $lines));
        $entities = is_array($message['entities'] ?? null) ? array_values(array_filter($message['entities'], is_array(...))) : [];
        $window = preg_replace('/^(?:<b>⚠️ [^<]*<\/b>\n)+\n/u', '', EntityHtml::of($message['text'], $entities), 1) ?? '';
        if (TelegramHtml::visibleLength($text . "\n\n" . $window) <= Limits::MESSAGE) {
            $text .= "\n\n" . $window;
        }
        $markup = is_array($message['reply_markup'] ?? null) ? $message['reply_markup'] : ['inline_keyboard' => []];
        $this->keep($ctx, $ctx->edit($text, ['reply_markup' => $markup, 'link_preview_options' => ['is_disabled' => true]]));

        return true;
    }

    /**
     * A message at a question: the screen that asked takes it; refused, the question stays, the refusal over it. The
     * message is taken away once read, whatever came of it.
     */
    private function answered(Admin $admin): void
    {
        $ctx = $admin->ctx;
        $kept = $ctx->session->get('adm_prompt');
        try {
            $screen = is_array($kept) && is_string($kept['screen'] ?? null) ? $this->screens->get($kept['screen']) : null;
            if (!is_array($kept) || $screen === null || !$screen->allows($admin->seat)) {
                $ctx->session->clear();
                $this->show($admin, $this->screens->home()->show($admin, []), fresh: true);

                return;
            }
            $prompt = Prompt::kept($kept);
            $answer = new Answer($ctx->update, $ctx->api);
            if (!$prompt->file && $answer->text() === '') {
                $this->show($admin, $admin->ask($prompt, again: true)->notices(['⚠️ پاسخ را به صورت متن بفرستید.']), fresh: true);

                return;
            }

            $ctx->session->clear();
            try {
                $view = $screen->input($admin, $prompt->action, array_map(strval(...), $prompt->args), $answer);
            } catch (ApiRefusal $refusal) {
                // The question again, as it was asked, the refusal over it.
                $this->show($admin, $admin->ask($prompt, again: true)->notices(['⚠️ ' . $refusal->lines()]), fresh: true);

                return;
            }
            $this->show($admin, $view, fresh: true);
        } finally {
            // Best effort: a message past what Telegram lets a bot delete stays — said of a secret, which the question
            // promised would go, under the message itself.
            if (!$ctx->deleteIncoming() && is_array($kept) && ($kept['secret'] ?? false) === true) {
                $ctx->reply(Words::SECRET_STAYS, ['reply_parameters' => ['message_id' => $ctx->update->messageId(), 'allow_sending_without_reply' => true]]);
            }
        }
    }

    /**
     * Show `$view` in the window: in place for a tap, else as a new message — the last window taken away.
     */
    private function show(Admin $admin, View $view, bool $fresh): void
    {
        $ctx = $admin->ctx;
        if ($view->stays()) {
            // A tap answered by a toast alone: the window is left as it is — words for the next screen said in a popup,
            // or over the window when they run past what one holds (over()).
            $notices = $admin->takeNotices();
            if ($notices !== [] && (Admin::fits(implode("\n", $notices)) || !$this->over($ctx, $notices))) {
                $ctx->answer(implode("\n", $notices), alert: true);
            }

            return;
        }
        $view->notices($admin->takeNotices());
        if (!$view->isTransient()) {
            $admin->here($view->trail());
        }
        // Until it is drawn (keep()): what the screens kept is saved even when Telegram fails to draw it.
        $ctx->session->put(Admin::FACT, [self::BEHIND => true] + $this->fact($ctx));
        $options = ['reply_markup' => $view->keyboard(), 'link_preview_options' => ['is_disabled' => true]];
        $photo = $view->photo();

        if (!$fresh && $ctx->update->isCallback()) {
            // A screen that turns from text to a picture or back takes a new message: the window is that one.
            $this->keep($ctx, $photo !== null
                ? $ctx->editPhoto($photo->bytes, $photo->filename, ['caption' => $view->text(), 'reply_markup' => $view->keyboard()])
                : $ctx->edit($view->text(), $options));

            return;
        }

        $sent = $photo !== null
            ? $ctx->api->sendPhoto($ctx->chatId(), $photo->bytes, $photo->filename, ['caption' => $view->text(), 'reply_markup' => $view->keyboard()])
            : $ctx->reply($view->text(), $options);
        $this->keep($ctx, is_int($sent['message_id'] ?? null) ? $sent['message_id'] : null);
    }

    /**
     * Whether the message tapped is the chat's live window, showing what the chat last came to: a screen Telegram would
     * not draw (BEHIND) left it showing what was before.
     */
    private function isLive(Context $ctx): bool
    {
        $fact = $this->fact($ctx);

        return is_int($fact[self::MESSAGE] ?? null) && $fact[self::MESSAGE] === $ctx->update->messageId() && !isset($fact[self::BEHIND]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fact(Context $ctx): array
    {
        $fact = $ctx->session->get(Admin::FACT, []);

        return is_array($fact) ? $fact : [];
    }

    /**
     * Message `$messageId` is the window now, the last one taken away — but for the one tapped, which the edit itself put
     * the view in, or replaced. Best effort: one gone already, or past the two days Telegram lets a bot delete in, stays
     * above, its actions dead (tapped()).
     */
    private function keep(Context $ctx, ?int $messageId): void
    {
        $fact = $this->fact($ctx);
        $previous = $fact[self::MESSAGE] ?? null;
        if (is_int($previous) && $previous !== $messageId && !($ctx->update->isCallback() && $previous === $ctx->update->messageId())) {
            $ctx->deleteMessage($previous);
        }
        $fact[self::MESSAGE] = $messageId;
        unset($fact[self::BEHIND]);
        $ctx->session->put(Admin::FACT, $fact);
    }
}
