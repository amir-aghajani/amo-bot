<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

/**
 * A service as it goes to its customer's chat, made once (ServiceCard::delivery()) so a notice keeps the words it
 * sends: the QR card's caption — the card of its subscription link, sent as ServiceCard::send() does — when its server
 * delivers the link, then the messages after it: its configs split to Telegram's length (each config whole), or its
 * username and password, or the word that they could not be read. What the notice keeps has the username and password
 * out (ServiceCard::credentialsDelivery()): never kept nor emailed in the clear.
 */
final readonly class ServiceDelivery
{
    /**
     * @param string|null $caption The card's text; null when the server delivers no link
     * @param list<string> $messages Sent after the card (or alone), each a message of Telegram HTML
     * @param bool $configs Whether the messages hand configs over — the last carries «کد QR کانفیگ‌ها» while the QR card is on
     * @param string $words The whole as the customer's website keeps it: the caption and every config, in one text — the
     *                      username and password left to the service's page
     */
    public function __construct(
        public ?string $caption,
        public array $messages,
        public bool $configs,
        public string $words,
    ) {}
}
