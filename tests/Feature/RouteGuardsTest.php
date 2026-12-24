<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\HttpKernel;
use App\Core\Http\Middleware\InstalledMiddleware;
use App\Core\Http\Urls;
use App\Modules\Accounts\Enums\SignInMethod;
use App\Modules\Accounts\Http\CustomerAuthMiddleware;
use App\Modules\Accounts\Http\RecentSignInMiddleware;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Auth\PanelAuthMiddleware;
use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Store\Contracts\Door;
use App\Modules\Store\Http\StaffMiddleware;
use App\Modules\Store\Http\StoreMiddleware;
use App\Modules\Store\Models\Website;
use App\Modules\Telegram\Admin\Door\BotAdminDoor;
use App\Modules\Telegram\Broadcasts\Audience;
use App\Modules\Telegram\Broadcasts\BroadcastMode;
use App\Modules\Telegram\Broadcasts\BroadcastService;
use App\Modules\Telegram\Emoji\CustomEmojis;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Users\Models\User;
use Psr\Http\Message\ResponseInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;
use Tests\Support\RowKinds;

/**
 * Every route behind the guards its group gives it — walked over the router itself, so a route added later is held to
 * them too: a panel's API needs that panel's session (the owner's and an agent's are apart) and nothing else opens one,
 * a change needs the CSRF header, a fresh shop answers nothing but its installer and what tells a panel to open it, and
 * an installed shop has no installer. A row of one shop is no other's: a route of the shop's screens that names a row
 * finds it only in its own shop, whoever asks from another. The Store API answers only under the key of a website or a
 * mini app that is on, a customer's own only to their bearer token — no panel's session, no CSRF header —, and what
 * changes how their account is signed in to only to a token whose sign-in is recent. The router decides what a request is, so an
 * address spelled another way — encoded, under a sub-folder — is the same route behind the same guards.
 */
final class RouteGuardsTest extends HttpTestCase
{
    use GiftRows;
    use RowKinds;

    private const STATE_CHANGING = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * The routes behind no group of the walks below — neither a panel's, the installer's, the Store API's nor the bot's
     * management —: what anyone may ask, and what machines call, each checking its caller by itself.
     */
    private const OPEN = [
        '/',
        '/health',
        '/api/app',
        Urls::TELEGRAM_WEBHOOK,
        Urls::AGENT_WEBHOOK,
        Urls::CRON,
        Urls::PAYMENT_CALLBACK,
        Urls::PAYMENT_WEBHOOK,
        Urls::DEPOSIT_WEBHOOK,
        Urls::RIKHTAM_WEBHOOK,
    ];

    /** What a walk asks every route with: a field no operation takes — the guards answer before anything reads a body. */
    private const STRAY_BODY = ['stray' => true];

    /** What each panel answers without a session of its own: the ways in — the owner's sign-in and its recovery, an agent's link. */
    private const WAYS_IN = [
        '/api/admin' => ['/api/admin/auth/login', '/api/admin/auth/recovery/key', '/api/admin/auth/recovery'],
        '/api/agent' => ['/api/agent/auth/link'],
    ];

    /**
     * What the row walk asks with: the stray field — no request of its is held to the API description —, and a switch a
     * route reads before it looks for its row (a plan's, a category's) on: the walk is about the row, which the request
     * names (a refused switch would say nothing of it either).
     */
    private const ROW_BODY = self::STRAY_BODY + ['is_active' => true];

    /** The websites' API, under a store key. */
    private const STORE = '/api/store/v1';

