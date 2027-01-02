<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Subscriptions\DTO\Deliverable;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RenewalSettings;
use App\Modules\Subscriptions\Services\ServiceCleanup;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Qr\QrCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Support\Money;
use App\Support\Persian;
use GuzzleHttp\Psr7\Utils;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * A service as the bot shows it: the values every service text is filled with, the QR card of its link with the text as
 * caption, and its configs — listed a button each, and one at a time with its own QR card. What the customer is handed
 * follows its server's «تحویل سرویس» (Subscription::deliverable()): deliver() is the one place a service goes out (a
 * delivery, a new link, a move, a test) — the link's card, its configs or its username and password in messages of their
 * own (never in a caption), or the card and them —; send() sends the card and show() puts it in place of a tapped
 * message. A config that is a file (Providers\Support\ConfigFile) is named in those texts and sent as the file with the
 * QR code of its text (sendFiles()), never as the line that carries it. The card is used when the setting is on, GD can
 * draw it and the text fits a caption; otherwise — or when Telegram will not take the card — the text goes alone: a
 * missing picture never costs the customer their link.
 */
final class ServiceCard
{
    /** The most QR cards «کد QR کانفیگ‌ها» sends at once: what one album takes. */
    public const QR_MOST = 10;

    /** What the QR card is called in Telegram's upload. */
    private const FILENAME = 'service.jpg';

    /** What a config's QR card is called in Telegram's upload. */
    private const CONFIG_FILENAME = 'config.jpg';

    /** The most of a config's name shown over it (UTF-16 units): the name is for reading, the config itself is copied. */
    private const NAME_MOST = 64;

    /** The most of a delivery's words the website keeps (bytes): its column holds 64 KB, thirty long configs could be more. */
    private const WORDS_MOST = 32_000;

    /**
     * The longest username or password shown (UTF-16 units): one longer is no panel's real one — it is left out, never
     * shown cut —, and two of this length always fit one message with their lines.
     */
    private const CREDENTIAL_MOST = 512;

    public function __construct(
        private readonly BotApi $api,
        private readonly BotSettings $settings,
        private readonly RenewalSettings $renewal,
        private readonly ServiceCleanup $cleanup,
        private readonly QrCard $qr,
        private readonly BotTexts $texts,
        private readonly ProviderRegistry $providers,
        private readonly LoggerInterface $logger,
        private readonly PriceDisplay $prices,
        private readonly Buttons $buttons,
        private readonly MeteringSettings $metering,
        private readonly GiftLines $gifts,
        private readonly ContainerInterface $container,
    ) {}

    /**
     * What every text about one service is filled with — the service by its client name, the username the panel knows it
     * by and support asks for (the customer's own name for it is for the screens they open, Subscription::shownAs(), never
     * a card's line to copy); a free test, which has no plan, is named as one, a service its customer built as one, and
     * one added by its link and not renewed on a plan as having none. Its end says its traffic ran out, in place of the
     * days left, once it did (Messages::expiry()). One the wallet pays as it is used has no quota and no end, and is
     * never said to be «نامحدود». The link is the subscription link the customer is handed (Subscription::deliverable())
     * — '' when its server delivers no link —, never the configs nor the username and password: those go into texts of
     * their own (`%configs%`, `%credentials%`: delivery()).
     *
     * @return array{client: string, plan: string|Html|PremiumText, server: PremiumText, duration: string|Html, expires: string|Html, traffic: string|Html, remaining: string|Html, subscription: string}
     */
    public function values(Subscription $subscription): array
    {
        $remaining = $subscription->remainingBytes();
        $metered = $subscription->isMetered() ? $this->texts->part(BotText::ServiceUsageTraffic) : null;
        $term = $subscription->isMetered() ? $this->texts->part(BotText::ServiceUsageTerm) : null;

        return [
            'client' => $subscription->remote_name,
            'plan' => match (true) {
                $subscription->is_test => $this->texts->part(BotText::TestPlanName),
                $subscription->plan !== null => PremiumText::plan($subscription->plan),
                // Built by its customer («سرویس دلخواه»): neither added by its link nor ever on a plan.
                $subscription->plan_id === null && $subscription->claimed_at === null => $this->texts->part(BotText::CustomPlanName),
                // Added by its link and not renewed on a plan.
                default => $this->texts->part(BotText::NoPlanName),
            },
            'server' => PremiumText::server($subscription->server),
            'duration' => $term ?? Messages::duration($subscription->duration_hours),
            'expires' => $term ?? Messages::expiry($subscription->expires_at, $subscription->duration_hours, $subscription->isExpiredByTraffic()),
            'traffic' => $metered ?? Messages::traffic($subscription->traffic_limit_bytes),
            'remaining' => $metered ?? ($remaining === null ? Messages::UNLIMITED : Messages::bytes($remaining)),
            'subscription' => $subscription->deliverable()->link ?? '',
        ];
    }

    /**
     * A text about the service: its values and the text's own (`$extra`).
     *
     * @param array<string, scalar|Html> $extra
     */
    public function text(Subscription $subscription, BotText $text, array $extra = []): string
    {
        return $this->texts->render($text, $this->values($subscription) + $extra);
    }

    /**
     * The service handed over as its server delivers it («تحویل سرویس», Subscription::deliverable()), made once: the link
     * — its QR card with `$text` (PaySuccess, LinkRotated, ServiceMoved, TestDelivered) —; the configs alone — `$text`'s
     * configs counterpart (configsText()) in its place —; or both: the card, then ConfigsFollowUp. Configs due but none
     * kept (never read, or the panel gave none) leave that text as it is, ConfigsUnavailable in their place (unavailable()).
     * The username and password go the same way (credentialsDelivery()). Configs that are files are named among the
     * others and go after the messages (ServiceDelivery::$files). Only the row is read: a delivery never waits on a
     * panel.
     */
    public function delivery(Subscription $subscription, BotText $text): ServiceDelivery
    {
        $deliverable = $subscription->deliverable();
        $delivery = $deliverable->delivery;
        if ($delivery->credentials()) {
            return $this->credentialsDelivery($subscription, $text, $deliverable);
        }
        if (!$delivery->configs()) {
            $caption = $this->text($subscription, $text);

            return new ServiceDelivery($caption, [], false, $caption);
        }

        $own = $delivery->link() ? BotText::ConfigsFollowUp : self::configsText($text);
        $values = $own === BotText::ConfigsFollowUp ? ['client' => $subscription->remote_name] : $this->unlinkedValues($subscription);
        $configs = $deliverable->configs ?? [];
        $files = array_values(array_filter($configs, ConfigFile::is(...)));
        $links = count($configs) > count($files);
        if ($configs === []) {
            $words = $this->unavailable($own, $values);
            $messages = [$words];
        } else {
            $messages = $this->split($own, $values, $configs);
            $words = $this->whole($own, $values, $configs);
        }
        if (!$delivery->link()) {
            return new ServiceDelivery(null, $messages, $links, $words, $files);
        }
        $caption = $this->text($subscription, $text);

        return new ServiceDelivery($caption, $messages, $links, BotTexts::paragraphs($caption, $words), $files);
    }

