<?php

declare(strict_types=1);

namespace App\Modules\Store\Services;

use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Metering\Services\UsageWarnings;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\PanelFailedException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Rewards\Services\EarlyRenewals;
use App\Modules\Store\Exceptions\ConfigsUnavailableException;
use App\Modules\Store\Exceptions\QrCardUnavailableException;
use App\Modules\Store\Presenters\SubscriptionPresenter;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\AutoRenewUnavailableException;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\ServiceClaimRefusedException;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RenewalSettings;
use App\Modules\Subscriptions\Services\ServiceClaims;
use App\Modules\Subscriptions\Services\ServiceCleanup;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Qr\QrCard;
use App\Modules\Users\Models\User;
use App\Support\Input;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * A customer's own services on the website (another's is a 404), and what they do with one, through the same services and
 * rules as the bot's service screen: read it from its panel now, switch «تمدید خودکار», name it, get a new link, its QR
 * card or its configs one by one, delete one the wallet pays as it is used; and a service added by its link
 * (ServiceClaims). What each may do is judged for a whole page at once, never a query per service. What asks a panel is
 * rate-limited per customer — reads, new links, links sent (ServiceClaims::TRIES) —, and so are the QR cards drawn. A
 * panel's preview of the mini app spends none of the customer's: it asks no panel, and draws its cards in a window of its
 * own.
 */
final class CustomerSubscriptions
{
    /** What a service shows of its own, and its customer (whose renewal prices AutoRenewal judges), loaded with it. */
    private const RELATIONS = ['plan', 'server', 'user'];

    /**
     * The list's `status` that is none: the services a customer has now — running, or frozen with their server
     * (Subscription::inForce()).
     */
    private const CURRENT = 'current';

    /** The refusal of a new link the panel did not give, followed by what happened in a word. */
    public const NOT_ROTATED = 'لینک این سرویس عوض نشد: ';

    /** What is said when the panel gave no answer, and nobody can say whether it changed the link. */
    public const MAYBE_ROTATED = 'سرور جواب نداد و شاید لینک، کانفیگ‌ها یا رمز سرویس عوض شده باشد. چند دقیقه دیگر صفحه سرویس را باز کنید؛ اطلاعات درست آنجا نشان داده می‌شود. اگر باز هم وصل نشدید، به پشتیبانی پیام بدهید.';

    /**
     * Services a customer reads from their panels (refresh() — a few panel requests each —, and configs opened: configs())
     * in REFRESH_WINDOW seconds.
     */
    public const REFRESHES = 10;
    public const REFRESH_WINDOW = 60;
    private const REFRESHED_OFTEN = 'اطلاعات سرویس را زیاد به‌روز کرده‌اید';
    /** The same window refusing configs(): its words, as the refreshes count with them. */
    private const CONFIGS_OFTEN = 'کانفیگ‌ها و اطلاعات سرویس را زیاد از سرور خوانده‌اید';

    /** New links (rotateLink()) a customer asks for in ROTATE_WINDOW seconds. */
    public const ROTATIONS = 5;
    public const ROTATE_WINDOW = 3600;

    /** QR cards (qrCard() — a picture drawn anew each time) a customer asks for in QR_WINDOW seconds. */
    public const QR_CARDS = 30;
    public const QR_WINDOW = 60;

    /** The longest text a link is sent in (claim()): a subscription link or a config, and a few words around it. */
    public const LINK_MAX = 2000;
    public const LINK_TOO_LONG = 'این متن برای یک لینک سرویس بیش از حد بلند است؛ فقط لینک را بفرستید.';

    /** The longest name a customer gives a service of theirs («نام دلخواه»), in characters: its column's room. */
    public const LABEL_MAX = 32;

    public const NOTHING_TO_CHANGE = 'چیزی برای تغییر فرستاده نشد؛ تمدید خودکار یا نام دلخواه سرویس را بفرستید.';
    public const LABEL_NOT_TEXT = 'نام دلخواه را به صورت متن بفرستید.';
    public const LABEL_CONTROL = 'نام دلخواه باید یک خط متن باشد، بدون کاراکترهای کنترلی.';

    /** The refusal of configs() for a service whose configs are not offered (ServiceConfigs::offered()). */
    public const NO_CONFIGS = 'الان نمی‌شود کانفیگ‌های این سرویس را جدا گرفت.';

