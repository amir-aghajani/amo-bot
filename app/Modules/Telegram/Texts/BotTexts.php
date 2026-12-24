<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Texts;

use App\Core\Exceptions\ValidationException;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Emoji\EmojiMap;
use App\Modules\Telegram\Messages;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Validation;

/**
 * The bot's texts as the admin worded them («متن‌های ربات»), kept in the settings under `bot.text.<key>`. A wording
 * equal to the default is not stored, so an improved default still reaches the shop. A wording is checked before it is
 * stored (length, variables, Telegram HTML): a text Telegram refuses would leave the customer with nothing.
 *
 * Escaping happens here alone: a value is plain text, escaped into an HTML text and left as it is in a popup or a
 * button; a part (an Html, from part()) goes into another text as it is. A popup or a button may carry premium emoji
 * (PlainWording): a button's becomes its icon as it is sent, a popup shows their plain emoji. A plan's or a category's
 * name comes as a PremiumText: escaped with its premium emoji kept where Telegram reads HTML, as it is elsewhere — set
 * apart with direction marks when it has Latin letters (PremiumText::inLine()). A value that starts with a handle or a
 * row's number takes a left-to-right mark where words come before it on its line (marked()).
 */
final class BotTexts
{
    /** A `%name%` in a text, its name captured: what the bot fills in. */
    public const VARIABLE = '/%([A-Za-z_][A-Za-z0-9_]*)%/';

    private const PREFIX = 'bot.text.';
    /** An amount of money in a sample, as Money::format() writes it: «۱۲۰٬۰۰۰ تومان». */
    private const MONEY = '/(?<![۰-۹٬٫])([۰-۹][۰-۹٬]*) ' . Money::UNIT . '/u';

    private const EMPTY = 'متن نمی‌تواند خالی باشد.';

    public function __construct(
        private readonly Settings $settings,
        private readonly EmojiMap $emojis,
        private readonly PriceDisplay $prices,
    ) {}

    /** A text without variables (one with them is render()'s). */
    public function get(BotText $text): string
    {
        return $this->compose(self::whole($text), []);
    }

    /** A text without variables, ready for a message: a popup's text, sent as a message instead, is escaped. */
    public function message(BotText $text): string
    {
        return $text->spec()->kind->html() ? $this->get($text) : $this->inMessage($text)->html;
    }

    /**
     * A popup's or a button's text without variables, to go into a message as a variable's value (a button's label named in
     * a text): escaped, its premium emoji kept.
     */
    public function inMessage(BotText $text): Html
    {
        if ($text->spec()->kind->html()) {
            throw new \LogicException("The bot text \"{$text->value}\" is HTML already: get() it.");
        }

        return Html::of(PlainWording::html($this->get($text)));
    }

    /**
     * The text with exactly its declared variables filled in (a mismatch is the code's mistake, a LogicException).
     *
     * @param array<string, scalar|Html|PremiumText> $values
     */
    public function render(BotText $text, array $values): string
    {
        return $this->compose(self::whole($text), $values);
    }

    /**
     * A part (TextKind::Part) with its variables filled, as Html for another text to take in; empty when the admin
     * emptied it.
     *
     * @param array<string, scalar|Html|PremiumText> $values
     */
    public function part(BotText $text, array $values = []): Html
    {
        if ($text->spec()->kind !== TextKind::Part) {
            throw new \LogicException("The bot text \"{$text->value}\" is not a part: get() or render() it.");
        }

        return Html::of($this->compose($text, $values));
    }

    /** The greeting: by the customer's Telegram name when they have one. */
    public function welcome(?string $name): string
    {
        return $name === null ? $this->get(BotText::WelcomeNameless) : $this->render(BotText::Welcome, ['name' => $name]);
    }

    /**
     * Texts one under another with a blank line between; an emptied part leaves no gap, and a part's own leading line
     * breaks give way to the blank line.
     */
    public static function paragraphs(string|Html ...$texts): string
    {
        $texts = array_map(static fn(string|Html $text): string => ltrim((string) $text, "\n"), $texts);

        return implode("\n\n", array_filter($texts, static fn(string $text): bool => $text !== ''));
    }