    /**
     * `%credentials%`: the username and the password the customer signs in with, each on its line (CredentialsUsername,
     * CredentialsPassword) — a half not known, or past CREDENTIAL_MOST, left out —; CredentialsUnavailable when neither is
     * to be had. For a delivery and the service's screen alone: never a report, never what the website keeps.
     */
    public function credentials(?Credentials $credentials): Html
    {
        $lines = [];
        foreach ([[BotText::CredentialsUsername, 'username', $credentials?->username], [BotText::CredentialsPassword, 'password', $credentials?->password]] as [$text, $name, $value]) {
            if ($value !== null && $value !== '' && Limits::length($value) <= self::CREDENTIAL_MOST) {
                $lines[] = $this->texts->part($text, [$name => $value]);
            }
        }

        return $lines === [] ? $this->texts->part(BotText::CredentialsUnavailable) : Html::lines(...$lines);
    }

    /**
     * Send the service as delivery() makes it (`$delivery` a BotText: made now): the card first when there is one, with
     * `$options` (reply_markup, reply_parameters) as send() takes them, then its messages; messages alone take `$options`
     * too — the reply on the first, the buttons on the last. The last configs message carries «کد QR کانفیگ‌ها» while the
     * QR card is on. The configs that are files follow, whatever became of the messages (sendFiles()). A failure of
     * what goes first is the caller's, as of any message; once it went, a message after it Telegram refuses is only
     * logged — telling it again would send the first anew —, and the configs are on the service's screen.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed> The first message sent
     */
    public function deliver(int|string $chatId, Subscription $subscription, BotText|ServiceDelivery $delivery, array $options = []): array
    {
        if ($delivery instanceof BotText) {
            $delivery = $this->delivery($subscription, $delivery);
        }
        $qr = $delivery->configs && $this->qrOffered() ? [$this->qrButton($subscription)] : [];
        $messages = $delivery->messages;
        if ($delivery->caption !== null) {
            $sent = $this->send($chatId, $subscription, $delivery->caption, $options);
            $this->sendAfter($chatId, $subscription, $messages, self::withRow([], $qr));
            $this->sendFiles($chatId, $subscription, $delivery->files);

            return $sent;
        }

        $first = array_shift($messages) ?? throw new \LogicException("The delivery of subscription {$subscription->id} has nothing to send.");
        $last = array_intersect_key(self::withRow($options, $qr), ['reply_markup' => true]);
        $sent = $this->api->sendMessage($chatId, $first, ($messages === [] ? $last : []) + array_diff_key($options, ['reply_markup' => true]) + BotApi::NO_LINK_PREVIEW);
        $this->sendAfter($chatId, $subscription, $messages, $last);
        $this->sendFiles($chatId, $subscription, $delivery->files);

        return $sent;
    }

    /**
     * The service's configs' list in place of the tapped message, in one message: every config (ConfigsRequested, as
     * showConfigs() shows them) when they fit it, else how many there are — ConfigsList, LinkConfigsList for the ones
     * inside the link — with «📋 همه لینک‌ها» to showConfigs(). Under it a button of each config, to its own screen
     * (showConfig()), «کد QR کانفیگ‌ها» while qrAll() offers it, and `$keyboard`'s rows.
     *
     * @param non-empty-list<string> $configs
     * @param array{inline_keyboard: list<list<array<string, mixed>>>} $keyboard
     */
    public function showConfigList(Context $ctx, Subscription $subscription, array $configs, bool $insideLink, array $keyboard): void
    {
        $values = $this->unlinkedValues($subscription);
        $text = $this->withConfigs(BotText::ConfigsRequested, $values, array_map(self::block(...), $configs));
        $fits = TelegramHtml::visibleLength($text) <= Limits::MESSAGE;
        if (!$fits) {
            $text = $this->texts->render($insideLink ? BotText::LinkConfigsList : BotText::ConfigsList, $values + ['count' => Persian::digits(count($configs))]);
        }

        $buttons = InlineKeyboard::make();
        foreach ($configs as $index => $config) {
            $label = $this->texts->render(BotText::ConfigButton, ['config_name' => $this->nameOf($config, $index)]);
            $buttons->row(InlineKeyboard::callback($label, SubscriptionHandler::configCallback($subscription->id, SubscriptionHandler::CONFIG, $index, $config)));
        }
        $links = $fits ? [] : [InlineKeyboard::callback($this->texts->get(BotText::ConfigsLinksButton), SubscriptionHandler::serviceCallback($subscription->id, SubscriptionHandler::CONFIG_LINKS))];
        $buttons->row(...$links, ...$this->qrAll($subscription, $configs));
        foreach ($keyboard['inline_keyboard'] as $row) {
            $buttons->row(...$row);
        }
        $ctx->edit($text, ['reply_markup' => $buttons->build()] + BotApi::NO_LINK_PREVIEW);
    }

