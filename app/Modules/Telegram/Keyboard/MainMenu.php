<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Keyboard;

use App\Modules\Agency\Services\AgencySettings;
use App\Modules\Bots\CurrentBot;
use App\Modules\Discounts\Services\Perks;
use App\Modules\Referrals\Services\ReferralSettings;
use App\Modules\Rewards\Services\GiftCodeSettings;
use App\Modules\Rewards\Services\WheelSettings;
use App\Modules\Subscriptions\Services\TestAccountSettings;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Ui\AdminHandler;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Contracts\MiniAppAddress;
use App\Modules\Telegram\Emoji\EmojiMap;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Users\Models\User;

/**
 * The bot's main menu. The admin lays it out (KeyboardLayouts, "start"): which actions, in which rows, as a reply
 * keyboard or inline buttons. This class knows the actions (ACTIONS), renders the layout for a customer (hiding what is
 * switched off), and is the one place that knows which form it takes — show() sends it, screen() puts a screen it
 * opens in place of the tapped message. «📱 اپلیکیشن فروشگاه» (`app`) opens the shop's mini app: inline, its button
 * opens it; on a reply keyboard, whose web app button would give the app no launch data, it is a label like any other,
 * and its screen carries the button that opens it (MenuHandler).
 */
final class MainMenu
{
    /** What every menu screen's callback starts with — a tap on one is navigation (the dispatcher drops any flow). */
    public const PREFIX = 'menu:';

    public const PLANS = 'menu:plans';
    public const APP = 'menu:app';
    public const TEST = 'menu:test';
    public const SUBSCRIPTIONS = 'menu:subs';
    public const RENEW = 'menu:renew';
    public const WALLET = 'menu:wallet';
    public const AFFILIATES = 'menu:affiliates';
    public const AGENCY = 'menu:agency';
    public const TUTORIAL = 'menu:tutorial';
    public const SUPPORT = 'menu:support';
    public const GIFT = 'menu:gift';
    public const WHEEL = 'menu:wheel';
    public const HOME = 'menu:home';

    /** The actions whose buttons come and go with their program — the mini app's with its address (markup()). */
    private const SWITCHED = ['affiliates', 'agency', 'gift', 'wheel', 'test', 'app'];

    /** Every action a menu button can stand for: key => admin-facing title, default label, the screen it opens. */
    public const ACTIONS = [
        'buy' => ['title' => 'خرید اشتراک', 'label' => Messages::MENU_BUY, 'screen' => self::PLANS],
        'app' => ['title' => 'اپلیکیشن', 'label' => Messages::MENU_APP, 'screen' => self::APP],
        'test' => ['title' => 'اکانت تست', 'label' => Messages::MENU_TEST, 'screen' => self::TEST],
        'services' => ['title' => 'سرویس‌های من', 'label' => Messages::MENU_SERVICES, 'screen' => self::SUBSCRIPTIONS],
        'renew' => ['title' => 'تمدید سرویس', 'label' => Messages::MENU_RENEW, 'screen' => self::RENEW],
        'wallet' => ['title' => 'کیف پول + شارژ', 'label' => Messages::MENU_WALLET, 'screen' => self::WALLET],
        'affiliates' => ['title' => 'زیرمجموعه‌گیری', 'label' => Messages::MENU_AFFILIATES, 'screen' => self::AFFILIATES],
        'agency' => ['title' => 'نمایندگی', 'label' => Messages::MENU_AGENCY, 'screen' => self::AGENCY],
        'tutorial' => ['title' => 'آموزش', 'label' => Messages::MENU_TUTORIAL, 'screen' => self::TUTORIAL],
        'support' => ['title' => 'پشتیبانی', 'label' => Messages::MENU_SUPPORT, 'screen' => self::SUPPORT],
        'gift' => ['title' => 'کد هدیه', 'label' => Messages::MENU_GIFT, 'screen' => self::GIFT],
        'wheel' => ['title' => 'گردونه شانس', 'label' => Messages::MENU_WHEEL, 'screen' => self::WHEEL],
    ];