    /** Whether the admin reworded the text (a wording other than the default is stored). */
    public function isCustomized(BotText $text): bool
    {
        return is_string($this->settings->get(self::key($text)));
    }

    /**
     * Check and store the admin's wording (the default's own wording clears it).
     *
     * @throws ValidationException on `value`
     */
    public function save(BotText $text, mixed $input): void
    {
        if (!is_string($input)) {
            throw new ValidationException(['value' => ['متن را وارد کنید.']]);
        }

        $spec = $text->spec();
        $value = str_replace(["\r\n", "\r"], "\n", $input);
        // A part keeps its leading line breaks: they are how it sits in the text that takes it in.
        $value = $spec->kind === TextKind::Part ? rtrim($value) : trim($value);

        $problem = self::problem($spec, $value);
        if ($problem !== null) {
            throw new ValidationException(['value' => [$problem]]);
        }

        if ($value === $spec->default) {
            $this->settings->forget(self::key($text));
        } else {
            $this->settings->set(self::key($text), $value);
        }
    }

    /** Back to the shop's wording. */
    public function reset(BotText $text): void
    {
        $this->settings->forget(self::key($text));
    }

    /**
     * What is wrong with a wording, worded for the admin, or null — the first of, in order: empty; too long; a button on
     * two lines; a variable it does not have, or one it must keep, missing; a tag but a premium emoji where there is no
     * formatting, or a premium emoji there where it cannot be (PlainWording::problem()), or HTML Telegram would not take —
     * a variable carrying tags inside `<code>` or `<pre>` too (tagsInCode()); blank as Telegram reads it (blank()).
     */
    public static function problem(TextSpec $spec, string $value): ?string
    {
        $kind = $spec->kind;
        if ($value === '' && $kind !== TextKind::Part) {
            return self::EMPTY;
        }
        // Counted as Telegram counts what the customer sees: UTF-16 units, tags free (a premium emoji as its plain one).
        if (($kind->html() ? TelegramHtml::visibleLength($value) : Limits::length(PlainWording::shown($value))) > $kind->limit()) {
            return Validation::tooLong('متن', $kind->limit());
        }
        if ($kind === TextKind::Button && str_contains($value, "\n")) {
            return 'متن دکمه باید یک خط باشد.';
        }

        preg_match_all(self::VARIABLE, $value, $matches);
        foreach (array_unique($matches[1]) as $name) {
            if (!array_key_exists($name, $spec->variables)) {
                return $spec->variables === []
                    ? "این متن متغیری ندارد؛ %{$name}% را بردارید."
                    : "متغیر %{$name}% در این متن وجود ندارد.";
            }
        }
        foreach ($spec->required as $name) {
            if (!in_array($name, $matches[1], true)) {
                return "متغیر %{$name}% باید در متن بماند.";
            }
        }

        $markup = $kind->html() ? TelegramHtml::problem($value) ?? self::tagsInCode($value) : PlainWording::problem($kind, $value);
        if ($markup !== null) {
            return $markup;
        }

        return $kind !== TextKind::Part && self::blank($kind, $value) ? self::EMPTY : null;
    }

    /**
     * A variable whose value carries tags (TextCatalog::HTML_VARIABLES: `%configs%`'s own `<code>`) inside `<code>` or
     * `<pre>`, as the admin would hear of a tag typed there (TelegramHtml::problem()); null for none.
     */
    private static function tagsInCode(string $value): ?string
    {
        preg_match_all('~<(code|pre)\b[^>]*>(.*?)</\1\s*>~is', $value, $spans, PREG_SET_ORDER);
        foreach ($spans as [, $tag, $inside]) {
            preg_match_all(self::VARIABLE, $inside, $names);
            foreach ($names[1] as $name) {
                if (in_array($name, TextCatalog::HTML_VARIABLES, true)) {
                    $tag = strtolower($tag);

                    return "متغیر %{$name}% خودش تگ دارد و داخل <{$tag}> تگ دیگری نمی‌شود گذاشت؛ آن را بیرون از <{$tag}> بگذارید.";
                }
            }
        }

        return null;
    }