    /**
     * What a name may not hold: a control character (a line break or a tab among them), a line or paragraph separator, and
     * the marks that turn the direction of the text after them — never the zero-width non-joiner Persian is written with.
     */
    private const LABEL_REFUSED = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly ServiceClaims $claims,
        private readonly AutoRenewal $autoRenewal,
        private readonly CustomerRenewal $renewal,
        private readonly CustomerExtras $extras,
        private readonly RenewalSettings $renewalSettings,
        private readonly ServiceCleanup $cleanup,
        private readonly ServiceConfigs $configs,
        private readonly SubscriptionActions $actions,
        private readonly MeteringSettings $metering,
        private readonly Meter $meter,
        private readonly UsageWarnings $warnings,
        private readonly EarlyRenewals $early,
        private readonly QrCard $qr,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * A page of the customer's services, newest first, narrowed to a `status` when the query names one, or to those they
     * have now (CURRENT).
     */
    public function page(User $customer, PageRequest $request): Page
    {
        $query = self::of($customer)->latest('id');
        $status = $request->enum('status', SubscriptionStatus::class);
        if ($status !== null) {
            $query->where('status', $status->value);
        } elseif ($request->text('status') === self::CURRENT) {
            Subscription::inForce($query);
        }

        return Page::fetchTogether($query->with(self::RELATIONS), $request, $this->presentAll(...));
    }

    /**
     * One of the customer's services; another's is a 404.
     *
     * @throws ModelNotFoundException 404
     */
    public function find(User $customer, int $id): Subscription
    {
        return self::of($customer)->with(self::RELATIONS)->findOrFail($id);
    }

    /**
     * «افزودن سرویس با لینک»: the service the links in `link` are for added to the customer's account, as the bot adds
     * it (ServiceClaims::claim()); read again as find() reads one.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `link`: longer than LINK_MAX
     * @throws ServiceClaimRefusedException 422 / 409 / 502 on `link`
     * @throws TooManyAttemptsException 429
     */
    public function claim(User $customer, array $input): Subscription
    {
        $text = Input::text($input, 'link');
        if (mb_strlen($text) > self::LINK_MAX) {
            throw ValidationException::on('link', self::LINK_TOO_LONG);
        }

        return $this->find($customer, $this->claims->claim($customer, $text)->id);
    }

    /**
     * The service as the website shows it; `$client` is what its panel was just asked (refresh()).
     *
     * @return array<string, mixed>
     */
    public function present(Subscription $subscription, ?ClientInfo $client = null): array
    {
        return $this->presentAll(new Collection([$subscription]), $client === null ? [] : [$subscription->id => $client])[0];
    }

    /**
     * Read the service from its panel now, with whether it is connected (ProvisioningService::look()). The row is updated;
     * null when the panel no longer has the client (the row is then marked deleted).
     *
     * @throws ServiceNotReadException 502 when the panel could not be read (out of reach, or backing off after a failure)
     * @throws TooManyAttemptsException 429 its customer read REFRESHES in the window
     */
    public function refresh(Subscription $subscription): ?ClientInfo
    {
        $this->limiter->enforce(self::reads($subscription), self::REFRESHED_OFTEN);

        return $this->provisioning->look($subscription);
    }

    /**
     * The service's configs the customer opens, each with its own QR card (qrCard()), and whether they are the ones inside
     * its link: those its server hands over as kept, or the ones inside its link read from its panel now
     * (ServiceConfigs::opened()) — the ones kept for a panel's preview of the mini app (`$preview`), which writes nothing,
     * asks no panel and so spends none of the customer's reads. Counted with the customer's refreshes. What they are is
     * said as the row stands after the read: a move or a stop finished meanwhile changes it (one that offers them no more
     * is refused as one that never did).
     *
     * @return array{configs: non-empty-list<string>, inside_link: bool}
     * @throws ModelNotFoundException 404: gone from its panel
     * @throws ValidationException 422 on `status`: its configs are not offered
     * @throws TooManyAttemptsException 429 its customer read REFRESHES in the window
     * @throws ConfigsUnavailableException 503: none to be had now
     */
    public function configs(Subscription $subscription, bool $preview = false): array
    {
        $this->assertConfigsOffered($subscription);
        if (!$preview) {
            $this->limiter->enforce(self::reads($subscription), self::CONFIGS_OFTEN);
        }
        $configs = $preview ? $this->configs->kept($subscription) : $this->configs->opened($subscription);
        if ($configs === null) {
            $this->assertConfigsOffered($subscription);

            throw new ConfigsUnavailableException();
        }

        return ['configs' => $configs, 'inside_link' => $this->configs->insideLink($subscription)];
    }

