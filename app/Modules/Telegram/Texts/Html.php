<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Texts;

/**
 * Telegram HTML that goes into a text as it is — a part the admin worded (BotTexts::part()), lines of them, or the shop's
 * own words checked as the bot texts are when they were saved (a device's note in «آموزش‌ها»), or a service's configs
 * each escaped into its `<code>` (Notifications\ServiceCard's `%configs%`). Any other value BotTexts::render() takes is
 * plain text and gets escaped; nothing else builds an Html out of a value.
 */
final readonly class Html implements \Stringable
{
    private function __construct(public string $html) {}

    /** What BotTexts made of a part: Telegram HTML already, as TelegramHtml checked the admin's wording. */
    public static function of(string $html): self
    {
        return new self($html);
    }

    /**
     * Pieces one under another, a line each — a list the code builds from parts (the wallet's last lines); a part the
     * admin emptied leaves no blank line.
     */
    public static function lines(self ...$pieces): self
    {
        return new self(implode("\n", array_filter(array_map(static fn(self $piece): string => $piece->html, $pieces), static fn(string $line): bool => $line !== '')));
    }

    public function __toString(): string
    {
        return $this->html;
    }
}
