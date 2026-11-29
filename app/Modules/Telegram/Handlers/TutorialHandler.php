<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\TutorialSender;
use Illuminate\Database\Eloquent\Builder;

/**
 * «📚 آموزش», each shop's own (BelongsToBot):
 *   menu:tutorial[:{page}]      → home(): the shop's intro (BotText::Tutorial) with a button per device customers see —
 *                                 switched on, with a guide switched on —, two a row in the shop's order; with none, the
 *                                 intro alone, as before devices were
 *   tut:p:{device}[:{page}]     → the device: its name and note, a button per guide switched on (⭐ for a featured one)
 *                                 and «⬅️ بازگشت» to the devices
 *   tut:g:{device}:{guide}      → «⏳ در حال فرستادن آموزش…», then the guide as TutorialSender sends it — its media, then
 *                                 its text with its links and «⬅️ بازگشت», which turns that text into its device's screen
 *                                 again —; the device's screen it was tapped on gives way to it (deleted once the guide
 *                                 went). Tapped again — or another guide — while it goes, the popup alone
 * A button tapped since its device or guide went (deleted, switched off) says so in a popup and shows the level it was
 * on as it is now (the devices, when its device went too).
 */
final class TutorialHandler implements Handler
{
    public const PREFIX = 'tut:';

    private const PLATFORM = 'p';
    private const GUIDE = 'g';

    /** What a featured guide's button starts with («پیشنهادی»). */
    private const FEATURED = '⭐';

    public function __construct(
        private readonly MainMenu $menu,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly TutorialSender $sender,
    ) {}

    /** The devices at that page. */
    public static function listCallback(int $page): string
    {
        return $page > 1 ? CallbackData::build(MainMenu::TUTORIAL, $page) : MainMenu::TUTORIAL;
    }

    /** A device's guides, at that page. */
    public static function platformCallback(int $platformId, int $page = 1): string
    {
        return CallbackData::build(self::PREFIX . self::PLATFORM, $platformId, ...$page > 1 ? [$page] : []);
    }

    /** A guide, from its device's screen (where a guide gone since leads back to). */
    public static function guideCallback(int $platformId, int $guideId): string
    {
        return CallbackData::build(self::PREFIX . self::GUIDE, $platformId, $guideId);
    }

    public function handle(Context $ctx): void
    {
        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        match ($args[0] ?? '') {
            self::PLATFORM => $this->platform($ctx, (int) ($args[1] ?? 0), (int) ($args[2] ?? 1)),
            self::GUIDE => $this->guide($ctx, (int) ($args[1] ?? 0), (int) ($args[2] ?? 0)),
            default => $this->home($ctx),
        };
    }

    /**
     * The intro and a button per device customers see, paged past one keyboard's worth (Buttons::LIST_PAGE); a device's
     * premium emoji is its button's icon (PremiumText, as a plan category's).
     */
    public function home(Context $ctx, int $page = 1): void
    {
        $platforms = self::shown();
        if ($platforms === []) {
            $this->menu->screen($ctx, $this->texts->get(BotText::Tutorial));

            return;
        }

        [$shown, $page, $pages] = Buttons::slice($platforms, $page);
        $buttons = array_map(static fn(TutorialPlatform $platform): array => InlineKeyboard::callback(PremiumText::name($platform->name, $platform->emoji_id)->text, self::platformCallback($platform->id)), $shown);
        $keyboard = InlineKeyboard::make()->grid($buttons, 2);
        $text = $this->buttons->paged($keyboard, $this->texts->get(BotText::Tutorial), $page, $pages, self::listCallback(...));
        $this->menu->screen($ctx, $text, $keyboard);
    }