    /**
     * One config of the list in place of the tapped message: its QR card (the shop's card, as the service's link has)
     * with ConfigShown as caption — its link in `<code>`, one tap copies it — while the QR card is on, the code can be
     * drawn and the caption fits; else the words alone, with «🖼️ کد QR» (ConfigQrButton) when only the caption was too
     * long — or, past what one message holds, the config alone under its name (coded()). One that is a file is shown
     * the same by its text — which is what its code holds and what is copied —, and the file itself sent under the
     * screen, with its code where the screen could not carry it (sendFiles()). Under it «بعدی» and «قبلی» to the
     * configs beside it, each only where there is one (as a list's pages go: Buttons::paged()), «📄 همه کانفیگ‌ها» back
     * to the list as kept, and `$keyboard`'s rows. A card Telegram refuses goes as show()'s: the words in its place.
     *
     * @param non-empty-list<string> $configs
     * @param array{inline_keyboard: list<list<array<string, mixed>>>} $keyboard
     */
    public function showConfig(Context $ctx, Subscription $subscription, array $configs, int $index, array $keyboard): void
    {
        $id = $subscription->id;
        $config = $configs[$index];
        $isFile = ConfigFile::is($config);
        $contents = self::contents($config);
        if ($contents === null) {
            // A file's line that carries no whole file: nothing to hand over, and the line itself is no one's to read.
            $ctx->edit($this->texts->get(BotText::ConfigsUnavailable), ['reply_markup' => $keyboard]);

            return;
        }
        $caption = $this->texts->render(BotText::ConfigShown, [
            'config_name' => $this->nameOf($config, $index),
            'place' => Persian::digits($index + 1),
            'count' => Persian::digits(count($configs)),
            'config' => rtrim($contents, "\n"),
        ]);
        $card = $this->qrOffered() ? $this->codeOf($config) : null;
        $fits = TelegramHtml::visibleLength($caption) <= Limits::CAPTION;

        $beside = [];
        if (isset($configs[$index + 1])) {
            $beside[] = InlineKeyboard::callback($this->texts->get(BotText::PageNext), SubscriptionHandler::configCallback($id, SubscriptionHandler::CONFIG, $index + 1, $configs[$index + 1]));
        }
        if ($index > 0) {
            $beside[] = InlineKeyboard::callback($this->texts->get(BotText::PagePrev), SubscriptionHandler::configCallback($id, SubscriptionHandler::CONFIG, $index - 1, $configs[$index - 1]));
        }
        $buttons = InlineKeyboard::make()
            ->row(...$card !== null && !$fits && !$isFile ? [InlineKeyboard::callback($this->texts->get(BotText::ConfigQrButton), SubscriptionHandler::configCallback($id, SubscriptionHandler::CONFIG_QR, $index, $config))] : [])
            ->row(...$beside)
            ->row(InlineKeyboard::callback($this->texts->get(BotText::ConfigsBackButton), SubscriptionHandler::serviceCallback($id, SubscriptionHandler::CONFIG_LIST)));
        foreach ($keyboard['inline_keyboard'] as $row) {
            $buttons->row(...$row);
        }
        $options = ['reply_markup' => $buttons->build()];
        if ($card === null || !$fits) {
            // Past one message (a config near its longest, the shop's longer wording): the config alone — words Telegram
            // refuses would leave the chat without the screen, a card it was tapped on deleted already.
            $ctx->edit(TelegramHtml::visibleLength($caption) <= Limits::MESSAGE ? $caption : self::coded($config, rtrim($contents, "\n")), $options + BotApi::NO_LINK_PREVIEW);
            $this->sendFiles($ctx->chatId(), $subscription, $isFile ? [$config] : []);

            return;
        }

        try {
            $ctx->editPhoto($card, self::CONFIG_FILENAME, ['caption' => $caption] + $options);
        } catch (TelegramApiException $e) {
            $this->cardRefused($e, $subscription);
            $ctx->replace($caption, $options + BotApi::NO_LINK_PREVIEW);
        }
        // The code is on the screen: the file alone under it.
        $this->sendFiles($ctx->chatId(), $subscription, $isFile ? [$config] : [], codes: false);
    }

