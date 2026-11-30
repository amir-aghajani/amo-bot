<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Texts;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Providers\Models\Server;

/**
 * Words of the shop's own that may carry a premium emoji — a plan's, a category's or a server's name, its leading emoji
 * the premium one the shop chose for it (`emoji_id`; a server's in its `meta`) — as a bot text's value: BotTexts fills it in by the text's kind, escaped with
 * its premium emoji kept in a text Telegram reads as HTML, as it is in a button (the API client sends a label's leading
 * premium emoji as the button's icon) or a popup (which shows it plain), set apart for a Persian line (inLine()). Its
 * `text` goes into a button's label as it is.
 *
 * The name itself stays plain everywhere — the panels, the mini app, the website, the reports —, its leading emoji the
 * plain one; only the bot draws it premium.
 */
final readonly class PremiumText implements \Stringable
{
    public const ID_REFUSED = 'شناسه ایموجی پرمیوم یک عدد است؛ آن را از «ایموجی پرمیوم» انتخاب کنید.';
    public const NO_EMOJI = 'ایموجی پرمیوم جای ایموجی اول نام می‌نشیند؛ نام را با یک ایموجی شروع کنید، یا ایموجی پرمیوم را بردارید.';
    public const TAG_IN_NAME = 'ایموجی پرمیوم را در خود نام ننویسید؛ آن را با «ایموجی پرمیوم» کنار نام انتخاب کنید.';

    /** A letter written left to right: one outside the right-to-left scripts (inLine()). */
    private const LEFT_TO_RIGHT = '/(?![\p{Arabic}\p{Hebrew}\p{Syriac}\p{Thaana}\p{Nko}])\p{L}/u';

    /** @param string $text Plain words, a premium emoji in them as PlainWording writes one */
    private function __construct(public string $text) {}

    /** A plan's name as the bot writes it. */
    public static function plan(Plan $plan): self
    {
        return self::name($plan->name, $plan->emoji_id);
    }

    /** A category's name as the bot writes it. */
    public static function category(PlanCategory $category): self
    {
        return self::name($category->name, $category->emoji_id);
    }

    /** A server's (a location's) name as the bot writes it. */
    public static function server(Server $server): self
    {
        return self::name($server->name, $server->emojiId());
    }

    /** A name with its leading emoji as the premium emoji `$emojiId` names, when it has both; else as it is. */
    public static function name(string $name, ?string $emojiId): self
    {
        $leading = self::leadingEmoji($name);
        if ($emojiId === null || $leading === null) {
            return new self($name);
        }

        return new self('<tg-emoji emoji-id="' . $emojiId . '">' . $leading . '</tg-emoji>' . substr($name, strlen($leading)));
    }

    /** The emoji a name starts with — one as a reader sees it, its modifiers and joiners with it —, or null. */
    public static function leadingEmoji(string $name): ?string
    {
        return preg_match('/^\X/u', $name, $first) === 1 && TelegramHtml::isEmoji($first[0]) ? $first[0] : null;
    }

    /**
     * The premium emoji of a name (a plan's, a category's) as the request gives it in `emoji_id` — its id, or blank or
     * null for none; left out, the one it had while the name still starts with an emoji —, what is wrong put in
     * `$errors` (under `name` or `emoji_id`). A name never carries one's tag itself: the shop's other doors show it plain.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    public static function nameEmoji(array $input, string $name, ?string $had, array &$errors): ?string
    {
        if (stripos($name, '<tg-emoji') !== false) {
            $errors['name'][] = self::TAG_IN_NAME;

            return null;
        }
        $leading = self::leadingEmoji($name);
        if (!array_key_exists('emoji_id', $input)) {
            return $leading === null ? null : $had;
        }

        $id = $input['emoji_id'];
        if ($id === null || $id === '') {
            return null;
        }
        if (!is_string($id) || preg_match('/^\d{1,20}$/D', $id) !== 1) {
            $errors['emoji_id'][] = self::ID_REFUSED;

            return null;
        }
        if ($leading === null) {
            $errors['name'][] = self::NO_EMOJI;

            return null;
        }

        return $id;
    }

    /**
     * The words set apart for a line of the bot's (what BotTexts fills in): a name with a left-to-right letter in it goes
     * between right-to-left marks. Telegram lays a line out in the direction of its first letter, and Persian digits count
     * as numbers that follow the Latin letters before them: bare, «Atom — ۱۵ گیگابایت / …» is laid out left to right, its
     * «۱۵» beside the name. The first mark keeps the line right to left when the name starts it, the last keeps what
     * follows off the name. The first goes before a leading emoji: a flag's letters are left to right, and would set the
     * line's direction — a premium one's too, wherever it is not lifted out as a button's icon: in a message, and wherever
     * it shows plain (a message or a button sent plain). A premium one also takes a mark after itself and its spaces, so a
     * button whose icon it becomes still starts with one (PlainWording::icon() sees through the mark before it). A name
     * that starts left to right («Atom», «2X Pro») also takes a left-to-right mark on each side, inside those, to keep its
     * own order (a bracket at its end included). A name without a left-to-right letter is left as it is.
     */
    public function inLine(): string
    {
        $premium = str_starts_with($this->text, '<tg-emoji');
        $lead = $premium
            ? (int) strpos($this->text, '</tg-emoji>') + strlen('</tg-emoji>')
            : strlen(self::leadingEmoji($this->text) ?? '');
        $lead += strspn($this->text, ' ', $lead);
        $emoji = substr($this->text, 0, $lead);
        $words = substr($this->text, $lead);
        if (preg_match(self::LEFT_TO_RIGHT, $words) !== 1) {
            return $this->text;
        }

        $opened = "\u{200F}" . $emoji . ($premium ? "\u{200F}" : '');
        $rightToLeft = preg_match('/\p{L}/u', $words, $first) === 1 && preg_match(self::LEFT_TO_RIGHT, $first[0]) !== 1;

        return $rightToLeft ? $opened . $words . "\u{200F}" : $opened . "\u{200E}" . $words . "\u{200E}\u{200F}";
    }

    /** The words as they are, a premium emoji's tag and all: what goes into a button's label. */
    public function __toString(): string
    {
        return $this->text;
    }
}
