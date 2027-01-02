<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\AutoRenewUnavailableException;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RenewalSettings;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\EarlyRenewalGifts;
use App\Modules\Telegram\Notifications\OwedMessage;
use App\Modules\Telegram\Notifications\OwedMessages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * One of the customer's services, opened from «سرویس‌های من»:
 *   sub:{id}            → the service as its panel sees it now (the row's last numbers, flagged, when the panel is out
 *                         of reach), with the username and password to copy while its server hands them over
 *   sub:{id}:refresh    → the same from the panel only: out of reach, a popup says so and the screen stays
 *   sub:{id}:link       → «لینک اشتراک»: the kept link (QR card or text) in place of the screen, no panel asked
 *   sub:{id}:configs    → «📄 کانفیگ‌ها», while the customer can open the service's configs (ServiceConfigs::offered():
 *                         handed over by its server, or inside the link it hands): their list in place of the screen,
 *                         a button each (ServiceConfigs::opened(): the ones inside the link read from the panel now)
 *   sub:{id}:cfglist    → the same list as kept, no panel asked: the way back from what was drawn from it
 *   sub:{id}:cfg:{i}:{h} → one config of the list (its place from 0, the first 8 hex of its sha1): its QR card with its
 *                         link, or its link alone; a list changed since the button was drawn is redrawn, said in a popup
 *   sub:{id}:cfgqr:{i}:{h} → «🖼️ کد QR» under a config whose words are too long for a caption: its QR card, in the chat
 *   sub:{id}:cfglinks   → «📋 همه لینک‌ها» under a list too long for one message: every config as text in its place
 *   sub:{id}:qr         → «کد QR کانفیگ‌ها», under a configs message: a QR card of each config, in the chat
 *   sub:{id}:rotate     → «تغییر لینک» asks first; `rotate:yes` claims that confirmation once, so a second tap
 *                         cannot kill the link just delivered
 *   sub:{id}:autorenew:{on|off} → «تمدید خودکار» set to what the button says (a button drawn before it said, without
 *                         one, flips it); only the buttons are redrawn
 *   sub:{id}:renew      → the renewal's checkout, or the plans to pick for one without a plan (RenewalHandler)
 *   sub:{id}:report     → «ارسال گزارش اختلال»: a support ticket about the service (TicketHandler::report())
 *   sub:{id}:delete     → «🗑️ حذف سرویس», for a service the wallet pays as it is used alone, asks first; `delete:yes`
 *                         claims that confirmation once, and deletes it (SubscriptionActions::deleteOwn())
 * A service the wallet pays as it is used («پرداخت به ازای مصرف», Subscription::isMetered()) has a screen of its own
 * (usageDetails()): no renewal, extras, «تمدید خودکار» nor «انتقال سرویس» — a button of them drawn before is refused in
 * MeteredGates' words (UsageRenewRefused, UsageAutoRenewRefused, UsageExtrasRefused; the transfer's own refusal says
 * MeteredGates::TRANSFER) —, but «➕ افزایش موجودی» and «🗑️ حذف سرویس».
 * «🔁 انتقال سرویس», while the shop lets customers hand a service on, is ServiceTransferHandler's; «📚 آموزش اتصال», while
 * the shop's menu has «📚 آموزش» and a device customers see, is TutorialHandler's (its devices as a new message, the
 * screen staying).
 * Any of its screens leaves whatever step the chat was at, so nothing typed next is taken as an old step's answer.
 */
final class SubscriptionHandler implements Handler
{
    public const PREFIX = 'sub:';

    /** «کد QR کانفیگ‌ها»'s action: `sub:{id}:qr` (ServiceCard draws the button under a configs message). */
    public const QR = 'qr';

    /** One config of the list's action: `sub:{id}:cfg:{place}:{fingerprint}` (configCallback()). */
    public const CONFIG = 'cfg';

    /** «🖼️ کد QR»'s action under one config's words: `sub:{id}:cfgqr:{place}:{fingerprint}` (configCallback()). */
    public const CONFIG_QR = 'cfgqr';

    /** «📄 همه کانفیگ‌ها»'s action, back to the list as kept: `sub:{id}:cfglist`. */
    public const CONFIG_LIST = 'cfglist';

    /** «📋 همه لینک‌ها»'s action under the list: `sub:{id}:cfglinks`. */
    public const CONFIG_LINKS = 'cfglinks';

    /** «📄 کانفیگ‌ها»'s action: `sub:{id}:configs`. */
    private const CONFIGS = 'configs';

    /** The conversation's state while «تغییر لینک» waits for its confirmation, the service's id after it. */
    private const ROTATING = 'sub.rotate.';

    /** «🗑️ حذف سرویس»'s action: `sub:{id}:delete`, `sub:{id}:delete:yes` once confirmed. */
    private const DELETE = 'delete';

    /** The conversation's state while «حذف سرویس» waits for its confirmation, the service's id after it. */
    private const DELETING = 'sub.delete.';