    /**
     * Change what the customer sends of the service, one of the two at least, both judged before either is changed: its
     * «تمدید خودکار» — on while it is offered, off always (AutoRenewal::set()) —, and `label`, their own name for it
     * — trimmed, LABEL_MAX characters at most, cleared when blank or null.
     *
     * @param array<string, mixed> $input {auto_renew?, label?}
     * @throws ValidationException 422: neither sent; on `auto_renew`: no switch; on `label`: no text, too long, or a
     *                             control character in it
     * @throws AutoRenewUnavailableException 422 on `auto_renew`
     * @throws ModelNotFoundException 404: handed to another customer meanwhile
     */
    public function update(Subscription $subscription, array $input): void
    {
        $switches = array_key_exists('auto_renew', $input);
        $names = array_key_exists('label', $input);
        if (!$switches && !$names) {
            throw new ValidationException([], self::NOTHING_TO_CHANGE);
        }
        $autoRenew = $switches ? Input::switch($input, 'auto_renew') : null;
        $label = $names ? self::label($input) : null;

        if ($autoRenew !== null) {
            $this->autoRenewal->set($subscription, $autoRenew);
        }
        if ($names) {
            // Written while the service is still theirs: one handed on meanwhile keeps its new owner's name.
            if ($subscription->newModelQuery()->whereKey($subscription->id)->where('user_id', $subscription->user_id)->update(['label' => $label]) !== 1) {
                throw (new ModelNotFoundException())->setModel(Subscription::class, [$subscription->id]);
            }
            $subscription->forceFill(['label' => $label])->syncOriginalAttribute('label');
        }
    }

    /**
     * The service's QR card, as the bot sends it with a delivery (QrCard::render()): its link as a code on the shop's
     * background, a JPEG, while its server hands the link (Subscription::deliverable()) — or, asked for `$config` (the
     * `config` query parameter as sent: a config's 0-based index among those the customer opened, as last kept:
     * ServiceConfigs::kept()), that config's; of one that is a file (ConfigFile), its text's. A panel's preview of the
     * mini app (`$preview`) draws in a window of its own, the customer's left as it was.
     *
     * @throws ModelNotFoundException 404: gone from its panel; the link's card of one handed no link
     * @throws TooManyAttemptsException 429 its customer asked for QR_CARDS in the window
     * @throws QrCardUnavailableException 503: the server cannot draw it — a config too long for a code —; a config's card
     *                                    also when no config is at that index now (or the index is no whole number),
     *                                    said under `config`
     */
    public function qrCard(Subscription $subscription, mixed $config = null, bool $preview = false): string
    {
        $link = $subscription->deliverable()->link;
        $ofLink = $config === null || $config === '';
        if ($subscription->status === SubscriptionStatus::Deleted || ($ofLink && $link === null)) {
            throw (new ModelNotFoundException())->setModel(Subscription::class, [$subscription->id]);
        }
        // Every card asked counts, a config the service has not among them: the window bounds what is drawn and probed.
        $this->limiter->enforce([[($preview ? 'subscriptions|qr-preview|' : 'subscriptions|qr|') . $subscription->user_id, self::QR_CARDS, self::QR_WINDOW]], 'تصویر QR سرویس را زیاد خواسته‌اید');
        if ($ofLink && $link !== null) {
            return $this->qr->render($link) ?? throw new QrCardUnavailableException();
        }
        $index = Input::integerOf($config);
        $chosen = $index === null ? null : ($this->configs->kept($subscription) ?? [])[$index] ?? null;
        if ($chosen === null) {
            throw QrCardUnavailableException::configGone();
        }

        $file = ConfigFile::read($chosen);
        $card = match (true) {
            $file !== null => $this->qr->renderFile($file->text),
            // A file's line that holds no whole file: nothing to draw.
            ConfigFile::is($chosen) => null,
            default => $this->qr->render($chosen),
        };

        return $card ?? throw (ConfigFile::is($chosen) ? QrCardUnavailableException::file() : QrCardUnavailableException::config());
    }