    /**
     * Every config in place of the tapped message (ConfigsRequested: «📋 همه لینک‌ها»), split as delivery() splits them,
     * with «کد QR کانفیگ‌ها» while qrAll() offers it and `$keyboard`'s rows under the last message. A failure of the
     * first is the caller's; once it is shown, a message after it Telegram refuses is logged and the rest left, the
     * buttons put under the last that went — never configs without the way back. All shown, the ones that are files
     * follow (sendFiles()).
     *
     * @param non-empty-list<string> $configs
     * @param array{inline_keyboard: list<list<array<string, mixed>>>} $keyboard
     */
    public function showConfigs(Context $ctx, Subscription $subscription, array $configs, array $keyboard): void
    {
        $messages = $this->split(BotText::ConfigsRequested, $this->unlinkedValues($subscription), $configs);
        $qr = $this->qrAll($subscription, $configs);
        $markup = $qr === [] ? $keyboard : ['inline_keyboard' => [$qr, ...$keyboard['inline_keyboard']]];
        $first = array_shift($messages);
        $shown = $ctx->edit($first, ($messages === [] ? ['reply_markup' => $markup] : []) + BotApi::NO_LINK_PREVIEW);
        foreach ($messages as $i => $message) {
            try {
                $sent = $ctx->reply($message, ($i === array_key_last($messages) ? ['reply_markup' => $markup] : []) + BotApi::NO_LINK_PREVIEW);
                $shown = is_int($sent['message_id'] ?? null) ? $sent['message_id'] : $shown;
            } catch (TelegramApiException $e) {
                $this->logger->warning('Showed the configs of subscription {id} but not all of them: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);
                $this->buttonsOn($ctx, $subscription, $shown, $markup);

                return;
            }
        }
        $this->sendFiles($ctx->chatId(), $subscription, array_values(array_filter($configs, ConfigFile::is(...))));
    }

    /**
     * Each config that is a file, as a document under its own name and, right after it, the QR code of its text while
     * the QR card is on (`$codes`: false where the code is shown already) — one whose text is too long for a code goes
     * as its file alone. What the message naming them said stands, so nothing is thrown: a file Telegram refuses is
     * logged and the next one tried — Telegram out of reach or asking to wait a second time, the rest are left. Then the
     * customer is told once that they are to be had on the service's screen later (ConfigsUnavailable, true of a
     * purchase, a free test and a new link alike): at once, or — Telegram taking nothing just now — once it does
     * (OwedMessages), never with a file's text.
     *
     * @param list<string> $files Configs that ConfigFile::is() says are files
     */
    private function sendFiles(int|string $chatId, Subscription $subscription, array $files, bool $codes = true): void
    {
        $lost = false;
        // One that certainly did not go is told of once Telegram answers again, not into the same outage.
        $later = false;
        $outages = 0;
        foreach ($files as $config) {
            $file = ConfigFile::read($config);
            if ($file === null) {
                $this->logger->warning('A config of subscription {id} is no whole file and was not sent.', ['id' => $subscription->id]);
                $lost = true;

                continue;
            }
            try {
                $this->api->sendDocument($chatId, $file->text, $file->name);
            } catch (TelegramApiException $e) {
                $this->logger->warning('The config file {file} of subscription {id} was not sent: {message}', ['file' => $file->name, 'id' => $subscription->id, 'message' => $e->getMessage()]);
                $lost = true;
                $later = $later || $e->didNothing();
                if ($e->refusal()->isTransient() && ++$outages === 2) {
                    break;
                }

                continue;
            }
            if (!$codes || !$this->qrOffered()) {
                continue;
            }
            try {
                $this->sendConfigQrs($chatId, $subscription, [$config]);
            } catch (TelegramApiException $e) {
                // The file went: its code is one tap away on the service's screen.
                $this->logger->warning('Sent the config file {file} of subscription {id} but not its QR code: {message}', ['file' => $file->name, 'id' => $subscription->id, 'message' => $e->getMessage()]);
            }
        }
        if (!$lost) {
            return;
        }
        $words = $this->texts->get(BotText::ConfigsUnavailable);
        if (!$later) {
            try {
                $this->api->sendMessage($chatId, $words);
            } catch (TelegramApiException $e) {
                $this->logger->warning('Nor was the customer of subscription {id} told of the config files not sent: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);
                $later = $e->didNothing();
            }
        }
        if ($later) {
            $this->owed()->owe($subscription->user, OwedMessage::words($words));
        }
    }

    /**
     * Whether «کد QR کانفیگ‌ها» is offered: the QR card is on and this host can draw one (QrCard::drawable() — without
     * GD every press would only fail).
     */
    public function qrOffered(): bool
    {
        return $this->settings->qrEnabled() && QrCard::drawable();
    }

    /**
     * «کد QR کانفیگ‌ها»: a QR card of each config — a file's text, for one that is a file (codeOf()) —, QR_MOST at
     * most, its name (configName()) as caption — one too long for a code, or GD cannot draw, skipped —, all in one
     * album (one card alone as a photo: an album takes two at the least), so a tap is one call and the cards go all
     * together or none. Refused for anything but being out of reach or asking to wait, it is logged and none went.
     * Returns how many went.
     *
     * @param list<string> $configs
     * @throws TelegramApiException when Telegram is out of reach or asks to wait
     */
    public function sendConfigQrs(int|string $chatId, Subscription $subscription, array $configs): int
    {
        $media = [];
        $files = [];
        foreach ($configs as $config) {
            if (count($media) === self::QR_MOST) {
                break;
            }
            $card = $this->codeOf($config);
            if ($card === null) {
                continue;
            }
            $name = self::configName($config);
            $part = 'card' . count($media);
            $media[] = ['type' => 'photo', 'media' => 'attach://' . $part] + ($name === null ? [] : ['caption' => htmlspecialchars($name)]);
            $files[$part] = [Utils::streamFor($card), self::CONFIG_FILENAME];
        }
        if ($media === []) {
            return 0;
        }

        try {
            if (count($media) === 1) {
                $this->api->sendPhoto($chatId, $files['card0'][0], self::CONFIG_FILENAME, array_intersect_key($media[0], ['caption' => true]));
            } else {
                $this->api->sendMediaGroup($chatId, $media, $files);
            }
        } catch (TelegramApiException $e) {
            if ($e->refusal()->isTransient()) {
                throw $e;
            }
            $this->logger->warning('Telegram refused the QR cards of the configs of subscription {id}: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);

            return 0;
        }

        return count($media);
    }

    /**
     * Send the service to a chat as its QR card with `$text` as caption, or the text alone — also when Telegram refuses
     * the card for anything but being out of reach or asking to wait (cardRefused()), which the caller hears of as of
     * any message. `$text` is a BotText to render with the service's values, or words made already (a notice keeps the
     * very words it sent). A service whose link is not handed over (deliverable()) gets no card.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed> The message sent
     */
    public function send(int|string $chatId, Subscription $subscription, BotText|string $text, array $options = []): array
    {
        $caption = $text instanceof BotText ? $this->text($subscription, $text) : $text;
        $card = $this->card($subscription, $caption);
        if ($card !== null) {
            try {
                return $this->api->sendPhoto($chatId, $card, self::FILENAME, ['caption' => $caption] + $options);
            } catch (TelegramApiException $e) {
                $this->cardRefused($e, $subscription);
            }
        }

        return $this->api->sendMessage($chatId, $caption, $options + BotApi::NO_LINK_PREVIEW);
    }

    /**
     * The same in place of the tapped message (the link a customer asks for): the text edited in, or the QR card
     * (Context::editPhoto()) — the card refused as send() says, the text in its place as a new message (the tapped one
     * may be gone by then).
     *
     * @param array<string, mixed> $options
     */
    public function show(Context $ctx, Subscription $subscription, BotText $text, array $options = []): void
    {
        $caption = $this->text($subscription, $text);
        $card = $this->card($subscription, $caption);
        if ($card === null) {
            $ctx->edit($caption, $options + BotApi::NO_LINK_PREVIEW);

            return;
        }

        try {
            $ctx->editPhoto($card, self::FILENAME, ['caption' => $caption] + $options);
        } catch (TelegramApiException $e) {
            $this->cardRefused($e, $subscription);
            $ctx->replace($caption, $options + BotApi::NO_LINK_PREVIEW);
        }
    }

    /**
     * Send what a fulfilled order brought: a new service as its server delivers it (deliver()), anything else (whose link
     * and configs did not change) as text. `$settled` replaces settled() when the caller made it already (a notice). A
     * service the wallet pays as it is used made switched off — its buyer's wallet empty as it was bought — is followed
     * by the word of it (startedOff()), whichever way its order was paid.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed> The (first) message sent
     */
    public function sendSettled(int|string $chatId, Order $order, array $options = [], ServiceDelivery|string|null $settled = null): array
    {
        $settled ??= $this->settled($order);
        if ($settled instanceof ServiceDelivery) {
            $subscription = self::subscriptionOf($order);
            $sent = $this->deliver($chatId, $subscription, $settled, $options);
            $this->startedOff($chatId, $subscription);

            return $sent;
        }

        return $this->api->sendMessage($chatId, $settled, $options);
    }

    /**
     * After the delivery of a metered service made switched off, why, as a message of its own: its buyer's wallet does not
     * pay for it (what a top-up must come to), or it does — an agent's shop out of the agent's traffic — and there is
     * nothing for them to do. Telegram refusing it is only logged: the service went already, and its screen says it is off.
     */
    private function startedOff(int|string $chatId, Subscription $subscription): void
    {
        if (!$subscription->isMetered() || $subscription->meter_off_at === null) {
            return;
        }
        $customer = $subscription->user;
        if ($this->metering->stateOf($subscription, $customer->spendable()) === MeterState::OffForBalance) {
            $text = $this->texts->render(BotText::UsageStartedOff, [
                'client' => $subscription->shownAs(),
                'balance' => Messages::balance($customer->balance(), $this->prices->messages()),
                'need' => $this->resumeNeed($subscription),
            ]);
            $options = $subscription->shop()->sells() ? ['reply_markup' => InlineKeyboard::make()->row($this->buttons->topUp())->build()] : [];
        } else {
            $text = $this->texts->render(BotText::UsageStartedPaused, ['client' => $subscription->shownAs()]);
            $options = [];
        }
        try {
            $this->api->sendMessage($chatId, $text, $options);
        } catch (TelegramApiException $e) {
            $this->logger->warning('Delivered subscription {id} switched off but not the word of it: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);
        }
    }

    /**
     * `%need%`: what a top-up must at least come to for a metered service switched off for its customer's wallet to be
     * switched on again (Meter::resumeNeed()), in the bot's message price style.
     */
    public function resumeNeed(Subscription $subscription): string
    {
        return $this->prices->messages()->format($this->meter()->resumeNeed($subscription));
    }

    /** Whether a top-up is what the metered service waits for to come on: now, or once its frozen server runs again. */
    public function offForWallet(Subscription $subscription): bool
    {
        return Money::isPositive($this->meter()->resumeNeed($subscription));
    }

    /** What chats are owed (OwedMessages), resolved when needed: it sends its services through this card. */
    private function owed(): OwedMessages
    {
        $owed = $this->container->get(OwedMessages::class);

        return $owed instanceof OwedMessages ? $owed : throw new \LogicException('The container gave no owed messages.');
    }

    /** The meter (Metering\Services\Meter), resolved when needed: its notices are worded through this card. */
    private function meter(): Meter
    {
        $meter = $this->container->get(Meter::class);

        return $meter instanceof Meter ? $meter : throw new \LogicException('The container gave no meter.');
    }

    /**
     * What a fulfilled order brought: a new service as delivery() makes it, with the gifts it came with under it — or whose
     * gift it is (GiftLines::given()) —, anything else in words (settledText()).
     */
    public function settled(Order $order): ServiceDelivery|string
    {
        return $order->type === OrderType::Purchase ? $this->purchased($order) : $this->settledText($order);
    }

    private function purchased(Order $order): ServiceDelivery
    {
        return $this->delivery(self::subscriptionOf($order), BotText::PaySuccess)->with((string) $this->gifts->given($order, $this->prices->messages()));
    }

    /**
     * What a fulfilled order brought, in words: the new service (its delivery's words), the renewed one, the extra
     * traffic, time or devices on it, the wallet's new balance (in the shop's message price style), an agent's traffic.
     */
    public function settledText(Order $order): string
    {
        return match ($order->type) {
            OrderType::Purchase => $this->purchased($order)->words,
            OrderType::Renewal => $this->renewalText($order, BotText::Renewed),
            OrderType::ExtraTraffic => $this->text(self::subscriptionOf($order), BotText::ExtraTrafficAdded, ['extra_traffic' => self::extraOf($order)]),
            OrderType::ExtraTime => $this->text(self::subscriptionOf($order), BotText::ExtraTimeAdded, ['extra_time' => self::extraOf($order)]),
            OrderType::ExtraDevices => $this->text(self::subscriptionOf($order), BotText::ExtraDevicesAdded, ['extra_devices' => self::extraOf($order), 'devices' => Messages::devices(self::subscriptionOf($order)->ip_limit)]),
            OrderType::WalletTopUp => $this->texts->render(BotText::WalletCharged, ['balance' => Messages::balance($order->user->balance(), $this->prices->messages())]),
            OrderType::Traffic => $this->texts->render(BotText::AgencyTrafficAdded, [
                'traffic' => Messages::bytes((int) $order->traffic_bytes),
                'remaining' => Messages::trafficBalance($order->user->ownBot?->trafficBalance() ?? 0),
            ]),
            OrderType::Usage => throw OrderType::usageNotDelivered(),
        };
    }

    /**
     * The order was paid and never delivered (Orders\Services\OrderService): no longer the customer's first purchase by
     * the time it was paid, or its service no longer theirs. What they paid is in their wallet.
     */
    public function notDeliveredText(Order $order): string
    {
        return ServiceChangedHandsException::says($order->notes)
            // No longer theirs: its new owner's own name for it is not theirs to read.
            ? $this->texts->render(BotText::PayServiceChangedHands, ['order' => $order->id, 'client' => self::subscriptionOf($order)->remote_name])
            : $this->texts->render(BotText::PayFirstPurchaseUsed, ['order' => $order->id]);
    }

    /** The order was paid but not delivered: support finishes it, nothing to pay again. */
    public function failedText(Order $order): string
    {
        return match ($order->type) {
            OrderType::Purchase => $this->texts->get(BotText::PayProvisionFailed),
            OrderType::Renewal => $this->texts->render(BotText::RenewFailed, ['client' => self::subscriptionOf($order)->shownAs()]),
            OrderType::ExtraTraffic, OrderType::ExtraTime, OrderType::ExtraDevices => $this->texts->render(BotText::ExtraFailed, ['client' => self::subscriptionOf($order)->shownAs(), 'extra' => self::extraOf($order)]),
            OrderType::WalletTopUp => $this->texts->get(BotText::TopupFailed),
            OrderType::Traffic => $this->texts->get(BotText::AgencyTrafficFailed),
            OrderType::Usage => throw OrderType::usageNotDelivered(),
        };
    }

    /**
     * A renewal's text (Renewed, AutoRenewed) with `%leftover%`: what becomes of the traffic left — expiring with the
     * current period, or carried over; nothing on a server that sells fixed packages, whose panel decides it. Under it,
     * whatever its wording: the plan it moved the service from (RenewPlanChange, `plan_was`), the renewals ahead it
     * replaced (RenewedReplaced, `replaced_by`), and the gifts it came with (GiftLines::given()).
     *
     * @param array<string, scalar|Html> $extra The text's own values
     */
    public function renewalText(Order $renewal, BotText $text, array $extra = []): string
    {
        $subscription = self::subscriptionOf($renewal);
        $leftover = $this->periodNote($subscription);
        if ($leftover === '' && !$this->providers->sellsPackages($subscription->server) && $this->carried($renewal, $subscription)) {
            $leftover = $this->texts->part(BotText::RenewalLeftoverCarried);
        }
        $replaced = Order::query()->where('replaced_by', $renewal->id)->orderBy('id')->pluck('id')->all();

        return BotTexts::paragraphs(
            $this->text($subscription, $text, ['leftover' => $leftover] + $extra),
            $this->planChanged($renewal),
            $replaced === [] ? '' : $this->texts->part(BotText::RenewedReplaced, [
                // A left-to-right mark before each — after the Persian words, «#142» would read «142#» — and a right-to-left
                // one after it, so the list and the words after it stay right to left: «#142، #143» unclosed is one
                // left-to-right run, read from its end.
                'orders' => implode('، ', array_map(static fn(mixed $id): string => "\u{200E}#" . (int) $id . "\u{200F}", $replaced)),
            ]),
            $this->gifts->given($renewal, $this->prices->messages()),
        );
    }

    /**
     * The words of a renewal paid and not delivered (Orders\Services\OrderService::notRenewed(): a renewal ahead its
     * checkout did not show came first) by what paid it — its notice's (variables `client`, `order`), then the one in
     * place of its checkout and its «پرداخت دوباره»: its money back in the wallet it was paid from (RenewalNotDelivered,
     * RenewalToWallet); paid into the wallet, money that never was there, for one paid by card or online
     * (RenewalNotDeliveredCredited, RenewalToWalletCredited); not a word of money for a free one, which moved none
     * (RenewalNotDeliveredFree, RenewalToWalletFree).
     *
     * @return array{BotText, BotText}
     */
    public static function notRenewedTexts(Order $renewal): array
    {
        if (!Money::isPositive($renewal->amount)) {
            return [BotText::RenewalNotDeliveredFree, BotText::RenewalToWalletFree];
        }
        $payment = $renewal->payments()->with('method')->get()->first(static fn(Payment $payment): bool => $payment->notRenewed());

        return $payment === null || $payment->isFromWallet()
            ? [BotText::RenewalNotDelivered, BotText::RenewalToWallet]
            : [BotText::RenewalNotDeliveredCredited, BotText::RenewalToWalletCredited];
    }

    /**
     * «پلن: A ← B» (RenewPlanChange) under a renewal that moved its service onto its plan from another (`plan_was`);
     * empty for any other — and for one whose plan before is gone, which has no name to say.
     */
    private function planChanged(Order $renewal): Html|string
    {
        $was = $renewal->plan_was === null ? null : Plan::query()->find($renewal->plan_was);
        if ($was === null || $renewal->plan === null) {
            return '';
        }

        return $this->texts->part(BotText::RenewPlanChange, ['plan_was' => PremiumText::plan($was), 'plan' => PremiumText::plan($renewal->plan)]);
    }

    /**
     * That the service is frozen with its server and loses nothing meanwhile, with the owner's reason — or, one its
     * customer's wallet keeps off too (offForWallet()), that it comes on afterwards once that wallet is topped up —; ''
     * for any other. For its screen and the notice of one handed over.
     */
    public function frozen(Subscription $subscription): Html|string
    {
        if (!$subscription->isFrozen()) {
            return '';
        }
        $reason = trim((string) $subscription->server->freeze_reason);
        $note = ['note' => $reason === '' ? '' : $this->texts->part(BotText::AdminNote, ['comment' => $reason])];

        return $this->offForWallet($subscription)
            ? $this->texts->part(BotText::ServiceFrozenUnpaidHint, ['need' => $this->resumeNeed($subscription)] + $note)
            : $this->texts->part(BotText::ServiceFrozenHint, $note);
    }

    /**
     * With a renewal queued behind the current period: how much traffic expires when that period ends and what the next
     * one starts with; '' when nothing expires.
     */
    public function periodNote(Subscription $subscription): Html|string
    {
        $expiring = $subscription->expiringBytes();
        if ($expiring === 0 || $subscription->period_ends_at === null) {
            return '';
        }

        return $this->texts->part(BotText::RenewalLeftoverUntil, [
            'expiring' => Messages::bytes($expiring),
            'date' => Persian::date($subscription->period_ends_at),
            'next' => Messages::bytes($subscription->next_period_bytes ?? 0),
        ]);
    }

    /**
     * A renewal's device limit as the customer gets it (`$after`, ServiceTerms::preview()): the one queued behind the
     * period in use, else the one it sets at once.
     */
    public static function devicesAfter(Subscription $after): string
    {
        return Messages::devices($after->next_period_ip_limit ?? $after->ip_limit);
    }

    /**
     * With a renewal's device limit queued behind the period in use and other than the limit now: from when it holds
     * (the devices bought until then stay); '' otherwise.
     */
    public function devicesFrom(Subscription $after): Html|string
    {
        if ($after->next_period_ip_limit === null || $after->period_ends_at === null || $after->next_period_ip_limit === $after->ip_limit) {
            return '';
        }

        return $this->texts->part(BotText::RenewalDevicesFrom, ['date' => Persian::date($after->period_ends_at)]);
    }

    /**
     * The line saying when the shop removes the service by itself (ServiceCleanup::removesAt()): an ended service unless
     * it is renewed first, a free test by the test accounts' rule. For its screen and its renewal's checkout; '' when the
     * shop does not remove it — nor one its panel lost: gone already.
     */
    public function removal(Subscription $subscription): Html|string
    {
        $at = $subscription->status === SubscriptionStatus::Deleted ? null : $this->cleanup->removesAt($subscription);
        if ($at === null) {
            return '';
        }

        return $this->texts->part($subscription->is_test ? BotText::ServiceTestRemoval : BotText::ServiceRemoval, ['date' => Persian::date($at, withTime: true)]);
    }

    /**
     * Whether the renewal carried the traffic left into the renewed period: its method carries it (a reset of the time
     * always, a reset of the traffic never, an extension as the shop does) and more is left than it gave — the traffic
     * delivered, else its package's (a plan's, or one built), as the renewal reads it (ProvisioningService::renew()).
     */
    private function carried(Order $renewal, Subscription $subscription): bool
    {
        $given = $renewal->given_bytes ?? $renewal->package()->bytes ?? $subscription->plan?->trafficBytes() ?? 0;
        $carries = match ($renewal->renewal_method ?? RenewalMethod::Extend) {
            RenewalMethod::Extend => $this->renewal->carriesTraffic(),
            RenewalMethod::ResetTraffic => false,
            RenewalMethod::ResetTime => true,
        };

        return $carries && $given > 0 && ($subscription->remainingBytes() ?? 0) > $given;
    }

    /**
     * A QR card Telegram refused: thrown on when Telegram was out of reach or asked to wait — the text would fare no
     * better now, and the caller's retry sends the card again —; any other refusal (a picture it would not take) is
     * logged, and the caller sends the text with the link in its place.
     *
     * @throws TelegramApiException
     */
    private function cardRefused(TelegramApiException $e, Subscription $subscription): void
    {
        if ($e->refusal()->isTransient()) {
            throw $e;
        }
        $this->logger->warning('Telegram refused the QR card of subscription {id}, its text goes alone: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);
    }

    /**
     * The QR card's JPEG, or null when it is off, the service hands over no link (deliverable()), GD cannot draw it, or
     * the text is too long for a caption.
     */
    private function card(Subscription $subscription, string $caption): ?string
    {
        $link = $subscription->deliverable()->link;
        if ($link === null || !$this->settings->qrEnabled() || TelegramHtml::visibleLength($caption) > Limits::CAPTION) {
            return null;
        }

        return $this->qr->render($link);
    }

    /**
     * values() for a text that hands the service over without its link — its configs, or its username and password —:
     * all but the link (TextCatalog::CONFIGS_SERVICE and CREDENTIALS_SERVICE, `%configs%` and `%credentials%` aside).
     *
     * @return array<string, string|Html|PremiumText>
     */
    private function unlinkedValues(Subscription $subscription): array
    {
        return array_diff_key($this->values($subscription), ['subscription' => true]);
    }

    /** The text handing the configs over in place of a link's card (`$text`), for a server delivering configs alone. */
    private static function configsText(BotText $text): BotText
    {
        return match ($text) {
            BotText::PaySuccess => BotText::PaySuccessConfigs,
            BotText::LinkRotated => BotText::ConfigsRotated,
            BotText::ServiceMoved => BotText::ServiceMovedConfigs,
            BotText::TestDelivered => BotText::TestDeliveredConfigs,
            default => throw new \LogicException("The bot text \"{$text->value}\" hands no service over."),
        };
    }

    /** The same for a server delivering the username and password alone. */
    private static function credentialsText(BotText $text): BotText
    {
        return match ($text) {
            BotText::PaySuccess => BotText::PaySuccessCredentials,
            BotText::LinkRotated => BotText::CredentialsRotated,
            BotText::ServiceMoved => BotText::ServiceMovedCredentials,
            BotText::TestDelivered => BotText::TestDeliveredCredentials,
            default => throw new \LogicException("The bot text \"{$text->value}\" hands no service over."),
        };
    }

    /**
     * delivery() on a server handing over the username and password: `$text`'s counterpart (credentialsText()) with them
     * in place of the card — or, beside the link, the card then CredentialsFollowUp —, a message of their own, never a
     * caption. An admin's wording that would pass what one message holds gives way to them alone. What the website keeps
     * (and an email sends) has CredentialsKeptElsewhere in their place: a password is kept encrypted, never in a notice.
     */
    private function credentialsDelivery(Subscription $subscription, BotText $text, Deliverable $deliverable): ServiceDelivery
    {
        $link = $deliverable->delivery->link();
        $own = $link ? BotText::CredentialsFollowUp : self::credentialsText($text);
        $values = $link ? ['client' => $subscription->remote_name] : $this->unlinkedValues($subscription);
        $credentials = $this->credentials($deliverable->credentials);
        $message = $this->texts->render($own, $values + ['credentials' => $credentials]);
        if (TelegramHtml::visibleLength($message) > Limits::MESSAGE) {
            $message = $credentials->html;
        }
        $kept = $this->texts->render($own, $values + ['credentials' => $this->texts->part(BotText::CredentialsKeptElsewhere)]);
        if (!$link) {
            return new ServiceDelivery(null, [$message], false, $kept);
        }
        $caption = $this->text($subscription, $text);

        return new ServiceDelivery($caption, [$message], false, BotTexts::paragraphs($caption, $kept));
    }

    /**
     * `$text` with as many of the configs as fit one message (Limits::MESSAGE, as Telegram counts it) — none, should its
     * wording leave no room —, the rest in messages of their own, each with as many as fit: a config is never cut.
     *
     * @param array<string, string|Html|PremiumText> $values The text's values but `configs`
     * @param non-empty-list<string> $configs
     * @return non-empty-list<string>
     */
    private function split(BotText $text, array $values, array $configs): array
    {
        $blocks = array_map(self::block(...), $configs);
        $carried = count($blocks);
        $first = $this->withConfigs($text, $values, $blocks);
        while ($carried > 0 && TelegramHtml::visibleLength($first) > Limits::MESSAGE) {
            $carried--;
            $first = $this->withConfigs($text, $values, array_slice($blocks, 0, $carried));
        }

        $messages = [$first];
        $rest = '';
        foreach (array_slice($blocks, $carried) as $block) {
            if ($rest !== '' && TelegramHtml::visibleLength($rest . "\n\n" . $block) > Limits::MESSAGE) {
                $messages[] = $rest;
                $rest = '';
            }
            $rest = $rest === '' ? $block : $rest . "\n\n" . $block;
        }
        if ($rest !== '') {
            $messages[] = $rest;
        }

        return $messages;
    }

    /**
     * `$text` handing configs over when none are to be had: its headline and the service's details as they are, the words
     * that the configs are not available now (ConfigsUnavailable) where they go — those words alone should an admin's
     * wordings together pass what one message holds.
     *
     * @param array<string, string|Html|PremiumText> $values The text's values but `configs`
     */
    private function unavailable(BotText $text, array $values): string
    {
        $none = $this->texts->get(BotText::ConfigsUnavailable);
        $words = $this->texts->render($text, $values + ['configs' => Html::of($none)]);

        return TelegramHtml::visibleLength($words) > Limits::MESSAGE ? $none : $words;
    }

    /**
     * `$text` with every config, as the website keeps it and an email sends it (kept()), as many as its column holds
     * (WORDS_MOST): the rest are on the service's page. What is said of several alike — an account's links, one a port —
     * is said once, and a wording the admin emptied leaves its line out.
     *
     * @param array<string, string|Html|PremiumText> $values
     * @param non-empty-list<string> $configs
     */
    private function whole(BotText $text, array $values, array $configs): string
    {
        $blocks = array_map($this->kept(...), $configs, array_keys($configs));
        $blocks = array_values(array_unique(array_filter($blocks, static fn(string $block): bool => $block !== '')));
        $words = $this->withConfigs($text, $values, $blocks);
        while (count($blocks) > 1 && strlen($words) > self::WORDS_MOST) {
            array_pop($blocks);
            $words = $this->withConfigs($text, $values, $blocks);
        }

        return $words;
    }

    /**
     * `$text` filled with its values and the configs' blocks (block()), a blank line between two; with none carried, the
     * blank lines around the empty `%configs%` close up.
     *
     * @param array<string, string|Html|PremiumText> $values
     * @param list<string> $blocks
     */
    private function withConfigs(BotText $text, array $values, array $blocks): string
    {
        $filled = $this->texts->render($text, $values + ['configs' => Html::of(implode("\n\n", $blocks))]);

        return $blocks === [] ? (string) preg_replace("/\n{3,}/", "\n\n", trim($filled)) : $filled;
    }

    /**
     * `%config_name%`: what the config at `$index` of the list calls itself (cut to NAME_MOST, as configName() cuts it),
     * or ConfigUnnamed with its place — set apart in a line as a name is (PremiumText::inLine()), so a Latin or a
     * flag-led one leaves the line right to left. A premium emoji a remark spells out is its plain emoji — one inside
     * another too, so none is left —, before the cut (never a tag cut in two): only the shop's own words draw one.
     */
    private function nameOf(string $config, int $index): PremiumText
    {
        $remark = self::remark($config);
        $name = $remark ?? TelegramHtml::visible($this->texts->part(BotText::ConfigUnnamed, ['place' => Persian::digits($index + 1)])->html);
        do {
            $tagged = $name;
            $name = PlainWording::shown($name);
        } while ($name !== $tagged);

        return PremiumText::name($remark === null ? $name : Limits::fit($name, self::NAME_MOST), null);
    }

    /**
     * What a config calls itself (ConfigLinks::name(): on one line) as the bot shows it over the config — in the
     * customer's messages, over its QR card, on support's service page —, cut to NAME_MOST; null for none. Plain text, to
     * escape.
     */
    public static function configName(string $config): ?string
    {
        $name = self::remark($config);

        return $name === null ? null : Limits::fit($name, self::NAME_MOST);
    }

    /** The name in the config itself — of one that is a file, the name it is sent under —; null for none. */
    private static function remark(string $config): ?string
    {
        return ConfigFile::read($config)->name ?? ConfigLinks::name($config);
    }

    /**
     * A config as `%configs%` shows it: what it calls itself (configName()) on the line over it, and the config in
     * `<code>` — one tap copies it —, both escaped; one that is a file as its name alone, the file sent on its own
     * (sendFiles()).
     */
    private static function block(string $config): string
    {
        return ConfigFile::is($config) ? '📎 <b>' . htmlspecialchars(self::configName($config) ?? '') . '</b>' : self::coded($config, $config);
    }

    /** What a config calls itself (configName()) on the line over `$contents` in `<code>`, both escaped. */
    private static function coded(string $config, string $contents): string
    {
        $name = self::configName($config);
        $code = '<code>' . htmlspecialchars($contents) . '</code>';

        return $name === null ? $code : htmlspecialchars($name) . "\n" . $code;
    }

    /**
     * The config at `$index` as the website keeps it and an email sends it: as block() shows it, but for what is never
     * kept in the clear — a file, whose text holds the customer's private key, is its name and where it is to be had
     * (ConfigFileKeptElsewhere); an account's link (ClientLink::isAccount()) its name over CredentialsKeptElsewhere, as
     * the username and password themselves are kept (credentialsDelivery()).
     */
    private function kept(string $config, int $index): string
    {
        if (ConfigFile::is($config)) {
            return $this->texts->part(BotText::ConfigFileKeptElsewhere, ['config_name' => $this->nameOf($config, $index)])->html;
        }
        if (ClientLink::isAccount($config)) {
            return trim(htmlspecialchars(self::configName($config) ?? '') . "\n" . $this->texts->part(BotText::CredentialsKeptElsewhere)->html);
        }

        return self::block($config);
    }

    /**
     * The QR card of a config: of its link, or of a file's text — null too when that is too long to scan
     * (QrCard::FILE_TEXT_MOST), or it holds no whole file.
     */
    private function codeOf(string $config): ?string
    {
        if (!ConfigFile::is($config)) {
            return $this->qr->render($config);
        }
        $file = ConfigFile::read($config);

        return $file === null ? null : $this->qr->renderFile($file->text);
    }

    /** What a config's customer copies: the link, or the file's text; null for no whole file. */
    private static function contents(string $config): ?string
    {
        return ConfigFile::is($config) ? ConfigFile::read($config)?->text : $config;
    }

    /**
     * The messages after a delivery's first, the last with `$last` (its buttons); one Telegram refuses is logged, and
     * the rest are left: the first went already (deliver()).
     *
     * @param list<string> $messages
     * @param array<string, mixed> $last
     */
    private function sendAfter(int|string $chatId, Subscription $subscription, array $messages, array $last): void
    {
        foreach ($messages as $i => $message) {
            try {
                $this->api->sendMessage($chatId, $message, ($i === array_key_last($messages) ? $last : []) + BotApi::NO_LINK_PREVIEW);
            } catch (TelegramApiException $e) {
                $this->logger->warning('Sent subscription {id} but not all of its configs: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);

                return;
            }
        }
    }

    /**
     * `$markup` under message `$messageId` of the chat, sent without it (showConfigs()); one Telegram refuses too — it
     * asked to wait, most likely — is logged: nothing else is left to try.
     *
     * @param array<string, mixed> $markup
     */
    private function buttonsOn(Context $ctx, Subscription $subscription, ?int $messageId, array $markup): void
    {
        if ($messageId === null) {
            return;
        }
        try {
            $ctx->api->editMessageReplyMarkup($ctx->chatId(), $messageId, $markup);
        } catch (TelegramApiException $e) {
            $this->logger->warning('The configs of subscription {id} were left without their buttons: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);
        }
    }

    /**
     * «کد QR کانفیگ‌ها» under the list and its links, while the QR card is on and they are more than one — one config's
     * card is on its own screen.
     *
     * @param non-empty-list<string> $configs
     * @return list<array<string, mixed>>
     */
    private function qrAll(Subscription $subscription, array $configs): array
    {
        return $this->qrOffered() && count($configs) > 1 ? [$this->qrButton($subscription)] : [];
    }

    /** @return array<string, mixed> «کد QR کانفیگ‌ها» of the service: a QR card of each config (SubscriptionHandler). */
    private function qrButton(Subscription $subscription): array
    {
        return InlineKeyboard::callback($this->texts->get(BotText::ConfigsQrButton), SubscriptionHandler::serviceCallback($subscription->id, SubscriptionHandler::QR));
    }

    /**
     * `$options` with `$buttons` as a row over the inline keyboard they carry, or as their keyboard; as they are with no
     * buttons, or with buttons of another kind (a reply keyboard).
     *
     * @param array<string, mixed> $options
     * @param list<array<string, mixed>> $buttons
     * @return array<string, mixed>
     */
    private static function withRow(array $options, array $buttons): array
    {
        $markup = $options['reply_markup'] ?? ['inline_keyboard' => []];
        if ($buttons === [] || !is_array($markup) || !is_array($markup['inline_keyboard'] ?? null)) {
            return $options;
        }

        return ['reply_markup' => ['inline_keyboard' => [$buttons, ...array_values($markup['inline_keyboard'])]]] + $options;
    }

    private static function subscriptionOf(Order $order): Subscription
    {
        return $order->subscription ?? throw new \LogicException("Order #{$order->id} has no subscription.");
    }

    /** What an order of extra traffic, time or devices brings, in words: «۱۰ گیگابایت», «۷ روز», «۲ کاربر». */
    private static function extraOf(Order $order): string
    {
        $kind = ExtraKind::of($order->type) ?? throw new \LogicException("Order #{$order->id} buys no extra.");

        return $kind->words($kind->quantityOf($order));
    }
}
