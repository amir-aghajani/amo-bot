<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Texts;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Providers\Models\Server;
use App\Support\Text;

/**
 * Words of the shop's own that may carry a premium emoji — a plan's, a category's or a server's name, its leading emoji
 * the premium one the shop chose for it (`emoji_id`; a server's in its `meta`) — as a bot text's value. BotTexts fills
 * it in by the text's kind: escaped, its premium emoji kept, in a text Telegram reads as HTML; as it is in a button (the
 * API client sends a label's leading premium emoji as the button's icon) or a popup (which shows it plain); set apart
 * for a Persian line (inLine()). Its `text` goes into a button's label as it is.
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

    /** A flag's letters (regional indicators): left to right, though no letter of a script (inLine()). */
    private const FLAG = '/[\x{1F1E6}-\x{1F1FF}]/u';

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

    /**
     * A name with its leading emoji as the premium emoji `$emojiId` names, when it has both; else as it is — one kept that
     * is no id (isId()) counts as none.
     */
    public static function name(string $name, ?string $emojiId): self
    {
        $leading = self::leadingEmoji($name);
        if (!self::isId($emojiId) || $leading === null) {
            return new self($name);
        }

        return new self(self::tag($emojiId, $leading) . substr($name, strlen($leading)));
    }

    /**
     * Whether `$id` is a premium emoji's id as Telegram reads one: a signed 64-bit number above zero, in ASCII digits,
     * written without a leading zero. Any other makes Telegram refuse the whole message.
     *
     * @phpstan-assert-if-true =string $id
     */
    public static function isId(mixed $id): bool
    {
        // Read back as it was written: PHP holds a number past 64 bits to the most, which is another text.
        return is_string($id) && preg_match('/^[1-9][0-9]{0,18}\z/', $id) === 1 && (string) (int) $id === $id;
    }

    /** A premium emoji's tag: the emoji `$id` names, `$emoji` (escaped where it is to be) the plain one it stands for. */
    public static function tag(string $id, string $emoji): string
    {
        return '<tg-emoji emoji-id="' . $id . '">' . $emoji . '</tg-emoji>';
    }

    /** The emoji a name starts with — one as a reader sees it, its modifiers and joiners with it —, or null. */
    public static function leadingEmoji(string $name): ?string
    {
        return preg_match('/^' . TelegramHtml::GRAPHEME . '/u', $name, $first) === 1 && TelegramHtml::isEmoji($first[0]) ? $first[0] : null;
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
        if (!self::isId($id)) {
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
     * The words set apart for a line of the bot's (what BotTexts fills in). Telegram lays a line out in the direction of
     * its first strong letter, and Persian digits count as numbers that follow the Latin letters before them: bare,
     * «Atom — ۱۵ گیگابایت / … — ۸۸۰٬۰۰۰ تومان» is laid out left to right, its «۱۵» after the price. So words with a
     * left-to-right letter go in an isolate (FSI … PDI): they keep their own order inside it (a bracket at their end
     * included), and to the line around them they are one neutral piece — the line takes its direction from its own
     * words, and what follows looks past them. A right-to-left mark (RLM) goes first, before a leading emoji: it keeps the
     * line right to left where the name starts it, and a flag's letters are left to right — a flag before Persian words
     * takes the mark too —, a premium one's as well wherever it is not lifted out as a button's icon (in a message, or a
     * button sent plain). A premium one also takes a mark after itself and its spaces, so a button whose icon it becomes
     * still starts with one (PlainWording::icon() sees through the mark before it).
     *
     * Never two LRM/RLM side by side: Telegram turns all but the last of such a run into a zero-width non-joiner (tdlib's
     * replace_offending_characters()), so a mark in a run does nothing. The isolates pass as they are.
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
        $latin = preg_match(self::LEFT_TO_RIGHT, $words) === 1;
        if (!$latin && preg_match(self::FLAG, $emoji) !== 1) {
            return $this->text;
        }

        $opened = "\u{200F}" . $emoji . ($premium ? "\u{200F}" : '');

        // The isolate takes the place of the marks of direction the name carries.
        return $latin ? $opened . Text::isolated(Text::undirected($words)) : $opened . $words;
    }

    /** The words as they are, a premium emoji's tag and all: what goes into a button's label. */
    public function __toString(): string
    {
        return $this->text;
    }
}
