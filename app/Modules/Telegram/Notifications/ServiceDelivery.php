<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\TelegramHtml;

/**
 * A service as it goes to its customer's chat, made once (ServiceCard::delivery()) so a notice keeps the words it
 * sends: the QR card's caption — the card of its subscription link, sent as ServiceCard::send() does — when its server
 * delivers the link, then the messages after it: its configs split to Telegram's length (each config whole), or its
 * username and password, or the word that they could not be read; then its configs that are files, each as a file with
 * the QR code of its text (ServiceCard::sendFiles()). What the notice keeps has the username and password out — an
 * account's `ssh://` link too — (ServiceCard::credentialsDelivery(), kept()): never kept nor emailed in the clear.
 */
final readonly class ServiceDelivery
{
    /**
     * @param string|null $caption The card's text; null when the server delivers no link
     * @param list<string> $messages Sent after the card (or alone), each a message of Telegram HTML
     * @param bool $configs Whether the messages hand config links over — the last carries «کد QR کانفیگ‌ها» while the QR
     *                      card is on; files alone bring their codes themselves
     * @param string $words The whole as the customer's website keeps it: the caption and every config, in one text — the
     *                      username and password, an account's link and a config's file, left to the service's page
     * @param list<string> $files The configs that are files (Providers\Support\ConfigFile), as the service keeps them:
     *                            named in the messages, sent after them
     */
    public function __construct(
        public ?string $caption,
        public array $messages,
        public bool $configs,
        public string $words,
        public array $files = [],
    ) {}

    /**
     * The delivery with `$more` (Telegram HTML) said under it: in the card's caption while Telegram takes it there, else in
     * the message after the card; without a card, at the end of its last message, or as one more when that is full.
     */
    public function with(string $more): self
    {
        if ($more === '') {
            return $this;
        }
        $caption = $this->caption;
        $messages = $this->messages;
        if ($caption !== null) {
            $whole = BotTexts::paragraphs($caption, $more);
            if (TelegramHtml::visibleLength($whole) <= Limits::CAPTION) {
                $caption = $whole;
            } else {
                array_unshift($messages, $more);
            }
        } else {
            $last = (string) array_pop($messages);
            $whole = BotTexts::paragraphs($last, $more);
            array_push($messages, ...TelegramHtml::visibleLength($whole) <= Limits::MESSAGE ? [$whole] : [$last, $more]);
        }

        return new self($caption, $messages, $this->configs, BotTexts::paragraphs($this->words, $more), $this->files);
    }
}
