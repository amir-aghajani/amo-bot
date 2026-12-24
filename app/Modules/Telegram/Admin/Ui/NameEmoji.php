<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Texts\PremiumText;

/**
 * The premium emoji of a name the owner types — a category's, a plan's, a server's, a tutorial's —: how it is asked for
 * alone (prompt(), read()), and how it is read from the name itself (of(), change()). It stands in the place of the emoji
 * the name starts with, whose plain form every other client sees.
 */
final class NameEmoji
{
    /** Whether a name has one, as a card says it: «✨ دارد» / «ندارد». */
    public static function has(bool $has): string
    {
        return $has ? '✨ دارد' : 'ندارد';
    }

    /** What is asked for and where it shows (HTML), `$of` what it is of («نام», «عنوان»), `$more` said after it. */
    public static function hint(string $of, string $more = ''): string
    {
        return 'یک ایموجی پرمیوم بفرستید: جای ایموجی اول ' . $of . ' می‌نشیند و ربات آن را پرمیوم نشان می‌دهد؛ روی دکمه به شکل آیکون. فقط وقتی دیده می‌شود که حسابی که ربات را در ' . Fmt::ltr('@BotFather') . ' ساخته تلگرام پرمیوم داشته باشد' . $more . '.';
    }

    /** The question for row `$id`'s, answered at `$screen`'s `emo` (read()). */
    public static function prompt(string $of, string $screen, int $id, bool $has): Prompt
    {
        return (new Prompt('ایموجی پرمیوم ' . $of, $screen, 'emo', [$id], self::hint($of), Button::to(Words::CANCEL, $screen, Nav::SHOW, $id)))
            ->current(self::has($has), false);
    }

    /**
     * The premium emoji sent, and `$name` with it as its leading emoji: in place of the one it starts with, or before it.
     *
     * @return array{0: string, 1: string} The name, the emoji's id
     * @throws ApiRefusal 422 none in the answer
     */
    public static function read(Answer $answer, string $name): array
    {
        $sent = self::sent($answer) ?? throw ApiRefusal::typed('emoji_id', 'یک ایموجی پرمیوم بفرستید؛ ایموجی معمولی پذیرفته نمی‌شود.');
        $name = ltrim($name);
        $leading = PremiumText::leadingEmoji($name);

        return [trim($sent['emoji'] . ' ' . ltrim($leading === null ? $name : substr($name, strlen($leading)))), $sent['id']];
    }

    /**
     * A name's premium emoji once it is typed anew: the one it starts with, typed; else the one it had while the name
     * still starts with an emoji (the bot draws it in that emoji's place); none for a name without one.
     */
    public static function of(Answer $answer, string $name, ?string $had = null): ?string
    {
        return self::leading($answer) ?? (PremiumText::leadingEmoji($name) === null ? null : $had);
    }

    /**
     * What a name typed anew sends of its premium emoji: the one it starts with. Left out, the server keeps the one it
     * has while the name still starts with an emoji.
     *
     * @return array{emoji_id?: string}
     */
    public static function change(Answer $answer): array
    {
        $id = self::leading($answer);

        return $id === null ? [] : ['emoji_id' => $id];
    }

    /** The premium emoji that is the first thing typed; null for none. */
    private static function leading(Answer $answer): ?string
    {
        $sent = self::sent($answer);

        return $sent !== null && $sent['leading'] ? $sent['id'] : null;
    }

    /**
     * The first premium emoji in what was typed, with the plain emoji it stands for and whether it is the first thing in
     * the text; null for none.
     *
     * @return array{id: string, emoji: string, leading: bool}|null
     */
    private static function sent(Answer $answer): ?array
    {
        $message = $answer->message();
        // Telegram counts an entity's place in UTF-16 code units.
        $text = (string) mb_convert_encoding((string) ($message['text'] ?? $message['caption'] ?? ''), 'UTF-16LE', 'UTF-8');
        $entities = $message['entities'] ?? $message['caption_entities'] ?? [];
        foreach (is_array($entities) ? $entities : [] as $entity) {
            $id = is_array($entity) && ($entity['type'] ?? null) === 'custom_emoji' ? $entity['custom_emoji_id'] ?? null : null;
            if (!PremiumText::isId($id)) {
                continue;
            }
            $offset = (int) ($entity['offset'] ?? 0) * 2;

            return [
                'id' => $id,
                'emoji' => (string) mb_convert_encoding(substr($text, $offset, (int) ($entity['length'] ?? 0) * 2), 'UTF-8', 'UTF-16LE'),
                'leading' => trim((string) mb_convert_encoding(substr($text, 0, $offset), 'UTF-8', 'UTF-16LE')) === '',
            ];
        }

        return null;
    }
}