    /**
     * «تغییر لینک»: a new link, every device on the old one dropped (ProvisioningService::rotateLink()). The bot says
     * nothing — the customer did it here. A panel failure is a 502 with its summary, never the owner's diagnosis; so is a
     * link nobody can say of whether the panel changed it, saying that (MAYBE_ROTATED).
     *
     * @throws ValidationException 422 on `status`: it does not run, or its panel cannot give it a new link
     * @throws PanelFailedException 502
     * @throws ServiceBusyException 409 another change of it under way
     * @throws TooManyAttemptsException 429 its customer asked for ROTATIONS in the window
     */
    public function rotateLink(Subscription $subscription): void
    {
        $this->limiter->enforce([['subscriptions|rotate|' . $subscription->user_id, self::ROTATIONS, self::ROTATE_WINDOW]], 'لینک سرویس را زیاد عوض کرده‌اید');
        try {
            $this->provisioning->rotateLink($subscription);
        } catch (ProviderException $e) {
            $this->logger->warning('Could not rotate the link of subscription {id} on {server} for its website: {message}', ['id' => $subscription->id, 'server' => $subscription->server->name, 'message' => $e->getMessage()]);

            throw new PanelFailedException($e instanceof ChangeUnsureException ? self::MAYBE_ROTATED : self::NOT_ROTATED . ProviderErrorPresenter::summary($e), $e);
        }
    }

    /**
     * «🗑 حذف سرویس»: the customer deletes the service — only one the wallet pays as it is used — as the bot does it
     * (SubscriptionActions::deleteOwn()).
     *
     * @throws ValidationException 422 on `status`: not one the wallet pays as used, an order of it not finished with, or
     *                             its panel did not answer the read of its last usage: it stays, metered still
     * @throws PanelFailedException 502 its panel failed the delete itself
     * @throws ServiceBusyException 409 another change of it under way
     * @throws TooManyAttemptsException 429 its customer deleted SubscriptionActions::CUSTOMER_DELETES in the window
     * @throws ModelNotFoundException 404: gone, or handed on meanwhile
     */
    public function delete(Subscription $subscription): void
    {
        $this->actions->deleteOwn($subscription, $subscription->user);
    }