    /**
     * Whether the customer would see nothing of `$value` — its tags dropped and its entities read, for a text Telegram
     * reads as HTML —, nothing but what draws nothing being left (Text::blank(): a space of any kind, a line break, a
     * zero-width or filler character): a no-break space alone passes trim(), and Telegram refuses a message of nothing.
     * Checked after the HTML, so an unfinished tag, which strip_tags() swallows, is told as what it is.
     */
    private static function blank(TextKind $kind, string $value): bool
    {
        return Text::blank($kind->html() ? TelegramHtml::visible($value) : PlainWording::shown($value));
    }

    /**
     * The screen's list: every group the current bot says (TextCatalog::groups()) in order, each with its texts.
     *
     * @return list<array{key: string, title: string, texts: list<array<string, mixed>>}>
     */
    public function groups(): array
    {
        $groups = [];
        foreach (TextCatalog::groups() as $key => $title) {
            $groups[$key] = ['key' => $key, 'title' => $title, 'texts' => []];
        }
        foreach (BotText::cases() as $text) {
            if (TextCatalog::says($text)) {
                $groups[$text->spec()->group]['texts'][] = $this->present($text);
            }
        }

        return array_values($groups);
    }

    /** @return array<string, mixed> */
    public function present(BotText $text): array
    {
        $spec = $text->spec();
        $variables = [];
        foreach ($spec->variables as $name => $description) {
            [$meaning, $sample] = TextCatalog::VARIABLES[$name];
            $variables[] = [
                'name' => $name,
                'description' => $description ?? $meaning,
                'sample' => $this->sample($text, $name, TextCatalog::SAMPLES[$text->value][$name] ?? $sample),
                'html' => in_array($name, TextCatalog::HTML_VARIABLES, true),
                'required' => in_array($name, $spec->required, true),
            ];
        }

        return [
            'key' => $text->value,
            'group' => $spec->group,
            'kind' => $spec->kind->value,
            'html' => $spec->kind->html(),
            'limit' => $spec->kind->limit(),
            'title' => $spec->title,
            'description' => $spec->description,
            'variables' => $variables,
            'default' => $spec->default,
            'value' => $this->template($text),
            'customized' => $this->isCustomized($text),
        ];
    }

    /**
     * A variable's sample as the screen previews it: its amounts of money (TextCatalog::isMoney()) as the bot fills them —
     * in the shop's price style, a button's in the buttons' style and any other text's in the messages'; money about to
     * move with the full Toman beside it (TextCatalog::MOVED_AMOUNTS); a sum to pay exactly in full Toman
     * (TextCatalog::EXACT_AMOUNTS). An HTML variable's sample takes the amount escaped, as its words take a value.
     */
    private function sample(BotText $text, string $name, string $sample): string
    {
        if (!TextCatalog::isMoney($text, $name) || in_array($text, TextCatalog::EXACT_AMOUNTS, true)) {
            return $sample;
        }
        $style = $text->spec()->kind === TextKind::Button ? $this->prices->buttons() : $this->prices->messages();
        $moved = $name === 'amount' && in_array($text, TextCatalog::MOVED_AMOUNTS, true);
        $html = in_array($name, TextCatalog::HTML_VARIABLES, true);

        return (string) preg_replace_callback(self::MONEY, static function (array $amount) use ($style, $moved, $html): string {
            $toman = Persian::latinDigits(str_replace('٬', '', $amount[1]));
            $shown = $moved ? Messages::moved($toman, $style) : $style->format($toman);

            return $html ? htmlspecialchars($shown) : $shown;
        }, $sample);
    }