    /**
     * What a website or the mini app answers its visitor before they sign in, under its base address: the shop, what it
     * sells (read as a customer's own when their token comes with it) and on sale now, its guide and the guide's files, its reviews — one
     * written too (a customer's own when their token comes with it) —, the ways in, and the mini app's logo.
     */
    private const STORE_PUBLIC = [
        '',
        '/plans',
        '/plans/1',
        '/status',
        '/sales',
        '/tutorial',
        '/tutorial/media/1',
        '/custom-services',
        '/reviews',
        '/auth/mini-app',
        '/app/logo',
        '/auth/nonce',
        '/auth/telegram/authorize',
        '/auth/telegram',
        '/auth/google',
        '/auth/register',
        '/auth/register/verify',
        '/auth/login',
        '/auth/login/2fa',
        '/auth/password/forgot',
        '/auth/password/reset',
        '/auth/phone',
        '/auth/phone/verify',
        '/captcha/challenge',
        '/captcha/verify',
    ];

    /**
     * What a signed-in customer has only on a website (`x-door: website`): under the mini app's key, no route at all
     * (MiniAppDoorTest walks every door's).
     */
    private const STORE_WEBSITE_ONLY = ['POST /me/telegram/authorize', 'POST /me/reauthenticate/phone', 'POST /me/identities/telegram', 'POST /me/identities/google', 'POST /me/identities/phone', 'POST /me/identities/phone/verify'];

    /**
     * What a signed-in customer has only in the mini app (`x-door: mini_app`) — the secret it keeps behind the device's
     * fingerprint or face —: under a website's key, no route at all.
     */
    private const STORE_MINI_APP_ONLY = ['PUT /me/biometric', 'DELETE /me/biometric'];

    /**
     * What changes how a customer's account is signed in to — a fingerprint secret set in the mini app among it —, a
     * service or money handed away, and a service its customer deletes: a recent sign-in's alone
     * (Accounts\Http\RecentSignInMiddleware).
     */
    private const STORE_CREDENTIALS = [
        'PUT /me/password',
        'PUT /me/biometric',
        'POST /me/2fa/setup',
        'POST /me/2fa/enable',
        'POST /me/2fa/disable',
        'POST /me/identities/telegram',
        'POST /me/identities/google',
        'POST /me/identities/email',
        'POST /me/identities/email/verify',
        'POST /me/identities/phone',
        'POST /me/identities/phone/verify',
        'DELETE /me/identities/telegram',
        'POST /me/merge',
        'POST /wallet/transfer',
        'POST /subscriptions/1/transfer',
        'POST /subscriptions/1/delete',
    ];

    /** The walks go by a route's address: one registered under none of theirs would be guarded by nothing, and seen by none. */
    public function testEveryRouteIsBehindADoorTheseTestsWalkOrNamedAsOpen(): void
    {
        $walked = ['/api/admin/', '/api/agent/', '/api/install/', '/api/install', Urls::STORE, BotAdminDoor::PATH . '/'];
        $open = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            $pattern = $route->getPattern();
            if (array_filter($walked, static fn(string $door): bool => str_ends_with($door, '/') ? str_starts_with($pattern, $door) : $pattern === $door || str_starts_with($pattern, $door . '/')) === []) {
                $open[] = $pattern;
            }
        }