    /** What a «تمدید خودکار» button sets the switch to: `sub:{id}:autorenew:{on|off}`. */
    private const ON = 'on';
    private const OFF = 'off';

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly RenewalHandler $renewal,
        private readonly TicketHandler $tickets,
        private readonly AutoRenewal $autoRenewal,
        private readonly RenewalSettings $renewalSettings,
        private readonly ExtrasHandler $extras,
        private readonly ServiceTransferHandler $transfer,
        private readonly TutorialHandler $tutorials,
        private readonly Pricing $pricing,
        private readonly ServiceCard $card,
        private readonly OwedMessages $owed,
        private readonly ServiceConfigs $configs,
        private readonly CustomerServices $services,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly LoggerInterface $logger,
        private readonly PriceDisplay $prices,
        private readonly CustomerRenewal $renewals,
        private readonly SubscriptionActions $actions,
        private readonly MeteringSettings $metering,
        private readonly EarlyRenewalGifts $earlyGifts,
    ) {}

    /** The service's screen; `$action` one of its buttons (refresh, link, rotate…). */
    public static function serviceCallback(int $subscriptionId, string ...$action): string
    {
        return CallbackData::build(self::PREFIX, $subscriptionId, ...$action);
    }

    /**
     * `$action` (CONFIG, CONFIG_QR) on the config at `$index` (from 0) of the service's list, with what tells it from
     * another (fingerprint()): a list that changed since the button was drawn is told (configAt()).
     */
    public static function configCallback(int $subscriptionId, string $action, int $index, string $config): string
    {
        return self::serviceCallback($subscriptionId, $action, (string) $index, self::fingerprint($config));
    }

    /** The «تمدید خودکار» button that sets the service's switch `$on`. */
    public static function autoRenewCallback(int $subscriptionId, bool $on): string
    {
        return self::serviceCallback($subscriptionId, 'autorenew', $on ? self::ON : self::OFF);
    }

    public function handle(Context $ctx): void
    {
        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        $action = $args[1] ?? 'show';

        $subscription = $this->services->find($ctx, (int) ($args[0] ?? 0));
        if ($subscription === null) {
            return;
        }
        // Not for a confirmation, which claims the step that asked for it, nor for what opens no screen: the switch, and
        // the QR cards under a message of configs.
        if (!in_array($action, ['autorenew', self::QR], true) && ($args[2] ?? null) !== 'yes') {
            $ctx->session->leave();
        }

        match (true) {
            $action === 'refresh' => $this->show($ctx, $subscription, refresh: true),
            $action === 'rotate' && ($args[2] ?? null) === 'yes' => $this->rotate($ctx, $subscription),
            $action === 'rotate' => $this->confirmRotate($ctx, $subscription),
            $action === 'link' => $this->link($ctx, $subscription),
            $action === self::CONFIGS => $this->configs($ctx, $subscription, fresh: true),
            $action === self::CONFIG_LIST => $this->configs($ctx, $subscription, fresh: false),
            $action === self::CONFIG => $this->config($ctx, $subscription, (int) ($args[2] ?? -1), $args[3] ?? ''),
            $action === self::CONFIG_QR => $this->configQr($ctx, $subscription, (int) ($args[2] ?? -1), $args[3] ?? ''),
            $action === self::CONFIG_LINKS => $this->configLinks($ctx, $subscription),
            $action === self::QR => $this->qrCards($ctx, $subscription),
            $action === 'autorenew' => $this->setAutoRenew($ctx, $subscription, match ($args[2] ?? null) {
                self::ON => true,
                self::OFF => false,
                default => !$subscription->auto_renew,
            }),
            $action === 'renew' => $this->renewal->checkout($ctx, $subscription),
            $action === 'report' => $this->tickets->report($ctx, $subscription),
            $action === self::DELETE && ($args[2] ?? null) === 'yes' => $this->delete($ctx, $subscription),
            $action === self::DELETE => $this->confirmDelete($ctx, $subscription),
            default => $this->show($ctx, $subscription),
        };
    }

    /**
     * The screen, read from the panel with presence (ProvisioningService::look(), which skips a panel in backoff so the
     * customer never waits out its timeout). Unread, it shows the row's last numbers, flagged — but a `$refresh` promises
     * the panel's numbers, so then a popup says the panel was not reached and the screen stays as it was. A service the
     * panel turns out to have lost (look() marks it deleted) shows what it was with the way back alone: any other button
     * of it would find nothing.
     */
    private function show(Context $ctx, Subscription $subscription, bool $refresh = false): void
    {
        $client = null;
        $live = false;
        try {
            $client = $this->provisioning->look($subscription);
            $live = true;
        } catch (ServiceNotReadException) {
            // The row's last known numbers, flagged.
        }
        if (!$live && $refresh) {
            $ctx->answer($this->texts->get(BotText::ServiceRefreshFailed), alert: true);

            return;
        }

        $gone = $subscription->status === SubscriptionStatus::Deleted;
        $rotates = !$gone && $this->rotates($subscription);
        if ($refresh) {
            $ctx->answer($this->texts->get(BotText::ServiceRefreshed));
        }
        // Its customer is the one asking: what its meter's state reads of them is at hand.
        $subscription->setRelation('user', $ctx->user);
        $keyboard = $gone ? InlineKeyboard::make()->row($this->buttons->backToServices(MenuHandler::subscriptionsCallbackFor($subscription)))->build() : $this->keyboard($subscription, $rotates);
        $text = $subscription->isMetered() ? $this->usageDetails($ctx->user, $subscription, $client, $live, $rotates) : $this->details($subscription, $client, $live, $rotates);
        $ctx->edit($text, ['reply_markup' => $keyboard]);
    }

    /**
     * «لینک اشتراک»: the kept link in place of the screen, with «بازگشت» to it — no panel asked, so it works while one is
     * down. A button drawn before the service stopped handing a link over (its server's «تحویل سرویس» changed) redraws
     * the screen.
     */
    private function link(Context $ctx, Subscription $subscription): void
    {
        if ($subscription->deliverable()->link === null) {
            $this->show($ctx, $subscription);

            return;
        }
        $this->card->show($ctx, $subscription, BotText::LinkRequested, $this->backToService($subscription));
    }

    /**
     * «📄 کانفیگ‌ها»: the configs' list in place of the screen — read `$fresh` when entered from the screen (ServiceConfigs::
     * opened(): the ones inside the link are read from the panel then alone), as kept on the way back from what was drawn
     * from it (list()) —; a service whose one config is a file opens straight on it, the file sent. A button drawn
     * since they stopped being offered redraws the screen (one of a service gone since is not found: handle()).
     */
    private function configs(Context $ctx, Subscription $subscription, bool $fresh): void
    {
        if (!$this->configs->offered($subscription)) {
            $this->show($ctx, $subscription);

            return;
        }
        $configs = $fresh ? $this->configs->opened($subscription) : $this->configs->kept($subscription);
        if ($fresh && $configs !== null && count($configs) === 1 && ConfigFile::is($configs[0])) {
            $this->card->showConfig($ctx, $subscription, $configs, 0, $this->buttons->backOnly(self::serviceCallback($subscription->id)));

            return;
        }
        $this->list($ctx, $subscription, $configs);
    }

    /**
     * The list in place of the tapped message (ServiceCard::showConfigList()), with «بازگشت» to the screen — or, none to be
     * had, that they are not available now.
     *
     * @param non-empty-list<string>|null $configs
     */
    private function list(Context $ctx, Subscription $subscription, ?array $configs): void
    {
        if ($configs === null) {
            $ctx->edit($this->texts->get(BotText::ConfigsUnavailable), $this->backToService($subscription));

            return;
        }
        $this->card->showConfigList($ctx, $subscription, $configs, $this->configs->insideLink($subscription), $this->buttons->backOnly(self::serviceCallback($subscription->id)));
    }

    /** One config of the list in place of it (ServiceCard::showConfig()), with «بازگشت» to the screen. */
    private function config(Context $ctx, Subscription $subscription, int $index, string $fingerprint): void
    {
        $configs = $this->configAt($ctx, $subscription, $index, $fingerprint);
        if ($configs !== null) {
            $this->card->showConfig($ctx, $subscription, $configs, $index, $this->buttons->backOnly(self::serviceCallback($subscription->id)));
        }
    }

    /**
     * «🖼️ کد QR» under a config whose words are too long for a caption: its QR card, named, under it — the tap answered
     * first, as the card takes a moment to draw. A button left from before the QR card was switched off does nothing;
     * the card not drawn says something went wrong.
     */
    private function configQr(Context $ctx, Subscription $subscription, int $index, string $fingerprint): void
    {
        $configs = $this->configAt($ctx, $subscription, $index, $fingerprint);
        if ($configs === null) {
            return;
        }
        $ctx->answer();
        if ($this->card->qrOffered() && $this->card->sendConfigQrs($ctx->chatId(), $subscription, [$configs[$index]]) === 0) {
            $ctx->reply($this->texts->message(BotText::Error));
        }
    }

    /**
     * The configs as kept (ServiceConfigs::kept(): the panel is not asked again) while they still have the one a button
     * was drawn for at `$index`; else null, with the screen redrawn — the service's once they are not offered, else the
     * list as kept (or that none are to be had), a popup saying it changed (ConfigChanged).
     *
     * @return non-empty-list<string>|null
     */
    private function configAt(Context $ctx, Subscription $subscription, int $index, string $fingerprint): ?array
    {
        if (!$this->configs->offered($subscription)) {
            $this->show($ctx, $subscription);

            return null;
        }
        $configs = $this->configs->kept($subscription);
        if ($configs !== null && isset($configs[$index]) && self::fingerprint($configs[$index]) === $fingerprint) {
            return $configs;
        }
        $ctx->answer($this->texts->get(BotText::ConfigChanged), alert: true);
        $this->list($ctx, $subscription, $configs);

        return null;
    }

    /**
     * «📋 همه لینک‌ها» under the list: every config of it, as kept, as text in its place (ServiceCard::showConfigs()), with
     * «بازگشت» to the list.
     */
    private function configLinks(Context $ctx, Subscription $subscription): void
    {
        if (!$this->configs->offered($subscription)) {
            $this->show($ctx, $subscription);

            return;
        }
        $configs = $this->configs->kept($subscription);
        if ($configs === null) {
            $this->list($ctx, $subscription, null);

            return;
        }
        $this->card->showConfigs($ctx, $subscription, $configs, $this->buttons->backOnly(self::serviceCallback($subscription->id, self::CONFIG_LIST)));
    }

    /**
     * «کد QR کانفیگ‌ها»: a QR card of each config, under the message it was tapped on — the tap answered first, as the
     * cards take a moment to draw: the configs inside the link as kept with the list it was drawn under, handed ones as
     * kept and read once when none are (ServiceConfigs::opened()). None to be had says so; none drawn (each too long for a
     * code) says something went wrong. A button left from before the QR card was switched off does nothing; one left from
     * before they stopped being offered says so in a popup — there is no later to try them in.
     */
    private function qrCards(Context $ctx, Subscription $subscription): void
    {
        $offered = $this->card->qrOffered();
        $stale = $offered && !$this->configs->offered($subscription);
        $ctx->answer($stale ? $this->texts->get(BotText::ConfigsNotHandedOver) : null, alert: $stale);
        if (!$offered || $stale) {
            return;
        }
        $configs = $this->configs->insideLink($subscription) ? $this->configs->kept($subscription) : $this->configs->opened($subscription);
        if ($configs === null) {
            $ctx->reply($this->texts->get(BotText::ConfigsUnavailable));

            return;
        }
        if ($this->card->sendConfigQrs($ctx->chatId(), $subscription, $configs) === 0) {
            $ctx->reply($this->texts->message(BotText::Error));
        }
    }

    /**
     * «تمدید خودکار» set `$on`, as the button tapped says — so a second tap of it before the buttons were redrawn sets
     * the same again —: only the buttons are redrawn. Turning it on says when it renews and what the wallet pays.
     * Refused, the popup says what stops it for now where the customer has words for it (AutoRenewUnavailableException:
     * its server's services frozen or its renewals closed, its plan's currency), else that it is not available: the
     * buttons are redrawn without the switch — or, the service handed to someone else meanwhile, nothing of it is drawn:
     * the screen says it was not found, as any of its buttons would. A service the wallet pays as it is used has no
     * switch, whatever the button sets (UsageAutoRenewRefused).
     */
    private function setAutoRenew(Context $ctx, Subscription $subscription, bool $on): void
    {
        if ($subscription->isMetered()) {
            $ctx->answer($this->texts->get(BotText::UsageAutoRenewRefused), alert: true);
            $ctx->editKeyboard($this->keyboard($subscription, $this->rotates($subscription)));

            return;
        }
        try {
            $this->autoRenewal->set($subscription, $on);
        } catch (AutoRenewUnavailableException $e) {
            $ctx->answer($e->why ?? $this->texts->get(BotText::AutoRenewUnavailable), alert: true);
            $still = $this->services->find($ctx, $subscription->id);
            if ($still !== null) {
                $ctx->editKeyboard($this->keyboard($still, $this->rotates($still)));
            }

            return;
        }

        $ctx->answer($on ? $this->texts->render(BotText::AutoRenewEnabled, [
            'renews' => Messages::autoRenews($this->renewalSettings->defaultMethod(), $this->renewalSettings->autoRenewDays()),
            'days' => Persian::digits($this->renewalSettings->autoRenewDays()),
            // The customer's renewal price: an agent's at the agent price, less the automatic discount.
            'amount' => $this->prices->messages()->format($subscription->plan === null ? 0 : $this->pricing->renewal($ctx->user, $subscription, $subscription->plan)->amount()),
        ]) : $this->texts->get(BotText::AutoRenewDisabled), alert: $on);
        $ctx->editKeyboard($this->keyboard($subscription, $this->rotates($subscription)));
    }

    /**
     * Whether «تغییر لینک» is offered: its panel can change a client's link — and the service is not frozen with its server,
     * nor switched off for its balance (`meter_off_at`: its panel may hand a switched-off client's notice configs,
     * ProvisioningService::rotatable()).
     */
    private function rotates(Subscription $subscription): bool
    {
        return !$subscription->isFrozen() && $subscription->meter_off_at === null && $this->provisioning->rotates($subscription);
    }

    /** Whether the service's link may change now: it is active, and not switched off for its balance. */
    private static function changesLink(Subscription $subscription): bool
    {
        return $subscription->isActive() && $subscription->meter_off_at === null;
    }

    /**
     * «تغییر لینک» asks first; the chat waits on that one confirmation, which rotate() claims. A service not active, or
     * switched off for its balance, changes no link (ServiceInactive).
     */
    private function confirmRotate(Context $ctx, Subscription $subscription): void
    {
        if (!self::changesLink($subscription)) {
            $ctx->edit($this->texts->message(BotText::ServiceInactive), $this->backToService($subscription));

            return;
        }

        $ctx->session->enter(self::ROTATING . $subscription->id);
        $ctx->edit($this->texts->render(BotText::ServiceRotateConfirm, ['client' => $subscription->shownAs()]), [
            'reply_markup' => $this->buttons->confirmChange($subscription->id, BotText::ServiceRotateYes, self::serviceCallback($subscription->id, 'rotate', 'yes')),
        ]);
    }

    /**
     * The confirmed change: new credentials on the panel, then the new link — or configs, the username and password, or
     * the link and them, as its server delivers (ServiceCard::deliver()) — sent like a delivery in place of the
     * confirmation. The confirmation is claimed first, so a second tap (or one after the chat moved on) changes nothing.
     * A panel that failed it is said so; one nobody can say it of is said to have maybe changed it (ServiceRotateUnsure).
     * If the panel changed the link but Telegram refused the delivery, the customer gets a word and the buttons to get it
     * again (the service's screen, for the username and password), or the delivery once Telegram takes it (OwedMessages).
     */
    private function rotate(Context $ctx, Subscription $subscription): void
    {
        if (!$ctx->session->claim(self::ROTATING . $subscription->id)) {
            $ctx->answer($this->texts->get(BotText::ServiceRotateExpired), alert: true);

            return;
        }
        if (!self::changesLink($subscription)) {
            $ctx->answer($this->texts->get(BotText::ServiceInactive), alert: true);

            return;
        }

        try {
            $this->provisioning->rotateLink($subscription);
        } catch (ProviderException | DomainRuleException $e) {
            if ($e instanceof ValidationException && ($e->errors()['status'][0] ?? null) === ServiceTransfers::MOVED_ON) {
                // Handed to another account since the screen was drawn: said so, as a renewal or an extra says it.
                $this->services->movedOn($ctx, $e);

                return;
            }
            $this->logger->warning('Could not rotate the link of subscription {id} on {server}: {message}', ['id' => $subscription->id, 'server' => $subscription->server->name, 'message' => $e->getMessage()]);
            $ctx->edit($this->texts->get($e instanceof ChangeUnsureException ? BotText::ServiceRotateUnsure : BotText::ServiceRotateFailed), $this->backToService($subscription));

            return;
        }

        $ctx->done();
        $ctx->answer($this->texts->get(BotText::ServiceRotated));
        $ctx->delete();
        // The username and password are on the service's screen: «مشاهده سرویس» opens it.
        $buttons = $this->deliveryButtons($subscription);
        if ($subscription->deliverable()->delivery->credentials()) {
            $buttons[] = InlineKeyboard::callback($this->texts->get(BotText::ReminderOpenService), self::serviceCallback($subscription->id), 'primary');
        }
        $this->owed->tell(
            $ctx,
            OwedMessage::link($subscription),
            fn(): array => $this->card->deliver($ctx->chatId(), $subscription, BotText::LinkRotated),
            $this->texts->get(BotText::ServiceRotatedUnsent),
            ['reply_markup' => InlineKeyboard::make()->row(...$buttons)->build()],
        );
    }

    /**
     * «🗑️ حذف سرویس» asks first — what it deletes, that what it used last is charged first and nothing comes back —; the
     * chat waits on that one confirmation, which delete() claims. Only a service the wallet pays as it is used is its
     * customer's to delete: a button of any other (none is drawn) says so.
     */
    private function confirmDelete(Context $ctx, Subscription $subscription): void
    {
        if (!$subscription->isMetered()) {
            $ctx->answer(MeteredGates::NOT_DELETABLE, alert: true);

            return;
        }
        $ctx->session->enter(self::DELETING . $subscription->id);
        $ctx->edit($this->texts->render(BotText::ServiceDeleteConfirm, ['client' => $subscription->shownAs()]), [
            'reply_markup' => $this->buttons->confirmChange($subscription->id, BotText::ServiceDeleteYes, self::serviceCallback($subscription->id, self::DELETE, 'yes')),
        ]);
    }

    /**
     * The confirmed delete (SubscriptionActions::deleteOwn()), claimed first: a second tap, or one after the chat moved on,
     * deletes nothing. Said in place of the confirmation with the balance as the last charge left it, and «بازگشت» to the
     * list; refused, why in its place with the way back to its screen; no longer theirs, that it was not found.
     */
    private function delete(Context $ctx, Subscription $subscription): void
    {
        if (!$ctx->session->claim(self::DELETING . $subscription->id)) {
            $ctx->answer($this->texts->get(BotText::ServiceDeleteExpired), alert: true);

            return;
        }
        $shown = $subscription->shownAs();
        try {
            $this->actions->deleteOwn($subscription, $ctx->user);
        } catch (ModelNotFoundException) {
            $this->services->notFound($ctx);

            return;
        } catch (DomainRuleException $e) {
            // An order of it open, its panel out of reach, another change of it under way, or too many deletes.
            $ctx->edit($this->texts->render(BotText::ServiceDeleteFailed, ['reason' => $e->getMessage()]), $this->backToService($subscription));

            return;
        }

        $ctx->done();
        $words = $this->texts->render(BotText::ServiceDeleteDone, [
            'client' => $shown,
            'balance' => Messages::balance($ctx->user->balance(), $this->prices->messages()),
        ]);
        $back = ['reply_markup' => InlineKeyboard::make()->row($this->buttons->backToServices(MenuHandler::subscriptionsCallback(1)))->build()];
        $this->owed->tell($ctx, OwedMessage::words($words), static fn(): ?int => $ctx->edit($words, $back), $this->texts->get(BotText::DoneUnsent), $back);
    }

    private function details(Subscription $subscription, ?ClientInfo $client, bool $live, bool $rotates): string
    {
        $limit = $subscription->traffic_limit_bytes;
        $used = $subscription->usedBytes();
        $remaining = $subscription->remainingBytes();

        $text = $this->texts->render(BotText::ServiceDetails, array_intersect_key($this->card->values($subscription), array_flip(['client', 'plan', 'server', 'traffic', 'expires'])) + [
            'status' => $this->status($subscription, $client),
            // With the devices bought on top («کاربر اضافه»): the screen is where the customer sees them.
            'devices' => Messages::devices($subscription->ip_limit),
            'used' => $used > 0 ? Messages::bytes($used) : $this->texts->part(BotText::ServiceUnused),
            'remaining' => $remaining === null
                ? Messages::UNLIMITED
                : Messages::bytes($remaining) . ' (' . Messages::percent($remaining, $limit) . ')',
            'last_online' => $this->lastOnline($client),
            'connection' => $this->connection($client),
        ]);

        // A renewal of it whose period has not begun — or, while there is none, what renewing it early brings.
        $ahead = $this->renewedAhead($subscription);

        return BotTexts::paragraphs(
            $text,
            $this->card->frozen($subscription),
            $this->credentials($subscription),
            $ahead,
            (string) $ahead === '' ? $this->earlyGifts->of($subscription) : '',
            $this->card->periodNote($subscription),
            $this->card->removal($subscription),
            $rotates ? $this->texts->part(BotText::ServiceRotateHint) : '',
            $live ? '' : $this->texts->part(BotText::ServiceStale),
        );
    }

    /** The username and password the customer signs in with, while its server hands them over; empty otherwise. */
    private function credentials(Subscription $subscription): Html|string
    {
        $deliverable = $subscription->deliverable();

        return $deliverable->delivery->credentials() && $subscription->status !== SubscriptionStatus::Deleted
            ? $this->texts->part(BotText::ServiceCredentials, ['credentials' => $this->card->credentials($deliverable->credentials)])
            : '';
    }

    /**
     * That the service is renewed already, its renewed period not begun (CustomerRenewal::replaces(): what a renewal now
     * would replace) — from when that period runs, the end of the one in use (CustomerRenewal::periodInUseEnd(),
     * ServiceRenewedAhead), or after its first period, for one waiting for its first connection (ServiceRenewedAheadWaiting)
     * —, so nobody renews it twice by mistake; empty otherwise, and for one its panel lost.
     */
    private function renewedAhead(Subscription $subscription): Html|string
    {
        if ($subscription->status === SubscriptionStatus::Deleted || $this->renewals->replaces($subscription)->orders === []) {
            return '';
        }
        $starts = CustomerRenewal::periodInUseEnd($subscription);

        // None while its term waits for the first connection.
        return $starts === null
            ? $this->texts->part(BotText::ServiceRenewedAheadWaiting)
            : $this->texts->part(BotText::ServiceRenewedAhead, ['date' => Persian::date($starts)]);
    }

    /**
     * The screen of a service the wallet pays as it is used («پرداخت به ازای مصرف»), as details() is any other's: its meter
     * in place of the quota, the end and the renewal ahead it has none of, and — off for the wallet — the least top-up that
     * switches it on and when the shop deletes it otherwise.
     */
    private function usageDetails(User $customer, Subscription $subscription, ?ClientInfo $client, bool $live, bool $rotates): string
    {
        // Its row read again, as the panel's reading just moved the meter — its plan and customer as the screen has them.
        $meter = Subscription::query()->find($subscription->id) ?? $subscription;
        $meter->setRelation('plan', $subscription->plan)->setRelation('user', $customer);
        $style = $this->prices->messages();
        $price = Meter::priceOf($meter);
        $used = $meter->meteredBytes();
        $state = $this->usageState($meter, $customer);
        $removal = $state === BotText::ServiceStatusUsageOff ? $this->metering->removesAt($meter, $customer) : null;

        $text = $this->texts->render(BotText::ServiceUsageDetails, array_intersect_key($this->card->values($subscription), array_flip(['client', 'plan', 'server'])) + [
            'status' => $this->texts->part($state),
            'unit_price' => $price === null ? $this->texts->part(BotText::ServiceUnknown) : $style->format($price),
            'used' => $used > 0 ? Messages::bytes($used) : $this->texts->part(BotText::ServiceUnused),
            'spent' => $style->format($meter->meter_spent),
            'balance' => Messages::balance($customer->balance(), $style),
            'devices' => Messages::devices($subscription->ip_limit),
            'last_online' => $this->lastOnline($client),
            'connection' => $this->connection($client),
        ]);

        return BotTexts::paragraphs(
            $text,
            $this->card->frozen($subscription),
            $this->credentials($subscription),
            $state === BotText::ServiceStatusUsageOff ? $this->texts->part(BotText::ServiceUsageOffHint, ['need' => $this->card->resumeNeed($meter)]) : '',
            $removal === null ? '' : $this->texts->part(BotText::ServiceUsageRemoval, ['date' => Persian::date($removal, withTime: true)]),
            $rotates ? $this->texts->part(BotText::ServiceRotateHint) : '',
            $live ? '' : $this->texts->part(BotText::ServiceStale),
        );
    }

    /**
     * A metered service's state word, from its row (`$meter`, as just read): gone from its panel first, then where it
     * stands (Meter::stateOf()).
     */
    private function usageState(Subscription $meter, User $customer): BotText
    {
        if ($meter->status === SubscriptionStatus::Deleted) {
            return BotText::ServiceStatusDeleted;
        }

        return match ($this->metering->stateOf($meter, $customer->spendable())) {
            MeterState::Disabled => BotText::ServiceStatusDisabled,
            MeterState::Frozen => BotText::ServiceStatusFrozen,
            MeterState::Running => BotText::ServiceStatusUsageOn,
            MeterState::OffForBalance => BotText::ServiceStatusUsageOff,
            MeterState::Paused, MeterState::PoolOut => BotText::ServiceStatusUsagePaused,
        };
    }

    /** `%last_online%`: when the panel last saw the client connected, that it never did, or that it cannot say. */
    private function lastOnline(?ClientInfo $client): Html|string
    {
        return match (true) {
            $client === null => $this->texts->part(BotText::ServiceUnknown),
            $client->lastOnlineAt === null => $this->texts->part(BotText::ServiceNeverConnected),
            default => Persian::date($client->lastOnlineAt, withTime: true),
        };
    }

    /** `%connection%`: whether the client is connected now, as the panel says; unknown when it cannot say. */
    private function connection(?ClientInfo $client): Html
    {
        return $this->texts->part(match ($client?->online) {
            null => BotText::ServiceUnknown,
            true => BotText::ServiceOnline,
            false => BotText::ServiceOffline,
        });
    }

    /** The service's status word: the row's state first, then the panel's own switch. */
    private function status(Subscription $subscription, ?ClientInfo $client): Html
    {
        return $this->texts->part(match (true) {
            $subscription->status === SubscriptionStatus::Deleted => BotText::ServiceStatusDeleted,
            $subscription->status === SubscriptionStatus::Disabled => BotText::ServiceStatusDisabled,
            $subscription->isFrozen() => BotText::ServiceStatusFrozen,
            $subscription->isExpiredByTraffic() => BotText::ServiceStatusDepleted,
            $subscription->isExpiredByTime(), $subscription->status === SubscriptionStatus::Expired => BotText::ServiceStatusExpired,
            $client !== null && !$client->enabled => BotText::ServiceStatusDisabled,
            default => BotText::ServiceStatusActive,
        });
    }

    /**
     * The screen's buttons (Telegram lays a row out left to right, so a row's first button sits on the left): refresh;
     * renew (none for a free test; one without a plan picks it there) | what it hands over (deliveryButtons(): the link,
     * the configs — both on a row of their own, renew under them); the extras; the «تمدید خودکار» switch while offered —
     * or while it is on, to switch it off —, each button carrying what it sets (autoRenewCallback()); report | change
     * link (when the panel can); «📚 آموزش اتصال» while the menu has «📚 آموزش» and the shop a device customers see
     * (TutorialHandler::offered()) — beside report in change link's place, else on a row of its own under the two —;
     * «انتقال سرویس» while offered; back to the list page the service is on. A service the wallet pays as it is used has
     * none of renew, the extras, the switch or «انتقال سرویس» (usageKeyboard()).
     *
     * @return array<string, mixed>
     */
    private function keyboard(Subscription $subscription, bool $rotates): array
    {
        $id = $subscription->id;
        $report = InlineKeyboard::callback($this->texts->get(BotText::ServiceReport), self::serviceCallback($id, 'report'));
        $tutorial = $this->tutorials->offered() ? [InlineKeyboard::callback($this->texts->get(BotText::ServiceTutorial), TutorialHandler::freshCallback())] : [];
        if ($subscription->isMetered()) {
            return $this->usageKeyboard($subscription, $rotates, $report, $tutorial);
        }
        $autoRenew = $subscription->auto_renew
            ? InlineKeyboard::callback($this->texts->get(BotText::ServiceAutoRenewOn), self::autoRenewCallback($id, false), 'success')
            : InlineKeyboard::callback($this->texts->get(BotText::ServiceAutoRenewOff), self::autoRenewCallback($id, true));
        $renew = $subscription->is_test ? [] : [InlineKeyboard::callback($this->texts->get(BotText::ServiceRenew), self::serviceCallback($id, 'renew'), 'success')];
        $delivery = $this->deliveryButtons($subscription);
        $both = count($delivery) > 1;

        return InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->texts->get(BotText::ServiceRefresh), self::serviceCallback($id, 'refresh'), 'primary'))
            ->row(...$both ? $delivery : [...$delivery, ...$renew])
            ->row(...$both ? $renew : [])
            ->row(...$this->extras->buttons($subscription))
            ->row(...$subscription->auto_renew || $this->autoRenewal->offeredFor($subscription) ? [$autoRenew] : [])
            ->row(...$rotates ? [InlineKeyboard::callback($this->texts->get(BotText::ServiceRotate), self::serviceCallback($id, 'rotate')), $report] : [...$tutorial, $report])
            ->row(...$rotates ? $tutorial : [])
            ->row(...$this->transfer->buttons($subscription))
            ->row($this->buttons->backToServices(MenuHandler::subscriptionsCallbackFor($subscription)))
            ->build();
    }

    /**
     * A metered service's buttons («پرداخت به ازای مصرف»): refresh; what it hands over (deliveryButtons()); «➕ افزایش
     * موجودی», the wallet's top-up, while the shop takes top-ups (Bot::sells()) and the wallet is what keeps it running or
     * switches it on (Meter::stateOf(): Running, OffForBalance, or Frozen with the wallet empty — never while paused, nor
     * switched off by support);
     * report | change link, «📚 آموزش اتصال», as keyboard() lays them out; «🗑️ حذف سرویس»; back to the list page the
     * service is on.
     *
     * @param array<string, mixed> $report
     * @param list<array<string, mixed>> $tutorial
     * @return array<string, mixed>
     */
    private function usageKeyboard(Subscription $subscription, bool $rotates, array $report, array $tutorial): array
    {
        $id = $subscription->id;

        return InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->texts->get(BotText::ServiceRefresh), self::serviceCallback($id, 'refresh'), 'primary'))
            ->row(...$this->deliveryButtons($subscription))
            ->row(...$this->topsUp($subscription) ? [$this->buttons->topUp()] : [])
            ->row(...$rotates ? [InlineKeyboard::callback($this->texts->get(BotText::ServiceRotate), self::serviceCallback($id, 'rotate')), $report] : [...$tutorial, $report])
            ->row(...$rotates ? $tutorial : [])
            ->row(InlineKeyboard::callback($this->texts->get(BotText::ServiceDelete), self::serviceCallback($id, self::DELETE)))
            ->row($this->buttons->backToServices(MenuHandler::subscriptionsCallbackFor($subscription)))
            ->build();
    }

    /** Whether a metered service's screen offers «➕ افزایش موجودی» (usageKeyboard()). */
    private function topsUp(Subscription $subscription): bool
    {
        return CurrentBot::get()->sells() && match ($this->metering->stateOf($subscription, $subscription->user->spendable())) {
            MeterState::Running, MeterState::OffForBalance => true,
            MeterState::Frozen => $this->card->offForWallet($subscription),
            default => false,
        };
    }

    /**
     * What the service hands over, as its server delivers it (Subscription::deliverable()): «لینک اشتراک» while it has a
     * link, «📄 کانفیگ‌ها» while the customer can open its configs (ServiceConfigs::offered()) — none kept yet included:
     * the button reads them. On the screen, and under a new link Telegram would not take.
     *
     * @return list<array<string, mixed>>
     */
    private function deliveryButtons(Subscription $subscription): array
    {
        $deliverable = $subscription->deliverable();
        $buttons = [];
        if ($deliverable->link !== null) {
            $buttons[] = InlineKeyboard::callback($this->texts->get(BotText::ServiceLink), self::serviceCallback($subscription->id, 'link'), 'primary');
        }
        if ($this->configs->offered($subscription)) {
            $buttons[] = InlineKeyboard::callback($this->texts->get(BotText::ServiceConfigsButton), self::serviceCallback($subscription->id, self::CONFIGS), 'primary');
        }

        return $buttons;
    }

    /** What tells a config from another in its button: the first 8 hex of its sha1. */
    private static function fingerprint(string $config): string
    {
        return substr(sha1($config), 0, 8);
    }

    /** @return array{reply_markup: array<string, mixed>} «بازگشت» to the service's screen. */
    private function backToService(Subscription $subscription): array
    {
        return ['reply_markup' => $this->buttons->backOnly(self::serviceCallback($subscription->id))];
    }
}