    public function __construct(
        private readonly KeyboardLayouts $layouts,
        private readonly ReferralSettings $referrals,
        private readonly AgencySettings $agency,
        private readonly GiftCodeSettings $giftCodes,
        private readonly WheelSettings $wheel,
        private readonly Perks $perks,
        private readonly TestAccountSettings $tests,
        private readonly MiniAppAddress $miniApp,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly AdminSeats $seats,
        private readonly EmojiMap $emojis,
    ) {}

    /**
     * The layout a fresh shop starts with (rows in reading order, right to left):
     *   [ خرید اشتراک ]
     *   [ اپلیکیشن فروشگاه ]          — only while the shop's mini app can be opened (markup())
     *   [ اکانت تست ]                 — only while free test accounts are switched on (markup())
     *   [ سرویس‌های من | تمدید سرویس ]
     *   [ آموزش | کیف پول + شارژ ]
     *   [ پشتیبانی | زیرمجموعه‌گیری ] — «زیرمجموعه‌گیری» only while the referral program runs (markup())
     *   [ نمایندگی ]                  — only while the agency program runs; never in an agent's bot (absent())
     *   [ کد هدیه | گردونه شانس ]     — each only while it is switched on (markup())
     */
    public static function defaultLayout(): KeyboardLayout
    {
        $button = static fn(string $action): array => ['action' => $action, 'label' => self::ACTIONS[$action]['label'], 'style' => null, 'icon' => null];

        return (new KeyboardLayout(KeyboardLayout::TYPE_REPLY, [
            [$button('buy')],
            [$button('app')],
            [$button('test')],
            [$button('services'), $button('renew')],
            [$button('tutorial'), $button('wallet')],
            [$button('support'), $button('affiliates')],
            [$button('agency')],
            [$button('gift'), $button('wheel')],
        ]))->without(...self::absent());
    }

    /**
     * The actions the current shop's menu never has: an agent's bot has no «نمایندگی».
     *
     * @return list<string>
     */
    public static function absent(): array
    {
        return CurrentBot::isMain() ? [] : ['agency'];
    }

    /** @return list<array{key: string, title: string, label: string, screen: string}> The current shop's, in the picker's order. */
    public static function actions(): array
    {
        $list = [];
        foreach (self::ACTIONS as $key => $action) {
            if (!in_array($key, self::absent(), true)) {
                $list[] = ['key' => $key] + $action;
            }
        }

        return $list;
    }

    /** Whether a menu button can stand for `$key` at all (in any shop). */
    public static function hasAction(string $key): bool
    {
        return isset(self::ACTIONS[$key]);
    }

    /** The `menu:*` callback an action's inline button carries. */
    public static function callbackFor(string $action): string
    {
        return self::ACTIONS[$action]['screen'] ?? self::HOME;
    }

    /** The menu as the admin laid it out. */
    public function layout(): KeyboardLayout
    {
        return $this->layouts->get(KeyboardLayouts::START);
    }

    /** Whether the menu is inline buttons rather than a reply keyboard. */
    public function isInline(): bool
    {
        return $this->layout()->isInline();
    }

    /**
     * Send `$text` with the menu. A reply keyboard stays on the client until a message removes it and a message carries
     * one markup, so switching to an inline menu takes two messages: `$text` removes the keyboard, the menu follows.
     */
    public function show(Context $ctx, string $text): void
    {
        if (!$this->isInline()) {
            $ctx->reply($text, ['reply_markup' => $this->markup($ctx->user)]);
            $ctx->session->markReplyKeyboard(true);

            return;
        }

        if ($ctx->session->showsReplyKeyboard()) {
            $ctx->reply($text, ['reply_markup' => ReplyKeyboard::remove()]);
            $ctx->session->markReplyKeyboard(false);
            $text = $this->texts->get(BotText::MenuPrompt);
        }
        $ctx->reply($text, ['reply_markup' => $this->markup($ctx->user)]);
    }

    /**
     * A screen the menu opens, in place of the tapped message — or, `$fresh`, as a new message (under the greeting a
     * /start link opened, or under a service's screen its «📚 آموزش اتصال» keeps); with an inline menu it also gets
     * «بازگشت» to the menu, since nothing under the text field leads back.
     */
    public function screen(Context $ctx, string $text, ?InlineKeyboard $keyboard = null, ?string $backStyle = null, bool $fresh = false): void
    {
        if ($this->isInline()) {
            $keyboard = ($keyboard ?? InlineKeyboard::make())->row($this->buttons->back(self::HOME, $backStyle));
        }

        $options = $keyboard === null ? [] : ['reply_markup' => $keyboard->build()];
        if ($fresh) {
            $ctx->reply($text, $options);
        } else {
            $ctx->edit($text, $options);
        }
    }