        self::assertEqualsCanonicalizing(self::OPEN, $open, 'a route of no door: move it behind one, or name it here');
    }

    public function testAPanelsApiNeedsThatPanelsSession(): void
    {
        foreach (self::WAYS_IN as $panel => $waysIn) {
            foreach ($this->routes($panel) as [$method, $path]) {
                if (in_array($path, $waysIn, true)) {
                    continue;
                }
                $response = $this->ask($method, $path);

                self::assertSame(401, $response->getStatusCode(), "{$method} {$path}");
                self::assertSame(PanelAuthMiddleware::SIGNED_OUT, $this->decode($response)['message'], "{$method} {$path}");
            }
        }
    }

    public function testOnePanelsSessionOpensNothingOfTheOthers(): void
    {
        $this->loginAsAdmin();
        foreach ($this->routes('/api/agent') as [$method, $path]) {
            if (!in_array($path, self::WAYS_IN['/api/agent'], true)) {
                self::assertSame(401, $this->ask($method, $path)->getStatusCode(), "the owner's session on {$method} {$path}");
            }
        }

        $_SESSION = [];
        $this->loginAsAgent($this->agentBot());
        foreach ($this->routes('/api/admin') as [$method, $path]) {
            if (!in_array($path, self::WAYS_IN['/api/admin'], true)) {
                self::assertSame(401, $this->ask($method, $path)->getStatusCode(), "an agent's session on {$method} {$path}");
            }
        }
    }

    /**
     * Every route of the shop's screens that names a row, called with the main bot's row of its kind: a 404 under an
     * agent's session (their bot's shop) and under the owner naming the agent's shop — whatever it would have done —,
     * while the owner in the main bot's shop reads every one of them.
     */
    public function testOneShopsRowIsNoOtherShops(): void
    {
        $rows = $this->mainShopRows();
        $routes = $this->rowRoutes($rows);
        $bot = $this->agentBot();

        $this->loginAsAgent($bot);
        foreach ($routes as [$method, $path]) {
            self::assertSame(404, $this->unchecked()->json($method, '/api/agent' . $path, self::ROW_BODY)->getStatusCode(), "an agent's session on {$method} {$path}");
        }

        $_SESSION = [];
        $this->loginAsAdmin();
        $this->openShop($bot);
        foreach ($routes as [$method, $path]) {
            self::assertSame(404, $this->unchecked()->json($method, '/api/admin' . $path, self::ROW_BODY)->getStatusCode(), "the owner in the agent's shop on {$method} {$path}");
        }

        // The rows are what their routes name: in their own shop, the reads find them.
        $this->openShop(CurrentBot::main());
        foreach ($routes as [$method, $path]) {
            // A file, or a look-up that needs what it looks up (a transfer's recipient, an order's plan), is no row read as it is.
            if ($method === 'GET' && !str_ends_with($path, '/receipt') && !str_ends_with($path, '/attachment') && !str_ends_with($path, '/transfer') && !str_ends_with($path, '/orders/gifts') && !str_ends_with($path, '/file')) {
                self::assertSame(200, $this->get('/api/admin' . $path)->getStatusCode(), "the owner in the main shop on GET {$path}");
            } elseif ($method !== 'GET') {
                // …and the changes too: whatever each makes of this body, it is no 404 there. What it wrote is taken back.
                $this->db()->beginTransaction();
                $status = $this->unchecked()->json($method, '/api/admin' . $path, self::ROW_BODY)->getStatusCode();
                $this->db()->rollBack();
                self::assertNotContains($status, [404, 500], "the owner in the main shop on {$method} {$path}");
            }
        }

        // The agent's shop's admins on its website, granted everything: the main bot's rows are not there either.
        $_SESSION = [];
        $website = CurrentBot::run($bot, fn(): Website => $this->website(['staff_grants' => array_map(static fn(StaffGrant $grant): string => $grant->value, StaffGrant::cases())]));
        $this->loginAsStaff($website, CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 7002])));
        $staffRoutes = $this->rowRoutes($rows, Urls::STORE . '/admin');
        self::assertGreaterThan(30, count($staffRoutes));
        foreach ($staffRoutes as [$method, $path]) {
            self::assertSame(404, $this->unchecked()->json($method, $this->storeApi($website, '/admin' . $path), self::ROW_BODY)->getStatusCode(), "the agent's shop's admin on {$method} {$path}");
        }
    }

    public function testOnlyThePanelsApiOpensASession(): void
    {
        foreach ($this->routes('') as [$method, $path]) {
            if (str_starts_with($path, '/api/admin/') || str_starts_with($path, '/api/agent/')) {
                continue;
            }
            $_SESSION = [];
            $this->ask($method, $path);

            self::assertSame([], $_SESSION, "{$method} {$path} is stateless");
        }

        $this->get('/api/agent/auth/me');
        self::assertNotSame([], $_SESSION, 'a panel\'s API opens one');
    }

    public function testAChangeWithoutTheCsrfHeaderIsRefused(): void
    {
        $this->loginAsAdmin();
        $this->installed(true);

        foreach (['/api/admin', '/api/agent'] as $panel) {
            foreach ($this->routes($panel) as [$method, $path]) {
                if (in_array($method, self::STATE_CHANGING, true)) {
                    self::assertSame(403, $this->ask($method, $path, csrfHeader: false)->getStatusCode(), "{$method} {$path}");
                }
            }
        }

        $this->installed(false);
        foreach ($this->routes('/api/install') as [$method, $path]) {
            if (in_array($method, self::STATE_CHANGING, true)) {
                self::assertSame(403, $this->ask($method, $path, csrfHeader: false)->getStatusCode(), "{$method} {$path}");
            }
        }
    }

    public function testAFreshShopAnswersOnlyItsInstallerAndWhatOpensIt(): void
    {
        $this->installed(false);

        foreach ($this->routes('') as [$method, $path]) {
            if (in_array($path, ['/', '/health', '/api/app'], true) || str_starts_with($path, '/api/install')) {
                continue;
            }
            $response = $this->ask($method, $path);
            if (str_starts_with($path, BotAdminDoor::PATH . '/')) {
                // The bot's management door is no door from outside, installed or not.
                self::assertSame(404, $response->getStatusCode(), "{$method} {$path}");

                continue;
            }

            self::assertSame(503, $response->getStatusCode(), "{$method} {$path}");
            self::assertSame(InstalledMiddleware::NOT_INSTALLED, $this->decode($response)['message'], "{$method} {$path}");
        }
    }

    public function testAnInstalledShopHasNoInstaller(): void
    {
        foreach ($this->routes('/api/install') as [$method, $path]) {
            $response = $this->ask($method, $path);

            self::assertSame(404, $response->getStatusCode(), "{$method} {$path}");
            self::assertSame(InstalledMiddleware::INSTALLER_GONE, $this->decode($response)['message'], "{$method} {$path}");
        }
    }

    public function testTheStoreApiAnswersOnlyUnderTheKeyOfAWebsiteOrAMiniAppThatIsOn(): void
    {
        $off = $this->website(['enabled' => false]);
        $offApp = $this->miniApp(['enabled' => false]);

        foreach ([str_repeat('0', 24), $off->key, $offApp->key] as $key) {
            foreach ($this->routes(self::STORE, $key) as [$method, $path]) {
                $response = $this->ask($method, $path);

                self::assertSame([404, StoreMiddleware::CLOSED], [$response->getStatusCode(), $this->decode($response)['message']], "{$method} {$path}");
            }
        }
    }

    /** A customer's own need their sign-in through either door — under the mini app's key, what is there of them. */
    public function testACustomersOwnNeedTheirSignInAndNoPanelsSessionIsOne(): void
    {
        $doors = [$this->website(), $this->miniApp()];

        foreach ([false, true] as $panelSession) {
            if ($panelSession) {
                $this->loginAsAdmin();
            }
            foreach ($doors as $door) {
                foreach ($this->customersOwn($door) as [$method, $path]) {
                    $response = $this->ask($method, $path);

                    self::assertSame([401, CustomerAuthMiddleware::SIGNED_OUT], [$response->getStatusCode(), $this->decode($response)['message']], "{$method} {$path}");
                }
            }
        }
    }

    public function testWhatChangesACustomersWaysInAsksARecentSignInAndNothingElseDoes(): void
    {
        $sara = $this->webCustomer();

        foreach ([$this->website(), $this->miniApp()] as $door) {
            $base = $this->storeApi($door);
            foreach ($this->customersOwn($door) as [$method, $path]) {
                // A session of her own each — a walked route may end one —, signed in long ago: a token that leaked.
                $this->bearer($this->customerSession($sara, ['authenticated_at' => now()->subSeconds(CustomerSessions::RECENT_SECONDS + 1)]));
                $response = $this->ask($method, $path);

                $asked = $response->getStatusCode() === 403 && $response->getHeaderLine('WWW-Authenticate') === RecentSignInMiddleware::CHALLENGE;
                self::assertSame(in_array($method . ' ' . substr($path, strlen($base)), self::STORE_CREDENTIALS, true), $asked, "{$method} {$path}");
            }
        }
    }

    /**
     * The website's admin API is the shop's admins' alone, every route of it, each refusal at its door: a customer who is
     * no admin of the shop; an admin while the website lets none in; a session the mini app signed in, however recent;
     * a session signed in with a password alone while the website asks a strong sign-in (the challenge naming the
     * strong ways); a session whose sign-in is older than a working day; a route that names a grant the website has not
     * given; a granted one — or approving a payment — whose sign-in is not recent — a 403 each, before anything reads
     * the request.
     */
    public function testTheWebsitesAdminApiIsTheShopsAdminsAloneEveryRouteOfIt(): void
    {
        $website = $this->website();
        $routes = $this->staffRoutes($website);
        $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
        $refused = function (string $message, ?string $challenge = null) use ($routes): void {
            foreach ($routes as [$method, $path]) {
                $response = $this->ask($method, $path);
                self::assertSame([403, $message, $challenge ?? ''], [$response->getStatusCode(), $this->decode($response)['message'] ?? null, $response->getHeaderLine('WWW-Authenticate')], "{$method} {$path}");
            }
        };

        $this->bearer($this->customerSession($sara, ['method' => SignInMethod::Telegram]));
        $refused(StaffMiddleware::NOT_STAFF);

        $this->loginAsStaff($website, $sara);
        $website->forceFill(['staff_enabled' => false])->save();
        $refused(StaffMiddleware::STAFF_OFF);

        $website->forceFill(['staff_enabled' => true])->save();
        $this->bearer($this->customerSession($sara, ['method' => SignInMethod::MiniApp]));
        $refused(StaffMiddleware::MINI_APP_SESSION);

        $this->bearer($this->customerSession($sara));
        $refused(StaffMiddleware::SIGN_IN_STRONGLY, StaffMiddleware::STRONG_CHALLENGE);

        $this->bearer($this->customerSession($sara, ['method' => SignInMethod::Telegram, 'authenticated_at' => now()->subHours(StaffMiddleware::SIGN_IN_HOURS)->subSecond()]));
        $refused(RecentSignInMiddleware::SIGN_IN_AGAIN, RecentSignInMiddleware::CHALLENGE);

        $this->loginAsStaff($website, $sara);
        $granted = array_values(array_filter($routes, static fn(array $route): bool => $route[2] !== null));
        self::assertCount(31, $granted, 'the operations a grant opens');
        foreach ($granted as [$method, $path]) {
            self::assertSame([403, StaffMiddleware::NOT_GRANTED], [$this->ask($method, $path)->getStatusCode(), $this->decode($this->ask($method, $path))['message'] ?? null], "{$method} {$path}");
        }

        $website->forceFill(['staff_grants' => array_map(static fn(StaffGrant $grant): string => $grant->value, StaffGrant::cases())])->save();
        $this->bearer($this->customerSession($sara, ['method' => SignInMethod::Telegram, 'authenticated_at' => now()->subSeconds(CustomerSessions::RECENT_SECONDS + 1)]));
        self::assertCount(34, array_filter($routes, static fn(array $route): bool => $route[3]), 'the operations a grant opens, approving a payment, and a Rikhtam deposit attached to one (its list too)');
        foreach ($routes as [$method, $path, , $recent]) {
            $response = $this->ask($method, $path);
            $asked = $response->getStatusCode() === 403 && $response->getHeaderLine('WWW-Authenticate') === RecentSignInMiddleware::CHALLENGE;
            self::assertSame($recent, $asked, "{$method} {$path}: a granted operation, and approving a payment, asks a recent sign-in — and only they do");
        }
    }

    /**
     * What is the shop's configuration — its payment methods, the bot's settings, texts and keyboards, its report group,
     * its website, who its admins are — and what one panel alone has is not on the website's admin API at all: every
     * route of the agents' panel the admin API does not have answers its admins a 404, whatever they were granted.
     */
    public function testTheShopsConfigurationIsNoAdminsOnTheWebsite(): void
    {
        $website = $this->website(['staff_grants' => array_map(static fn(StaffGrant $grant): string => $grant->value, StaffGrant::cases())]);
        $this->loginAsStaff($website, $this->customer(['telegram_id' => 7001]));
        $staff = array_map(static fn(array $route): string => "{$route[0]} " . substr($route[1], strlen("/api/store/v1/{$website->key}/admin")), $this->staffRoutes($website));

        $absent = 0;
        foreach ($this->routes('/api/agent') as [$method, $path]) {
            $relative = substr($path, strlen('/api/agent'));
            if (in_array("{$method} {$relative}", $staff, true)) {
                continue;
            }
            $absent++;
            self::assertSame(404, $this->ask($method, $this->storeApi($website, '/admin' . $relative))->getStatusCode(), "{$method} {$relative}");
        }
        self::assertGreaterThan(40, $absent);
    }

    public function testTheStoreApiAsksForNoCsrfHeader(): void
    {
        // A bearer token, never a cookie: what the header guards against cannot happen there.
        $website = $this->website();

        foreach ($this->routes(self::STORE, $website->key) as [$method, $path]) {
            if (in_array($method, self::STATE_CHANGING, true)) {
                self::assertNotSame(403, $this->ask($method, $path, csrfHeader: false)->getStatusCode(), "{$method} {$path}");
            }
        }

        // Nor once their customer is signed in, just now (the shop's admins' routes refuse a customer with a 403 of their own).
        $sara = $this->webCustomer();
        foreach ($this->customersOwn($website) as [$method, $path]) {
            if (in_array($method, self::STATE_CHANGING, true) && !str_contains($path, '/admin/')) {
                $this->bearer($this->customerSession($sara));
                self::assertNotContains($this->ask($method, $path, csrfHeader: false)->getStatusCode(), [401, 403], "signed in: {$method} {$path}");
            }
        }
    }

    public function testAShopInASubFolderIsGuardedUnderIt(): void
    {
        $container = $this->app()->container();
        $mountedAt = $container->get('http.base_path');
        $container->set('http.base_path', '/shop');
        try {
            $slim = HttpKernel::create($this->app());
        } finally {
            $container->set('http.base_path', $mountedAt);
        }
        $ask = static fn(string $method, string $path) => $slim->handle((new ServerRequestFactory())->createServerRequest($method, 'http://localhost' . $path)->withHeader('X-Requested-With', 'XMLHttpRequest'));

        self::assertSame(200, $ask('GET', '/shop/health')->getStatusCode());
        self::assertSame(401, $ask('GET', '/shop/api/admin/auth/me')->getStatusCode());
        self::assertSame(404, $ask('POST', '/shop/api/%69nstall/finish')->getStatusCode(), 'the installer is gone, however its address is spelled');
        self::assertSame(404, $ask('GET', '/shopping/health')->getStatusCode(), 'a prefix is a whole segment');
        self::assertSame('/shop/admin/', $ask('GET', '/shop/')->getHeaderLine('Location'), 'the root opens the panel under the sub-folder');
    }

    /**
     * A row of every kind ROW_KINDS names, in the main bot's shop: its id by its kind, the ticket's first message's and
     * the order's gift's.
     *
     * @return array<string, string>
     */
    private function mainShopRows(): array
    {
        $this->fakePanel();
        $this->telegram()->on('getCustomEmojiStickers', static fn(): array => []);
        $server = $this->fakeServer();
        $customer = $this->customer(['telegram_id' => 7001]);
        $plan = $this->plan([], $server);
        $order = $this->purchaseOrder($customer, $plan, $server);
        $ticket = $this->ticket($customer);
        $this->service(CustomEmojis::class)->remember([['id' => '111', 'emoji' => '🔥']]);
        $broadcast = $this->service(BroadcastService::class)->start($this->admin(), ['message_id' => 5, 'mode' => BroadcastMode::Copy, 'audience' => Audience::ALL, 'pin' => false], 77);
        // Rialit's: its gateway's webhook address is a read of its own (out of reach here: «unknown», still a 200) — with
        // the customer on its list.
        $method = $this->rialitMethod();
        PaymentMethodUser::query()->create(['payment_method_id' => $method->id, 'user_id' => $customer->id, 'rule' => MethodRule::Block]);
        // «آموزش»: the main shop's default devices and guides, and a link of one of them.
        $guide = TutorialGuide::query()->oldest('id')->firstOrFail();
        $offer = $this->giftOfferRow();
        $link = TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Link, 'url' => 'https://example.com/video', 'label' => 'ویدیو']);

        return [
            'broadcast' => (string) $broadcast->id,
            'category' => (string) $this->category()->id,
            'plan' => (string) $plan->id,
            'customer' => (string) $customer->id,
            'group' => (string) $this->customerGroup('VIP', [$customer])->id,
            'order' => (string) $order->id,
            'payment' => (string) $this->receipt($this->cardPayment($order, $this->cardMethod('کارت سفارش')))->id,
            'ticket' => (string) $ticket->id,
            'message' => (string) $ticket->messages()->value('id'),
            'review' => (string) $this->review($customer)->id,
            'subscription' => (string) $this->subscription($customer, $plan, $server, 'main_1')->id,
            'method' => (string) $method->id,
            'channel' => (string) $this->channel(-1001234, 'کانال اصلی')->id,
            'emoji' => '111',
            'gift_code' => (string) $this->giftCode()->id,
            'wheel_prize' => (string) $this->wheelPrize()->id,
            'referral_alert' => (string) $this->referralAlert($customer)->id,
            'loyalty_tier' => (string) $this->loyaltyTier()->id,
            'cashback_rule' => (string) $this->cashbackRule()->id,
            'discount_code' => (string) $this->discountCode()->id,
            'sale' => (string) $this->sale()->id,
            'gift_offer' => (string) $offer->id,
            'gift' => (string) $this->orderGiftRow($order, $offer->items->first(), OrderGiftStatus::Promised)->id,
            'tutorial_platform' => (string) $guide->platform_id,
            'tutorial_guide' => (string) $guide->id,
            'tutorial_media' => (string) $link->id,
        ];
    }

    /**
     * The routes of the shop's screens that name a row, as requests under an API of them — an agent's panel's, unless
     * another route prefix is given (the websites' admin API's): [method, path] after the prefix, each `{id}` the row of
     * its kind (ROW_KINDS), a ticket's `{message}` its first message, an order's `{gift}` its gift, and the `{method}` or
     * `{user}` of a payment method's list that shop's too.
     *
     * @param array<string, string> $rows
     * @return list<array{string, string}>
     */
    private function rowRoutes(array $rows, string $prefix = '/api/agent'): array
    {
        $routes = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            /** @var RouteInterface $route */
            $pattern = $route->getPattern();
            if (!str_starts_with($pattern, $prefix . '/') || !str_contains(substr($pattern, strlen($prefix)), '{id')) {
                continue;
            }
            $template = (string) preg_replace(Urls::PLACEHOLDER, '{$1}', substr($pattern, strlen($prefix)));
            if (in_array($template, self::NOT_A_ROW, true)) {
                continue;
            }
            $kind = self::ROW_KINDS[strstr($template, '/{id}', true)] ?? self::fail("{$template} names a row of a kind the walk does not make: add it to ROW_KINDS");
            $path = strtr($template, ['{id}' => $rows[$kind], '{message}' => $rows['message'], '{gift}' => $rows['gift'], '{method}' => $rows['method'], '{user}' => $rows['customer']]);
            // One left in is no address of the route at all: a 404 of the router's, which would prove nothing.
            self::assertStringNotContainsString('{', $path, 'a row the walk does not name: fill it here');
            foreach ($route->getMethods() as $method) {
                $routes[] = [$method, $path];
            }
        }
        self::assertGreaterThan(30, count($routes));

        return $routes;
    }

    /**
     * The routes of the website's admin API as requests under its address: [method, path, the grant the route asks
     * (null: none), whether it asks a recent sign-in — granted, or marked so], each placeholder filled as routes() fills it.
     *
     * @return list<array{string, string, string|null, bool}>
     */
    private function staffRoutes(Website $website): array
    {
        $doors = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $grant = $route->getArgument(StaffGrant::ARGUMENT);
                $doors["{$method} {$route->getPattern()}"] = [$grant, $grant !== null || $route->getArgument(StaffMiddleware::RECENT_SIGN_IN) !== null];
            }
        }

        $routes = [];
        foreach ($this->routes(Urls::STORE . '/admin', $website->key) as [$method, $path, $pattern]) {
            $routes[] = [$method, $path, ...$doors["{$method} {$pattern}"]];
        }
        self::assertGreaterThan(50, count($routes));

        return $routes;
    }

    /**
     * A door's routes that are a signed-in customer's own, as requests (routes()): all but what anyone may ask
     * (STORE_PUBLIC) — under the mini app's key, but what only a website has too (STORE_WEBSITE_ONLY, its admin API);
     * under a website's, but what only the mini app has (STORE_MINI_APP_ONLY).
     *
     * @return list<array{string, string, string}>
     */
    private function customersOwn(Door $door): array
    {
        $base = $this->storeApi($door);
        $own = [];
        foreach ($this->routes(self::STORE, $door->storeKey()) as $route) {
            $relative = substr($route[1], strlen($base));
            $websites = in_array("{$route[0]} {$relative}", self::STORE_WEBSITE_ONLY, true) || str_starts_with($relative, '/admin/');
            $miniApps = in_array("{$route[0]} {$relative}", self::STORE_MINI_APP_ONLY, true);
            if (!in_array($relative, self::STORE_PUBLIC, true) && ($door instanceof Website ? !$miniApps : !$websites)) {
                $own[] = $route;
            }
        }

        return $own;
    }

    /**
     * A walked route asked as no panel asks it — the stray field, so its request is held to the API description no more
     * (unchecked()), its answer still is —, with the CSRF header or without it.
     */
    private function ask(string $method, string $path, bool $csrfHeader = true): ResponseInterface
    {
        $this->unchecked();

        return $csrfHeader ? $this->json($method, $path, self::STRAY_BODY) : $this->send($method, $path, self::STRAY_BODY);
    }

    /**
     * The app's routes under `$prefix` as requests: [method, path, the route's pattern] with each placeholder filled by a
     * value its pattern takes (the guards answer before any handler reads it) — a Store API address under `$store`, a
     * store key no website has unless one is given.
     *
     * @return list<array{string, string, string}>
     */
    private function routes(string $prefix, ?string $store = null): array
    {
        $routes = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            /** @var RouteInterface $route */
            $pattern = $route->getPattern();
            if ($prefix !== '' && !str_starts_with($pattern, $prefix . '/') && $pattern !== $prefix) {
                continue;
            }
            $path = (string) preg_replace_callback(Urls::PLACEHOLDER, static fn(array $placeholder): string => match (true) {
                ($placeholder[2] ?? '') === '' => 'x',
                $placeholder[1] === 'store' => $store ?? str_repeat('0', 24),
                str_contains($placeholder[2], '|') => explode('|', $placeholder[2])[0],
                str_starts_with($placeholder[2], '[0-9]') => '1',
                default => 'x',
            }, $pattern);
            foreach ($route->getMethods() as $method) {
                $routes[] = [$method, $path, $pattern];
            }
        }
        self::assertNotEmpty($routes, "no route under {$prefix}");

        return $routes;
    }
}