    /**
     * Services as the website shows them: what each may do is judged for them all at once (the wallet, an agent's
     * traffic, the extras' prices, what a renewal of each replaces — the renewals ahead, CustomerRenewal::replacesFor() —,
     * whether one may change plan on renewal: CustomerRenewal::planChanges(); a metered one's meter and whether it may be
     * deleted: meters()), and when each goes by the shop's rules, with what renewing it early brings (EarlyRenewals::
     * among()), each read once; `$clients` is what their panels were just asked, by id.
     *
     * @param Collection<int, Subscription> $subscriptions Read with RELATIONS
     * @param array<int, ClientInfo> $clients
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $subscriptions, array $clients = []): array
    {
        $offered = $this->autoRenewal->offeredForAll($subscriptions);
        $days = $this->renewalSettings->autoRenewDays();
        $replaces = $this->renewal->replacesFor($subscriptions);
        // What each renewal would give back to an agent's pool, worked out once where a plan needs it, for both asks.
        $freed = [];
        $plans = $this->renewal->plansFor($subscriptions, $replaces, $freed);
        $pickable = $this->renewal->pickable($subscriptions);
        $extras = $this->extras->offersFor($subscriptions);
        $changes = $this->renewal->planChanges($subscriptions, $replaces, $freed);
        [$meters, $removals, $deletable] = $this->meters($subscriptions);
        $early = $this->early->among($subscriptions, $replaces, $plans);

        return array_values($subscriptions->map(fn(Subscription $subscription): array => SubscriptionPresenter::present(
            $subscription,
            autoRenewOffered: $offered[$subscription->id],
            autoRenewDays: $days,
            renewable: $plans[$subscription->id] !== null,
            picksPlan: $pickable[$subscription->id],
            planChange: $changes[$subscription->id],
            ahead: $replaces[$subscription->id],
            renewalWindow: $this->renewal->window($subscription, $replaces[$subscription->id]),
            extras: $extras[$subscription->id],
            linkRotation: $this->provisioning->rotatable($subscription),
            configsOffered: $this->configs->offered($subscription),
            configsInsideLink: $this->configs->insideLink($subscription),
            removesAt: ServiceCleanup::sooner($this->cleanup->removesAt($subscription), $removals[$subscription->id] ?? null),
            client: $clients[$subscription->id] ?? null,
            meter: $meters[$subscription->id] ?? null,
            deletable: isset($deletable[$subscription->id]),
            early: $early[$subscription->id],
        ))->all());
    }

    /**
     * The metered services' meters (SubscriptionPresenter::meter()), by id, with when the shop removes each by itself
     * (MeteringSettings::removesAt()) and those of them their customer may delete now (no order of it open:
     * SubscriptionActions::deleteOwn() asks it again). A page of them costs the queries one does: their last charges in
     * money (never an agent's traffic drawn alone, none of their customer's), their open orders, their customers — each
     * wallet's balance with it (User::balanceColumn()) — and what all their services owe (Meter::walletsLeft()), read for
     * all at once.
     *
     * @param Collection<int, Subscription> $subscriptions Read with RELATIONS
     * @return array{array<int, array<string, mixed>>, array<int, Carbon|null>, array<int, true>}
     */
    private function meters(Collection $subscriptions): array
    {
        $metered = $subscriptions->filter(static fn(Subscription $subscription): bool => $subscription->isMetered());
        if ($metered->isEmpty()) {
            return [[], [], []];
        }
        $ids = $metered->modelKeys();
        $open = array_fill_keys(array_map('intval', Order::query()->whereIn('subscription_id', $ids)->whereIn('status', Order::OPEN)->distinct()->pluck('subscription_id')->all()), true);
        $last = UsageCharge::query()
            ->whereIn('id', UsageCharge::query()->selectRaw('MAX(id)')->whereIn('subscription_id', $ids)->where('amount', '>', 0)->groupBy('subscription_id'))
            ->get()
            ->keyBy('subscription_id');
        $customers = User::query()->whereKey($metered->pluck('user_id')->unique()->all())->select('users.*')->addSelect(User::balanceColumn())->get()->keyBy('id');
        $wallets = Meter::walletsLeft($customers);
        $meters = [];
        $removals = [];
        $deletable = [];
        foreach ($metered as $subscription) {
            $customer = $customers->get($subscription->user_id) ?? $subscription->user;
            $subscription->setRelation('user', $customer);
            $left = $wallets[$customer->id] ?? Meter::walletLeft($customer);
            $meters[$subscription->id] = SubscriptionPresenter::meter(
                $subscription,
                state: Meter::stateOf($subscription, $left, $this->metering->stopBalance(), $this->metering->leastCharge()),
                room: $this->warnings->room($left),
                last: $last->get($subscription->id),
                low: $this->warnings->isLow($subscription, $left),
                resume: $this->meter->resumeNeed($subscription, $left),
            );
            $removals[$subscription->id] = $this->metering->removesAt($subscription, $customer, $left);
            if (!isset($open[$subscription->id])) {
                $deletable[$subscription->id] = true;
            }
        }

        return [$meters, $removals, $deletable];
    }

    /**
     * The `label` sent: null to clear it (null, blank, or nothing a reader would see).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `label`
     */
    private static function label(array $input): ?string
    {
        if ($input['label'] === null) {
            return null;
        }
        if (!is_string($input['label'])) {
            throw ValidationException::on('label', self::LABEL_NOT_TEXT);
        }

        $label = Input::text($input, 'label');
        if (preg_match(self::LABEL_REFUSED, $label) === 1) {
            throw ValidationException::on('label', self::LABEL_CONTROL);
        }
        if (mb_strlen($label) > self::LABEL_MAX) {
            throw ValidationException::on('label', Validation::tooLong('نام دلخواه', self::LABEL_MAX));
        }

        return Text::blank($label) ? null : $label;
    }

    /**
     * That the service offers its configs to open (ServiceConfigs::offered()), as it stands.
     *
     * @throws ModelNotFoundException 404: gone from its panel
     * @throws ValidationException 422 on `status`: its configs are not offered
     */
    private function assertConfigsOffered(Subscription $subscription): void
    {
        if ($subscription->status === SubscriptionStatus::Deleted) {
            throw (new ModelNotFoundException())->setModel(Subscription::class, [$subscription->id]);
        }
        if (!$this->configs->offered($subscription)) {
            throw ValidationException::on('status', self::NO_CONFIGS);
        }
    }

    /**
     * The window of the service's customer's panel reads: refresh() and configs() count in it.
     *
     * @return non-empty-list<array{string, int, int}>
     */
    private static function reads(Subscription $subscription): array
    {
        return [['subscriptions|refresh|' . $subscription->user_id, self::REFRESHES, self::REFRESH_WINDOW]];
    }

    /** @return Builder<Subscription> The customer's services, in the current shop. */
    private static function of(User $customer): Builder
    {
        return Subscription::query()->where('user_id', $customer->id);
    }
}