    /**
     * The wording in use, variables unfilled: the admin's, unless it is blank (blank()) for a text sent on its own —
     * stored past save(), which refuses one —: Telegram sends no message of nothing, and a warning (RenewalReplaces)
     * must never go unsaid; the shop's own wording then. A part may be emptied.
     */
    private function template(BotText $text): string
    {
        $wording = $this->settings->get(self::key($text));
        if (!is_string($wording)) {
            return $text->spec()->default;
        }
        $kind = $text->spec()->kind;

        return $kind !== TextKind::Part && self::blank($kind, $wording) ? $text->spec()->default : $wording;
    }

    /**
     * The wording in use with its variables filled and escaped by the text's kind (get(), render() and part()).
     *
     * @param array<string, scalar|Html|PremiumText> $values
     */
    private function compose(BotText $text, array $values): string
    {
        $spec = $text->spec();
        $declared = array_keys($spec->variables);
        $given = array_keys($values);
        if (array_diff($declared, $given) !== [] || array_diff($given, $declared) !== []) {
            throw new \LogicException(sprintf(
                'The bot text "%s" takes [%s], was given [%s].',
                $text->value,
                implode(', ', $declared),
                implode(', ', $given),
            ));
        }

        $html = $spec->kind->html();
        $wording = $this->template($text);
        $filled = [];
        foreach ($values as $name => $value) {
            $filled[$name] = match (true) {
                $value instanceof Html => $html ? $value->html : throw new \LogicException("The bot text \"{$text->value}\" is shown as typed: %{$name}% takes plain text."),
                $value instanceof PremiumText => $html ? PlainWording::html($value->inLine()) : $value->inLine(),
                $html => htmlspecialchars((string) $value),
                default => (string) $value,
            };
        }

        // The shop's premium emoji (EmojiMap) go into its own words, before the values: a name, a link or what a customer
        // typed stays as it is; a button's leading one is decided on the label filled, where a name's own may stand.
        $sent = Messages::fill(self::marked($this->emojis->apply($wording, $spec->kind), $filled), $filled);

        return $spec->kind === TextKind::Button ? $this->emojis->label($wording, $sent) : $sent;
    }

    /**
     * Every text the bot says in this shop as it would be sent — its kind and its wording in use, variables unfilled —:
     * what EmojiMap::uses() counts a premium emoji's texts in.
     *
     * @return list<array{TextKind, string}>
     */
    public function wordings(): array
    {
        $wordings = [];
        foreach (BotText::cases() as $text) {
            if (TextCatalog::says($text)) {
                $wordings[] = [$text->spec()->kind, $this->template($text)];
            }
        }

        return $wordings;
    }

    /**
     * `$template` with a left-to-right mark (U+200E) before each variable whose value starts with a handle or a row's
     * number («@sara», «#12») and that has words before it on its line — in the default wording and the admin's alike:
     * right to left, after Persian words, «به @sara» would read «sara@ به» and «سفارش #12» «12# سفارش». One with no words
     * before it on its line («👤 %name%») is left as the defaults leave theirs (TextCatalog::LRM), and one marked already
     * keeps its one mark.
     *
     * @param array<string, string> $filled
     */
    private static function marked(string $template, array $filled): string
    {
        return (string) preg_replace_callback(self::VARIABLE, static function (array $variable) use ($template, $filled): string {
            [$token, $at] = $variable[0];
            $before = substr($template, 0, $at);
            $leftToRight = preg_match('/^(?:@|#[0-9۰-۹])/u', $filled[$variable[1][0]] ?? '') === 1;

            return $leftToRight && !str_ends_with($before, "\u{200E}") && Messages::wordsBefore($before) ? "\u{200E}{$token}" : $token;
        }, $template, flags: PREG_OFFSET_CAPTURE);
    }

    /** A text sent on its own (get(), render()) — a part goes into another text, as part() makes it. */
    private static function whole(BotText $text): BotText
    {
        if ($text->spec()->kind === TextKind::Part) {
            throw new \LogicException("The bot text \"{$text->value}\" is a part of other texts: part() it.");
        }

        return $text;
    }

    private static function key(BotText $text): string
    {
        return self::PREFIX . $text->value;
    }
}