    /** `tut:p:{device}[:{page}]`: the device's screen, in place of the tapped message; one customers no longer see, the devices. */
    private function platform(Context $ctx, int $platformId, int $page): void
    {
        $platform = TutorialPlatform::active()->find($platformId);
        $guides = $platform === null ? [] : array_values($platform->guides()->where('is_active', true)->get()->all());
        if ($platform === null || $guides === []) {
            $this->gone($ctx);
            $this->home($ctx);

            return;
        }

        [$shown, $page, $pages] = Buttons::slice($guides, $page);
        $buttons = array_map(static fn(TutorialGuide $guide): array => InlineKeyboard::callback(self::label($guide), self::guideCallback($platform->id, $guide->id)), $shown);
        $keyboard = InlineKeyboard::make()->grid($buttons, 1);
        $text = $this->buttons->paged($keyboard, $this->texts->render(BotText::TutorialPlatform, [
            'platform' => PremiumText::name($platform->name, $platform->emoji_id),
            // The shop's own Telegram HTML, checked as the bot texts are when it was saved (Tutorials\Support\Words::html()).
            'platform_note' => Html::of($platform->note === null ? '' : "\n\n" . $platform->note),
        ]), $page, $pages, static fn(int $at): string => self::platformCallback($platform->id, $at));
        $ctx->edit($text, ['reply_markup' => $keyboard->row($this->buttons->back(MainMenu::TUTORIAL))->build()]);
    }

    /**
     * `tut:g:{device}:{guide}`: the guide sent, its text message's buttons its links and «⬅️ بازگشت» to its device (where
     * it is now: it may have moved). The tap is answered first, with a word that it is on its way (BotText::
     * TutorialSending) — a big video's first upload takes a while, and the spinner would wait on it —; tapped again, or
     * another guide tapped, while it still goes, the same word and nothing sent (TutorialSender::sendGuideOnce(): one
     * guide at a time a chat); a chat that blocked the bot gets no upload (the sender asks Telegram first). The device's
     * screen is deleted once the guide went (best effort: one past Telegram's 48 hours stays, and still works), so the
     * guide's text is the one screen left. A guide customers no longer see (its device switched off too) redraws the
     * device's screen it was tapped on.
     */
    private function guide(Context $ctx, int $platformId, int $guideId): void
    {
        $guide = TutorialGuide::active()->with(['platform', 'media'])->find($guideId);
        if ($guide === null || !$guide->platform->is_active) {
            $this->gone($ctx);
            $this->platform($ctx, $platformId, 1);

            return;
        }

        $ctx->answer($this->texts->get(BotText::TutorialSending));
        if ($this->sender->sendGuideOnce($ctx, $guide, [...TutorialSender::linkButtons($guide), [$this->buttons->back(self::platformCallback($guide->platform_id))]]) !== null) {
            $ctx->delete();
        }
    }

    /** The popup of a button whose device or guide went (Context::answer() sends only a tap's first). */
    private function gone(Context $ctx): void
    {
        $ctx->answer($this->texts->get(BotText::TutorialGone), alert: true);
    }

    /**
     * The devices customers see: switched on, with a guide switched on, in the shop's order.
     *
     * @return list<TutorialPlatform>
     */
    private static function shown(): array
    {
        return array_values(TutorialPlatform::active()->whereHas('guides', static fn(Builder $guides): Builder => $guides->where('is_active', true))->get()->all());
    }

    /**
     * A guide's button: its title — its leading emoji the premium one where it has one, which the button shows as its
     * icon (PlainWording) —, after ⭐ when it is featured. Telegram draws the icon before the whole label, so a featured
     * one's star goes after the premium emoji's tag: before it, PlainWording would take the tag as the icon in the
     * star's place, and the star would be lost.
     */
    private static function label(TutorialGuide $guide): string
    {
        $title = PremiumText::name($guide->title, $guide->emoji_id)->text;
        if (!$guide->featured) {
            return $title;
        }

        $end = str_starts_with($title, '<tg-emoji') ? strpos($title, '</tg-emoji>') : false;
        if ($end === false) {
            return self::FEATURED . ' ' . $title;
        }
        $tag = substr($title, 0, $end + strlen('</tg-emoji>'));

        return $tag . ' ' . self::FEATURED . ' ' . ltrim(substr($title, strlen($tag)));
    }
}