    /**
     * The menu's `reply_markup` for a customer, without the buttons of programs switched off (an agent keeps
     * «نمایندگی»: it is their account; the wheel is off for one without the customers' perks, Perks) — nor «📱 اپلیکیشن
     * فروشگاه» while the shop's mini app gives no address (it is off, or the shop is not on https). They stay on the
     * admin's layout and come back with their program. A layout of nothing but such buttons, all off, gives the built-in
     * menu in its form — never an empty keyboard, which Telegram refuses —, as KeyboardLayouts::get() does for one with
     * nothing left in this shop.
     *
     * @return array<string, mixed>
     */
    public function markup(User $user): array
    {
        $app = $this->miniApp->url();
        // An inline button the shop's premium emoji give an icon (EmojiMap) — its own icon, set on the keyboard, comes first.
        $markup = $this->shownWith($user, $app)->premium($this->emojis->icon(...))->markup($app === null ? [] : ['app' => $app]);

        return $this->seats->of($user) === null ? $markup : self::withManagement($markup);
    }

    /**
     * The menu as markup() shows it to `$user` — to a customer of no standing when null (no agent, the customers' perks
     * kept): what the panels count the shop's premium emoji in.
     */
    public function shown(?User $user = null): KeyboardLayout
    {
        return $this->shownWith($user, $this->miniApp->url());
    }

    /** The menu without the buttons of programs switched off, or the built-in one in its form when none is left (markup()). */
    private function shownWith(?User $user, ?string $app): KeyboardLayout
    {
        $off = array_keys(array_filter([
            'affiliates' => !$this->referrals->enabled(),
            'agency' => !$this->agency->enabled() && $user?->isAgent() !== true,
            'gift' => !$this->giftCodes->enabled(),
            'wheel' => !$this->wheel->enabled() || ($user !== null && $this->perks->withheld($user)),
            'test' => !$this->tests->enabled(),
            'app' => $app === null,
        ]));
        $layout = $this->layout();
        $shown = $layout->without(...$off);

        return $shown->rows === [] ? self::builtIn($layout)->without(...$off) : $shown;
    }

    /**
     * The menu with «⚙️ مدیریت» under it, for whoever manages the shop from the bot (AdminSeats): a label on a reply
     * keyboard, a button of the management's own on an inline one.
     *
     * @param array<string, mixed> $markup
     * @return array<string, mixed>
     */
    private static function withManagement(array $markup): array
    {
        if (isset($markup['inline_keyboard']) && is_array($markup['inline_keyboard'])) {
            $markup['inline_keyboard'][] = [['text' => AdminHandler::LABEL, 'callback_data' => Nav::to(Screens::HOME)]];
        } elseif (isset($markup['keyboard']) && is_array($markup['keyboard'])) {
            $markup['keyboard'][] = [['text' => AdminHandler::LABEL]];
        }

        return $markup;
    }

    /** @return list<string> The reply-keyboard labels to route as messages. */
    public function labels(): array
    {
        return $this->routed()->labels();
    }

    /** The screen a keyboard label opens (null for any other text). */
    public function screenFor(?string $text): ?string
    {
        $action = $this->routed()->actionFor($text);

        return $action === null ? null : self::callbackFor($action);
    }

    /**
     * The layout whose labels route: the admin's — and, while every button of it belongs to a program that may be
     * switched off (markup()), the built-in menu's after it, which stands in once they all are.
     */
    private function routed(): KeyboardLayout
    {
        $layout = $this->layout();
        if ($layout->without(...self::SWITCHED)->rows !== []) {
            return $layout;
        }

        return new KeyboardLayout($layout->type, [...$layout->rows, ...self::builtIn($layout)->rows]);
    }

    /** The built-in menu (defaultLayout()) in the form `$layout` takes: a reply keyboard or inline buttons. */
    private static function builtIn(KeyboardLayout $layout): KeyboardLayout
    {
        return new KeyboardLayout($layout->type, self::defaultLayout()->rows);
    }
}
