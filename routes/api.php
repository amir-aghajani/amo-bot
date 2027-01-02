<?php

declare(strict_types=1);

use App\Core\Http\Controllers\AppController;
use App\Core\Http\Controllers\HealthController;
use App\Core\Http\Middleware\InstalledMiddleware;
use App\Core\Http\Middleware\JsonBodyMiddleware;
use App\Core\Http\Middleware\JsonCsrfMiddleware;
use App\Core\Http\Middleware\LargeJsonBodyMiddleware;
use App\Core\Http\Middleware\SessionMiddleware;
use App\Core\Http\Urls;
use App\Modules\Accounts\Http\CustomerAuthMiddleware;
use App\Modules\Accounts\Http\OptionalCustomerMiddleware;
use App\Modules\Accounts\Http\RecentSignInMiddleware;
use App\Modules\Accounts\Http\StaffSignInMiddleware;
use App\Modules\Admin\Api\AccountController;
use App\Modules\Admin\Api\AgencyController;
use App\Modules\Admin\Api\AgencyLevelsController;
use App\Modules\Admin\Api\AgencySettingsController;
use App\Modules\Admin\Api\AgentAuthController;
use App\Modules\Admin\Api\BackupsController;
use App\Modules\Admin\Api\BotChannelsController;
use App\Modules\Admin\Api\BotSettingsController;
use App\Modules\Admin\Api\BotTextsController;
use App\Modules\Admin\Api\BotWebhooksController;
use App\Modules\Admin\Api\BroadcastsController;
use App\Modules\Admin\Api\CashbackRulesController;
use App\Modules\Admin\Api\ChangesController;
use App\Modules\Admin\Api\ClientErrorsController;
use App\Modules\Admin\Api\ConfigSettingsController;
use App\Modules\Admin\Api\CurrenciesController;
use App\Modules\Admin\Api\CustomEmojisController;
use App\Modules\Admin\Api\CustomerDiscountController;
use App\Modules\Admin\Api\CustomerGroupsController;
use App\Modules\Admin\Api\CustomPanelsController;
use App\Modules\Admin\Api\DashboardController;
use App\Modules\Admin\Api\DepositsController;
use App\Modules\Admin\Api\DiscountCodesController;
use App\Modules\Admin\Api\ExchangeRatesController;
use App\Modules\Admin\Api\GiftCodesController;
use App\Modules\Admin\Api\ImportsController;
use App\Modules\Admin\Api\KeyboardsController;
use App\Modules\Admin\Api\LotteryController;
use App\Modules\Admin\Api\LoyaltyTiersController;
use App\Modules\Admin\Api\MassGrantsController;
use App\Modules\Admin\Api\MiniAppController;
use App\Modules\Admin\Api\OrdersController;
use App\Modules\Admin\Api\OwnerAuthController;
use App\Modules\Admin\Api\OwnerTelegramController;
use App\Modules\Admin\Api\PaymentMethodsController;
use App\Modules\Admin\Api\PaymentMethodUsersController;
use App\Modules\Admin\Api\PaymentRikhtamController;
use App\Modules\Admin\Api\PaymentsController;
use App\Modules\Admin\Api\PlanCategoriesController;
use App\Modules\Admin\Api\PlansController;
use App\Modules\Admin\Api\PreferencesController;
use App\Modules\Admin\Api\PremiumTextsController;
use App\Modules\Admin\Api\PurchaseGiftsController;
use App\Modules\Admin\Api\QueuesController;
use App\Modules\Admin\Api\ReferralsController;
use App\Modules\Admin\Api\ReportGroupController;
use App\Modules\Admin\Api\ReviewsController;
use App\Modules\Admin\Api\SalesController;
use App\Modules\Admin\Api\ScheduleController;
use App\Modules\Admin\Api\ServerGrantsController;
use App\Modules\Admin\Api\ServerMigrationsController;
use App\Modules\Admin\Api\ServersController;
use App\Modules\Admin\Api\ServerStatesController;
use App\Modules\Admin\Api\SubscriptionsController;
use App\Modules\Admin\Api\SystemController;
use App\Modules\Admin\Api\TestAccountsController;
use App\Modules\Admin\Api\TicketsController;
use App\Modules\Admin\Api\UserPaymentMethodsController;
use App\Modules\Admin\Api\UsersController;
use App\Modules\Admin\Api\WebsiteController;
use App\Modules\Admin\Api\WheelController;
use App\Modules\Auth\PanelAuthMiddleware;
use App\Modules\Auth\StaffGrant;
use App\Modules\Installer\Controllers\InstallerController;
use App\Modules\Installer\Middleware\InstallKeyMiddleware;
use App\Modules\Providers\Drivers\Custom\Detect\CustomDetect;
use App\Modules\Store\Api\AuthController as StoreAuthController;
use App\Modules\Store\Api\CaptchaController;
use App\Modules\Store\Api\CatalogController;
use App\Modules\Store\Api\CheckoutController;
use App\Modules\Store\Api\CustomServicesController;
use App\Modules\Store\Api\GiftCodesController as StoreGiftCodesController;
use App\Modules\Store\Api\IdentitiesController;
use App\Modules\Store\Api\LotteryController as StoreLotteryController;
use App\Modules\Store\Api\MeController;
use App\Modules\Store\Api\MiniAppLogoController;
use App\Modules\Store\Api\NotificationsController;
use App\Modules\Store\Api\OrdersController as StoreOrdersController;
use App\Modules\Store\Api\ReferralController;
use App\Modules\Store\Api\ReviewsController as StoreReviewsController;
use App\Modules\Store\Api\StoreController;
use App\Modules\Store\Api\SubscriptionsController as StoreSubscriptionsController;
use App\Modules\Store\Api\TestAccountController as StoreTestAccountController;
use App\Modules\Store\Api\TicketsController as StoreTicketsController;
use App\Modules\Store\Api\TwoFactorController;
use App\Modules\Store\Api\WalletController;
use App\Modules\Store\Api\WheelController as StoreWheelController;
use App\Modules\Store\Http\JsonBodiesMiddleware;
use App\Modules\Store\Http\MiniAppOnlyMiddleware;
use App\Modules\Store\Http\StaffMiddleware;
use App\Modules\Store\Http\StoreMiddleware;
use App\Modules\Store\Http\WebsiteOnlyMiddleware;
use App\Modules\Store\Services\Storefront;
use App\Modules\Telegram\Admin\Door\BotAdminDoor;
use App\Modules\Tutorials\Api\TutorialsController;
use App\Modules\Updates\Controllers\UpdateController;
use App\Modules\Updates\Http\UpdatingMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

/*
 * The JSON API. While the database waits for its upgrades every route answers that the shop is updating, but those that say
 * UpdatingMiddleware::ANSWERS_BEHIND. Each group's middleware is its guard, so the router decides what a request is:
 * - /api/admin (the owner's panel, `panel.admin`) and /api/agent (an agent's, `panel.agent`): installed, then the CSRF
 *   header on a change, then the session. The shop's screens are registered once and mounted under both — its daily
 *   work ($operations) and its configuration ($configuration). The owner's whole-shop sections run across every shop
 *   (`shop.everywhere`) or in the main one (`shop.main`).
 * - /api/install (the installer, `installer.open`): only until the shop is installed, and only with the install key.
 * - /api/store/v1/{store} (the Store API): a website's or a mini app's store key — what one of them alone has is a group
 *   whose outermost guard is WebsiteOnlyMiddleware or MiniAppOnlyMiddleware —, and a customer's bearer token for their
 *   own; its /admin mounts $operations again — never $configuration — for the shop's admins (StaffMiddleware).
 */
return static function (App $app): void {
    $app->get('/health', HealthController::class)->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
    $app->get('/api/app', AppController::class)->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');

    $app->group('/api/install', function (RouteCollectorProxy $install): void {
        $install->get('', [InstallerController::class, 'status']);
        $install->post('/database', [InstallerController::class, 'database']);
        $install->post('/tables', [InstallerController::class, 'tables']);
        $install->post('/admin', [InstallerController::class, 'admin']);
        $install->post('/site', [InstallerController::class, 'site']);
        $install->post('/finish', [InstallerController::class, 'finish']);
    })->add(InstallKeyMiddleware::class)->add(JsonCsrfMiddleware::class)->add('installer.open');

    // The shop's daily work: both panels, and the website's admin API. A route the owner must grant the website's admins
    // names its grant (StaffGrant::ARGUMENT; the panels hold every grant); one that delivers a service on an admin's word
    // alone asks them a recent sign-in (StaffMiddleware::RECENT_SIGN_IN).
    $operations = static function (RouteCollectorProxy $shop): void {
        $shop->get('/changes', ChangesController::class);
        $shop->get('/queues', QueuesController::class);
        $shop->get('/dashboard', DashboardController::class);

        $shop->get('/broadcasts', [BroadcastsController::class, 'index']);
        $shop->post('/broadcasts/{id:[0-9]+}/pause', [BroadcastsController::class, 'pause']);
        $shop->post('/broadcasts/{id:[0-9]+}/resume', [BroadcastsController::class, 'resume']);
        $shop->post('/broadcasts/{id:[0-9]+}/cancel', [BroadcastsController::class, 'cancel']);
        $shop->post('/broadcasts/{id:[0-9]+}/unpin', [BroadcastsController::class, 'unpin']);

        $shop->get('/plans', [PlansController::class, 'index']);
        $shop->get('/plans/options', [PlansController::class, 'options']);
        $shop->get('/plans/categories', [PlanCategoriesController::class, 'index']);
        $shop->post('/plans/categories', [PlanCategoriesController::class, 'store'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->post('/plans/categories/reorder', [PlanCategoriesController::class, 'reorder'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->put('/plans/categories/{id:[0-9]+}', [PlanCategoriesController::class, 'update'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->patch('/plans/categories/{id:[0-9]+}', [PlanCategoriesController::class, 'patch'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->delete('/plans/categories/{id:[0-9]+}', [PlanCategoriesController::class, 'destroy'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->post('/plans', [PlansController::class, 'store'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->post('/plans/reorder', [PlansController::class, 'reorder'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->post('/plans/prices/preview', [PlansController::class, 'previewPrices'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->post('/plans/prices', [PlansController::class, 'changePrices'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->put('/plans/{id:[0-9]+}', [PlansController::class, 'update'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->patch('/plans/{id:[0-9]+}', [PlansController::class, 'patch'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->post('/plans/{id:[0-9]+}/duplicate', [PlansController::class, 'duplicate'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->delete('/plans/{id:[0-9]+}', [PlansController::class, 'destroy'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);

        $shop->get('/users', [UsersController::class, 'index']);
        $shop->get('/users/{id:[0-9]+}', [UsersController::class, 'show']);
        $shop->patch('/users/{id:[0-9]+}', [UsersController::class, 'patch']);
        $shop->get('/users/{id:[0-9]+}/wallet', [UsersController::class, 'wallet']);
        $shop->post('/users/{id:[0-9]+}/wallet', [UsersController::class, 'adjustWallet'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Wallet->value);
        $shop->post('/users/{id:[0-9]+}/orders', [OrdersController::class, 'store'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::ManualOrders->value);
        $shop->get('/users/{id:[0-9]+}/orders/gifts', [OrdersController::class, 'gifts'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::ManualOrders->value);
        $shop->put('/users/{id:[0-9]+}/groups', [UsersController::class, 'groups']);
        $shop->put('/users/{id:[0-9]+}/phone-exempt', [UsersController::class, 'phoneExempt']);
        $shop->post('/users/{id:[0-9]+}/message', [UsersController::class, 'message']);
        $shop->post('/users/{id:[0-9]+}/two-factor/disable', [UsersController::class, 'disableTwoFactor'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::AccountSecurity->value);
        $shop->post('/users/{id:[0-9]+}/sessions/end', [UsersController::class, 'endSessions'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::AccountSecurity->value);
        // A customer's payment methods and their rule on each — what keeps a fake receipt's sender off one: the payments grant.
        $shop->get('/users/{id:[0-9]+}/payment-methods', [UserPaymentMethodsController::class, 'index'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Payments->value);
        $shop->put('/users/{id:[0-9]+}/payment-methods/{method:[0-9]+}', [UserPaymentMethodsController::class, 'update'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Payments->value);

        // A «همکار» group sets its customers' prices as the plans do: the groups are the catalogue's grant (and a customer
        // put in such a group asks it too: CustomerGroups::assign()).
        $shop->get('/customer-groups', [CustomerGroupsController::class, 'index']);
        $shop->post('/customer-groups', [CustomerGroupsController::class, 'store'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->post('/customer-groups/reorder', [CustomerGroupsController::class, 'reorder'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->put('/customer-groups/{id:[0-9]+}', [CustomerGroupsController::class, 'update'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);
        $shop->delete('/customer-groups/{id:[0-9]+}', [CustomerGroupsController::class, 'destroy'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Catalog->value);

        $shop->get('/orders', [OrdersController::class, 'index']);
        $shop->get('/orders/{id:[0-9]+}', [OrdersController::class, 'show']);
        $shop->post('/orders/{id:[0-9]+}/retry', [OrdersController::class, 'retry']);
        $shop->post('/orders/{id:[0-9]+}/cancel', [OrdersController::class, 'cancel']);

        $shop->get('/payments', [PaymentsController::class, 'index']);
        $shop->post('/payments/dismiss', [PaymentsController::class, 'dismiss'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Payments->value);
        $shop->get('/payments/{id:[0-9]+}', [PaymentsController::class, 'show']);
        $shop->get('/payments/{id:[0-9]+}/receipt', [PaymentsController::class, 'receipt']);
        $shop->post('/payments/{id:[0-9]+}/approve', [PaymentsController::class, 'approve'])->setArgument(StaffMiddleware::RECENT_SIGN_IN, 'true');
        // A deposit Rikhtam holds, attached to a payment, approves it: guarded as an approval, its list too.
        $shop->get('/payments/{id:[0-9]+}/rikhtam', [PaymentRikhtamController::class, 'show'])->setArgument(StaffMiddleware::RECENT_SIGN_IN, 'true');
        $shop->post('/payments/{id:[0-9]+}/rikhtam', [PaymentRikhtamController::class, 'attach'])->setArgument(StaffMiddleware::RECENT_SIGN_IN, 'true');
        $shop->post('/payments/{id:[0-9]+}/reject', [PaymentsController::class, 'reject']);
        $shop->post('/payments/{id:[0-9]+}/cancel', [PaymentsController::class, 'cancel']);
        $shop->post('/payments/{id:[0-9]+}/remind', [PaymentsController::class, 'remind']);
        // Asking an online payment's gateway moves it only on the gateway's word, as the customer's own question does.
        $shop->post('/payments/{id:[0-9]+}/check', [PaymentsController::class, 'check']);
        // A transaction id from the gateway's panel moves it only on the gateway's word too: asked as the return would be.
        $shop->post('/payments/{id:[0-9]+}/transaction', [PaymentsController::class, 'transaction']);
        $shop->post('/payments/{id:[0-9]+}/retry', [PaymentsController::class, 'retry']);
        $shop->post('/payments/{id:[0-9]+}/refund', [PaymentsController::class, 'refund'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Refunds->value);

        $shop->get('/tickets', [TicketsController::class, 'index']);
        $shop->get('/tickets/{id:[0-9]+}', [TicketsController::class, 'show']);
        $shop->post('/tickets/{id:[0-9]+}/messages', [TicketsController::class, 'answer'])->setArgument(JsonBodiesMiddleware::UPLOAD, 'picture');
        $shop->get('/tickets/{id:[0-9]+}/messages/{message:[0-9]+}/attachment', [TicketsController::class, 'attachment']);
        $shop->post('/tickets/{id:[0-9]+}/close', [TicketsController::class, 'close']);
        $shop->post('/tickets/{id:[0-9]+}/reopen', [TicketsController::class, 'reopen']);

        $shop->get('/reviews', [ReviewsController::class, 'index']);
        $shop->post('/reviews/{id:[0-9]+}/approve', [ReviewsController::class, 'approve']);
        $shop->post('/reviews/{id:[0-9]+}/reject', [ReviewsController::class, 'reject']);
        $shop->delete('/reviews/{id:[0-9]+}', [ReviewsController::class, 'destroy']);

        $shop->get('/subscriptions', [SubscriptionsController::class, 'index']);
        $shop->get('/subscriptions/{id:[0-9]+}', [SubscriptionsController::class, 'show']);
        $shop->post('/subscriptions/{id:[0-9]+}/sync', [SubscriptionsController::class, 'sync']);
        $shop->post('/subscriptions/{id:[0-9]+}/extend', [SubscriptionsController::class, 'extend'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Extend->value);
        $shop->post('/subscriptions/{id:[0-9]+}/disable', [SubscriptionsController::class, 'disable']);
        $shop->post('/subscriptions/{id:[0-9]+}/enable', [SubscriptionsController::class, 'enable']);
        $shop->post('/subscriptions/{id:[0-9]+}/move', [SubscriptionsController::class, 'move']);
        $shop->get('/subscriptions/{id:[0-9]+}/usage-charges', [SubscriptionsController::class, 'usageCharges']);
        // What a delete would give back, under the delete's grant; money given back with it asks `refunds` too (SubscriptionActions).
        $shop->get('/subscriptions/{id:[0-9]+}/refund-quote', [SubscriptionsController::class, 'refundQuote'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Delete->value);
        $shop->post('/subscriptions/{id:[0-9]+}/delete', [SubscriptionsController::class, 'delete'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Delete->value);
        // Handing a service to another customer takes it from its owner as surely as a delete: the same grant, its look-up too.
        $shop->get('/subscriptions/{id:[0-9]+}/transfer', [SubscriptionsController::class, 'transferRecipient'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Delete->value);
        $shop->post('/subscriptions/{id:[0-9]+}/transfer', [SubscriptionsController::class, 'transfer'])->setArgument(StaffGrant::ARGUMENT, StaffGrant::Delete->value);

        $shop->get('/referrals', [ReferralsController::class, 'summary']);
        $shop->get('/referrals/referrers', [ReferralsController::class, 'referrers']);
        $shop->get('/referrals/invitees', [ReferralsController::class, 'invitees']);
        $shop->get('/referrals/commissions', [ReferralsController::class, 'commissions']);
        $shop->get('/referrals/alerts', [ReferralsController::class, 'alerts']);
        $shop->post('/referrals/alerts/{id:[0-9]+}/clear', [ReferralsController::class, 'clearAlert']);

        $shop->get('/deposits', [DepositsController::class, 'index']);
    };

    // The shop's configuration (payment methods, the bot's settings, texts and keyboards, the report group, the website,
    // the mini app — and a look at it as one of the customers —, who its admins are, its backups), the panel user's own
    // preferences and the panels' error reports: both panels, never the website's admins.
    $configuration = static function (RouteCollectorProxy $shop): void {
        $shop->post('/client-errors', ClientErrorsController::class);

        $shop->put('/users/{id:[0-9]+}/role', [UsersController::class, 'role']);
        $shop->put('/users/{id:[0-9]+}/discount', [CustomerDiscountController::class, 'update']);

        $shop->get('/deposits/settings', [DepositsController::class, 'show']);
        $shop->put('/deposits/settings', [DepositsController::class, 'update']);
        $shop->post('/deposits/settings/key', [DepositsController::class, 'rotate']);
        $shop->put('/deposits/settings/rikhtam', [DepositsController::class, 'connectRikhtam']);
        $shop->post('/deposits/settings/rikhtam/hook', [DepositsController::class, 'hookRikhtam']);
        $shop->delete('/deposits/settings/rikhtam', [DepositsController::class, 'disconnectRikhtam']);
        $shop->get('/payment-methods', [PaymentMethodsController::class, 'index']);
        $shop->get('/payment-methods/drivers', [PaymentMethodsController::class, 'drivers']);
        $shop->post('/payment-methods', [PaymentMethodsController::class, 'store']);
        $shop->post('/payment-methods/reorder', [PaymentMethodsController::class, 'reorder']);
        $shop->put('/payment-methods/{id:[0-9]+}', [PaymentMethodsController::class, 'update']);
        $shop->patch('/payment-methods/{id:[0-9]+}', [PaymentMethodsController::class, 'patch']);
        $shop->delete('/payment-methods/{id:[0-9]+}', [PaymentMethodsController::class, 'destroy']);
        $shop->get('/payment-methods/{id:[0-9]+}/webhook', [PaymentMethodsController::class, 'webhook']);
        $shop->post('/payment-methods/{id:[0-9]+}/webhook', [PaymentMethodsController::class, 'hook']);
        $shop->get('/payment-methods/{id:[0-9]+}/users', [PaymentMethodUsersController::class, 'index']);
        $shop->post('/payment-methods/{id:[0-9]+}/users', [PaymentMethodUsersController::class, 'store']);
        $shop->put('/payment-methods/{id:[0-9]+}/users/{user:[0-9]+}', [PaymentMethodUsersController::class, 'update']);
        $shop->delete('/payment-methods/{id:[0-9]+}/users/{user:[0-9]+}', [PaymentMethodUsersController::class, 'destroy']);

        $shop->get('/bot/settings', [BotSettingsController::class, 'index']);
        $shop->put('/bot/settings/{group:[a-z_]+}', [BotSettingsController::class, 'update']);
        // The currencies a price form offers (a plan's, the extras list's, the builder's): the owner's rates, any shop's.
        $shop->get('/currencies', CurrenciesController::class);
        $shop->get('/bot/qr-background', [BotSettingsController::class, 'background']);
        $shop->post('/bot/qr-background', [BotSettingsController::class, 'uploadBackground']);
        $shop->delete('/bot/qr-background', [BotSettingsController::class, 'resetBackground']);
        $shop->get('/bot/channels', [BotChannelsController::class, 'index']);
        $shop->post('/bot/channels', [BotChannelsController::class, 'store']);
        $shop->post('/bot/channels/reorder', [BotChannelsController::class, 'reorder']);
        $shop->post('/bot/channels/{id:[0-9]+}/check', [BotChannelsController::class, 'check']);
        $shop->delete('/bot/channels/{id:[0-9]+}', [BotChannelsController::class, 'destroy']);
        $shop->get('/backups', [BackupsController::class, 'show']);
        $shop->put('/backups/auto', [BackupsController::class, 'auto']);
        $shop->get('/backups/download', [BackupsController::class, 'download']);
        $shop->post('/backups/inspect', [BackupsController::class, 'inspect']);
        $shop->post('/backups/restore', [BackupsController::class, 'restore']);
        $shop->get('/backups/kept/{name:[A-Za-z0-9_.-]+}', [BackupsController::class, 'kept']);
        $shop->get('/preferences', [PreferencesController::class, 'show']);
        $shop->put('/preferences/favorites', [PreferencesController::class, 'favorites']);
        $shop->get('/bot/report-group', [ReportGroupController::class, 'show']);
        $shop->post('/bot/report-group/link', [ReportGroupController::class, 'link']);
        $shop->post('/bot/report-group/check', [ReportGroupController::class, 'check']);
        $shop->post('/bot/report-group/test', [ReportGroupController::class, 'test']);
        $shop->delete('/bot/report-group', [ReportGroupController::class, 'destroy']);

        $shop->get('/keyboards', [KeyboardsController::class, 'index']);
        $shop->put('/keyboards/{name:[a-z_]+}', [KeyboardsController::class, 'update']);
        $shop->post('/keyboards/{name:[a-z_]+}/reset', [KeyboardsController::class, 'reset']);

        $shop->get('/bot/custom-emojis', [CustomEmojisController::class, 'index']);
        $shop->get('/bot/custom-emojis/{id:[0-9]+}/image', [CustomEmojisController::class, 'image']);
        $shop->get('/bot/custom-emojis/{id:[0-9]+}/animation', [CustomEmojisController::class, 'animation']);
        $shop->delete('/bot/custom-emojis/{id:[0-9]+}', [CustomEmojisController::class, 'destroy']);
        $shop->get('/bot/premium-texts', [PremiumTextsController::class, 'show']);
        $shop->put('/bot/premium-texts', [PremiumTextsController::class, 'update']);
        $shop->post('/bot/premium-texts/check', [PremiumTextsController::class, 'check']);

        $shop->get('/bot/texts', [BotTextsController::class, 'index']);
        $shop->put('/bot/texts/{key:[a-z_]+}', [BotTextsController::class, 'update']);
        $shop->post('/bot/texts/{key:[a-z_]+}/reset', [BotTextsController::class, 'reset']);

        // «آموزش‌ها»: the devices, their guides and the guides' media (a file as a form), a file's preview, the defaults.
        $shop->get('/tutorials', [TutorialsController::class, 'index']);
        $shop->post('/tutorials/defaults', [TutorialsController::class, 'defaults']);
        // In an agent's shop (refused in the main one): the main shop's guides it lacks.
        $shop->post('/tutorials/copy-main', [TutorialsController::class, 'copyMain']);
        $shop->post('/tutorials/platforms', [TutorialsController::class, 'storePlatform']);
        $shop->post('/tutorials/platforms/reorder', [TutorialsController::class, 'reorderPlatforms']);
        $shop->put('/tutorials/platforms/{id:[0-9]+}', [TutorialsController::class, 'updatePlatform']);
        $shop->patch('/tutorials/platforms/{id:[0-9]+}', [TutorialsController::class, 'patchPlatform']);
        $shop->delete('/tutorials/platforms/{id:[0-9]+}', [TutorialsController::class, 'destroyPlatform']);
        $shop->post('/tutorials/platforms/{id:[0-9]+}/guides/reorder', [TutorialsController::class, 'reorderGuides']);
        $shop->post('/tutorials/guides', [TutorialsController::class, 'storeGuide']);
        $shop->put('/tutorials/guides/{id:[0-9]+}', [TutorialsController::class, 'updateGuide']);
        $shop->patch('/tutorials/guides/{id:[0-9]+}', [TutorialsController::class, 'patchGuide']);
        $shop->delete('/tutorials/guides/{id:[0-9]+}', [TutorialsController::class, 'destroyGuide']);
        $shop->post('/tutorials/guides/{id:[0-9]+}/copy', [TutorialsController::class, 'copyGuide']);
        $shop->post('/tutorials/guides/{id:[0-9]+}/media', [TutorialsController::class, 'storeMedia']);
        $shop->post('/tutorials/guides/{id:[0-9]+}/media/reorder', [TutorialsController::class, 'reorderMedia']);
        $shop->put('/tutorials/media/{id:[0-9]+}', [TutorialsController::class, 'updateMedia']);
        $shop->delete('/tutorials/media/{id:[0-9]+}', [TutorialsController::class, 'destroyMedia']);
        $shop->post('/tutorials/media/{id:[0-9]+}/replace', [TutorialsController::class, 'replaceMedia']);
        $shop->get('/tutorials/media/{id:[0-9]+}/file', [TutorialsController::class, 'file']);

        $shop->get('/website', [WebsiteController::class, 'show']);
        $shop->patch('/website', [WebsiteController::class, 'update']);
        $shop->post('/website/key', [WebsiteController::class, 'rotateKey']);

        $shop->get('/mini-app', [MiniAppController::class, 'show']);
        $shop->patch('/mini-app', [MiniAppController::class, 'update']);
        $shop->get('/mini-app/logo', [MiniAppController::class, 'logo']);
        $shop->post('/mini-app/logo', [MiniAppController::class, 'uploadLogo']);
        $shop->delete('/mini-app/logo', [MiniAppController::class, 'removeLogo']);
        $shop->post('/mini-app/preview', [MiniAppController::class, 'preview']);

        $shop->get('/discount-codes', [DiscountCodesController::class, 'index']);
        $shop->post('/discount-codes', [DiscountCodesController::class, 'store']);
        $shop->put('/discount-codes/{id:[0-9]+}', [DiscountCodesController::class, 'update']);
        $shop->patch('/discount-codes/{id:[0-9]+}', [DiscountCodesController::class, 'patch']);
        $shop->delete('/discount-codes/{id:[0-9]+}', [DiscountCodesController::class, 'destroy']);
        $shop->get('/sales', [SalesController::class, 'index']);
        $shop->post('/sales', [SalesController::class, 'store']);
        $shop->put('/sales/{id:[0-9]+}', [SalesController::class, 'update']);
        $shop->patch('/sales/{id:[0-9]+}', [SalesController::class, 'patch']);
        $shop->delete('/sales/{id:[0-9]+}', [SalesController::class, 'destroy']);

        $shop->get('/purchase-gifts', [PurchaseGiftsController::class, 'index']);
        $shop->post('/purchase-gifts', [PurchaseGiftsController::class, 'store']);
        $shop->get('/purchase-gifts/report', [PurchaseGiftsController::class, 'report']);
        $shop->get('/purchase-gifts/given', [PurchaseGiftsController::class, 'given']);
        $shop->put('/purchase-gifts/{id:[0-9]+}', [PurchaseGiftsController::class, 'update']);
        $shop->patch('/purchase-gifts/{id:[0-9]+}', [PurchaseGiftsController::class, 'patch']);
        $shop->delete('/purchase-gifts/{id:[0-9]+}', [PurchaseGiftsController::class, 'destroy']);
        $shop->post('/orders/{id:[0-9]+}/gifts/{gift:[0-9]+}/give', [PurchaseGiftsController::class, 'give']);

        $shop->get('/gift-codes', [GiftCodesController::class, 'index']);
        $shop->post('/gift-codes', [GiftCodesController::class, 'store']);
        $shop->get('/gift-codes/batches', [GiftCodesController::class, 'batches']);
        $shop->post('/gift-codes/discard', [GiftCodesController::class, 'discard']);
        $shop->get('/gift-codes/unused', [GiftCodesController::class, 'unused']);
        $shop->delete('/gift-codes/{id:[0-9]+}', [GiftCodesController::class, 'destroy']);

        $shop->get('/wheel/prizes', [WheelController::class, 'prizes']);
        $shop->post('/wheel/prizes', [WheelController::class, 'store']);
        $shop->post('/wheel/prizes/reorder', [WheelController::class, 'reorder']);
        $shop->put('/wheel/prizes/{id:[0-9]+}', [WheelController::class, 'update']);
        $shop->patch('/wheel/prizes/{id:[0-9]+}', [WheelController::class, 'patch']);
        $shop->delete('/wheel/prizes/{id:[0-9]+}', [WheelController::class, 'destroy']);
        $shop->get('/wheel/spins', [WheelController::class, 'spins']);

        $shop->get('/tests', [TestAccountsController::class, 'index']);
        $shop->get('/tests/servers', [TestAccountsController::class, 'servers']);

        $shop->get('/loyalty/tiers', [LoyaltyTiersController::class, 'index']);
        $shop->post('/loyalty/tiers', [LoyaltyTiersController::class, 'store']);
        $shop->put('/loyalty/tiers/{id:[0-9]+}', [LoyaltyTiersController::class, 'update']);
        $shop->delete('/loyalty/tiers/{id:[0-9]+}', [LoyaltyTiersController::class, 'destroy']);

        $shop->get('/cashback/rules', [CashbackRulesController::class, 'index']);
        $shop->post('/cashback/rules', [CashbackRulesController::class, 'store']);
        $shop->put('/cashback/rules/{id:[0-9]+}', [CashbackRulesController::class, 'update']);
        $shop->patch('/cashback/rules/{id:[0-9]+}', [CashbackRulesController::class, 'patch']);
        $shop->delete('/cashback/rules/{id:[0-9]+}', [CashbackRulesController::class, 'destroy']);

        $shop->get('/lottery/draws', [LotteryController::class, 'draws']);
    };

    // The installation's own state, beside the dashboard of whichever shop is open — an agent is not told it —, how every
    // bot gets its updates: on webhooks, or polling (each bot switched in its own shop), and AmoBot's own update to a
    // newer release, a step a request.
    $system = static function (RouteCollectorProxy $owner): void {
        $owner->get('/system', SystemController::class);
        $owner->post('/system/webhook', [BotWebhooksController::class, 'enable']);
        $owner->delete('/system/webhook', [BotWebhooksController::class, 'disable']);
        // The update screen, which finishes what a database behind the app's files waits for: it answers meanwhile.
        $owner->get('/system/update', [UpdateController::class, 'show'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
        $owner->post('/system/update/check', [UpdateController::class, 'check'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
        $owner->post('/system/update/start', [UpdateController::class, 'start'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
        $owner->post('/system/update/step', [UpdateController::class, 'step'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
        $owner->post('/system/update/cancel', [UpdateController::class, 'cancel'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
        $owner->post('/system/update/rollback', [UpdateController::class, 'rollback'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
    };

    // The sections that are the shop's as a whole: its servers, their grants, the moves of their services and the
    // mass gifts, across every bot's services…
    $everywhere = static function (RouteCollectorProxy $owner): void {
        $owner->get('/servers/drivers', [ServersController::class, 'drivers']);
        $owner->get('/servers', [ServersController::class, 'index']);
        $owner->post('/servers', [ServersController::class, 'store']);
        $owner->post('/servers/test', [ServersController::class, 'test']);
        $owner->post('/servers/custom/trial', [CustomPanelsController::class, 'trial']);
        $owner->post('/servers/custom/try', [CustomPanelsController::class, 'try']);
        $owner->post('/servers/custom/detect', [CustomPanelsController::class, 'detect'])->setArgument(JsonBodyMiddleware::MOST_ARGUMENT, (string) CustomDetect::BODY_MOST)->add(LargeJsonBodyMiddleware::class);
        $owner->get('/servers/{id:[0-9]+}', [ServersController::class, 'show']);
        $owner->put('/servers/{id:[0-9]+}', [ServersController::class, 'update']);
        $owner->delete('/servers/{id:[0-9]+}', [ServersController::class, 'destroy']);
        $owner->post('/servers/{id:[0-9]+}/test', [ServersController::class, 'check']);
        $owner->post('/servers/{id:[0-9]+}/inbounds/sync', [ServersController::class, 'syncInbounds']);
        $owner->patch('/servers/{id:[0-9]+}/inbounds/{inbound:[0-9]+}', [ServersController::class, 'updateInbound']);
        $owner->patch('/servers/{id:[0-9]+}/closed', [ServerStatesController::class, 'close']);
        $owner->get('/servers/{id:[0-9]+}/freeze', [ServerStatesController::class, 'show']);
        $owner->post('/servers/{id:[0-9]+}/freeze', [ServerStatesController::class, 'freeze']);
        $owner->patch('/servers/{id:[0-9]+}/freeze', [ServerStatesController::class, 'retell']);
        $owner->post('/servers/{id:[0-9]+}/freeze/run', [ServerStatesController::class, 'run']);
        $owner->post('/servers/{id:[0-9]+}/unfreeze', [ServerStatesController::class, 'unfreeze']);
        $owner->get('/servers/{id:[0-9]+}/test-account', [TestAccountsController::class, 'show']);
        $owner->put('/servers/{id:[0-9]+}/test-account', [TestAccountsController::class, 'update']);
        $owner->get('/servers/{id:[0-9]+}/grants', [ServerGrantsController::class, 'index']);
        $owner->post('/servers/{id:[0-9]+}/grants', [ServerGrantsController::class, 'store']);
        $owner->post('/servers/{id:[0-9]+}/grants/{grant:[0-9]+}/run', [ServerGrantsController::class, 'run']);
        $owner->post('/servers/{id:[0-9]+}/grants/{grant:[0-9]+}/cancel', [ServerGrantsController::class, 'cancel']);
        $owner->get('/servers/{id:[0-9]+}/migrations', [ServerMigrationsController::class, 'index']);
        $owner->post('/servers/{id:[0-9]+}/migrations/preview', [ServerMigrationsController::class, 'preview']);
        $owner->post('/servers/{id:[0-9]+}/migrations', [ServerMigrationsController::class, 'store']);
        $owner->get('/servers/{id:[0-9]+}/migrations/{migration:[0-9]+}', [ServerMigrationsController::class, 'show']);
        $owner->post('/servers/{id:[0-9]+}/migrations/{migration:[0-9]+}/run', [ServerMigrationsController::class, 'run']);
        $owner->post('/servers/{id:[0-9]+}/migrations/{migration:[0-9]+}/pause', [ServerMigrationsController::class, 'pause']);
        $owner->post('/servers/{id:[0-9]+}/migrations/{migration:[0-9]+}/resume', [ServerMigrationsController::class, 'resume']);
        $owner->post('/servers/{id:[0-9]+}/migrations/{migration:[0-9]+}/cancel', [ServerMigrationsController::class, 'cancel']);
        $owner->post('/servers/{id:[0-9]+}/migrations/{migration:[0-9]+}/rescue', [ServerMigrationsController::class, 'rescue']);
        $owner->post('/servers/{id:[0-9]+}/leftovers/clean', [ServerMigrationsController::class, 'clean']);
        $owner->delete('/servers/{id:[0-9]+}/leftovers', [ServerMigrationsController::class, 'forget']);

        $owner->get('/mass-grants', [MassGrantsController::class, 'index']);
        $owner->post('/mass-grants', [MassGrantsController::class, 'store']);
        $owner->post('/mass-grants/{id:[0-9]+}/run', [MassGrantsController::class, 'run']);
        $owner->post('/mass-grants/{id:[0-9]+}/cancel', [MassGrantsController::class, 'cancel']);
    };

    // …and the agency, the panel's settings, the exchange rates and the imports from another bot, in the main bot's shop
    // (the agents are its customers; the rates are the installation's; what an import brings is its).
    $main = static function (RouteCollectorProxy $owner): void {
        $owner->get('/agency', [AgencyController::class, 'summary']);
        $owner->get('/agency/settings', [AgencySettingsController::class, 'show']);
        $owner->put('/agency/settings', [AgencySettingsController::class, 'update']);
        $owner->get('/agency/requests', [AgencyController::class, 'requests']);
        $owner->get('/agency/requests/{id:[0-9]+}', [AgencyController::class, 'show']);
        $owner->post('/agency/requests/{id:[0-9]+}/approve', [AgencyController::class, 'approve']);
        $owner->post('/agency/requests/{id:[0-9]+}/reject', [AgencyController::class, 'reject']);
        $owner->get('/agency/agents', [AgencyController::class, 'agents']);
        $owner->put('/agency/agents/{id:[0-9]+}', [AgencyController::class, 'update']);
        $owner->post('/agency/agents/{id:[0-9]+}/revoke', [AgencyController::class, 'revoke']);
        $owner->get('/agency/agents/{id:[0-9]+}/traffic', [AgencyController::class, 'traffic']);
        $owner->post('/agency/agents/{id:[0-9]+}/traffic', [AgencyController::class, 'adjustTraffic']);
        $owner->post('/agency/agents/{id:[0-9]+}/suspend', [AgencyController::class, 'suspend']);
        $owner->post('/agency/agents/{id:[0-9]+}/resume', [AgencyController::class, 'resume']);
        $owner->get('/agency/agents/{id:[0-9]+}/hidden', [AgencyController::class, 'hidden']);
        $owner->put('/agency/agents/{id:[0-9]+}/hidden', [AgencyController::class, 'hide']);
        $owner->get('/agency/levels', [AgencyLevelsController::class, 'index']);
        $owner->post('/agency/levels', [AgencyLevelsController::class, 'store']);
        $owner->post('/agency/levels/reorder', [AgencyLevelsController::class, 'reorder']);
        $owner->put('/agency/levels/{id:[0-9]+}', [AgencyLevelsController::class, 'update']);
        $owner->delete('/agency/levels/{id:[0-9]+}', [AgencyLevelsController::class, 'destroy']);

        $owner->get('/schedule', [ScheduleController::class, 'show']);
        $owner->put('/schedule', [ScheduleController::class, 'update']);
        $owner->get('/rates', [ExchangeRatesController::class, 'show']);
        $owner->patch('/rates/settings', [ExchangeRatesController::class, 'update']);
        $owner->post('/rates/refresh', [ExchangeRatesController::class, 'refresh']);
        $owner->post('/rates/test', [ExchangeRatesController::class, 'test']);
        $owner->post('/rates/accept', [ExchangeRatesController::class, 'accept']);
        $owner->get('/settings/config', [ConfigSettingsController::class, 'index']);
        $owner->get('/settings/config/cron-url', [ConfigSettingsController::class, 'cronUrl']);
        $owner->post('/settings/config/telegram/test', [ConfigSettingsController::class, 'testTelegram']);
        $owner->post('/settings/config/database/test', [ConfigSettingsController::class, 'testDatabase']);
        $owner->post('/settings/config/mail/test', [ConfigSettingsController::class, 'testMail']);
        $owner->post('/settings/config/sms/test', [ConfigSettingsController::class, 'testSms']);
        $owner->get('/settings/config/sms/credit', [ConfigSettingsController::class, 'smsCredit']);
        $owner->put('/settings/config/{group:app|database|telegram|mail|sms|advanced}', [ConfigSettingsController::class, 'update']);
        $owner->get('/settings/owner-telegram', [OwnerTelegramController::class, 'index']);
        $owner->post('/settings/owner-telegram/link', [OwnerTelegramController::class, 'link']);
        $owner->delete('/settings/owner-telegram/{telegram_id:[0-9]+}', [OwnerTelegramController::class, 'unlink']);

        $owner->get('/imports', [ImportsController::class, 'index']);
        $owner->post('/imports', [ImportsController::class, 'store']);
        $owner->post('/imports/database', [ImportsController::class, 'database']);
        $owner->get('/imports/{id:[0-9]+}', [ImportsController::class, 'show']);
        $owner->delete('/imports/{id:[0-9]+}', [ImportsController::class, 'destroy']);
        $owner->post('/imports/{id:[0-9]+}/continue', [ImportsController::class, 'step']);
        $owner->put('/imports/{id:[0-9]+}/choices', [ImportsController::class, 'choose']);
        $owner->post('/imports/{id:[0-9]+}/start', [ImportsController::class, 'start']);
        $owner->post('/imports/{id:[0-9]+}/cancel', [ImportsController::class, 'cancel']);
        $owner->get('/imports/{id:[0-9]+}/problems', [ImportsController::class, 'problems']);
    };

    // An agent's own account: their agency's terms and their traffic, and their request for its end to be moved on.
    $agentAccount = static function (RouteCollectorProxy $agent): void {
        $agent->get('/account', [AccountController::class, 'show']);
        $agent->get('/account/traffic', [AccountController::class, 'traffic']);
        $agent->post('/account/renewal', [AccountController::class, 'renewal']);
    };

    // The owner's panel: config.php's login (or its recovery by a key off the host's files), each request in the shop
    // it names.
    $app->group('/api/admin', function (RouteCollectorProxy $api) use ($operations, $configuration, $system, $everywhere, $main): void {
        $api->post('/auth/login', [OwnerAuthController::class, 'login'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
        $api->post('/auth/recovery/key', [OwnerAuthController::class, 'recoveryKey'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
        $api->post('/auth/recovery', [OwnerAuthController::class, 'recover'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');

        $api->group('', function (RouteCollectorProxy $panel) use ($operations, $configuration, $system, $everywhere, $main): void {
            $panel->get('/auth/me', [OwnerAuthController::class, 'me'])->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
            $panel->post('/auth/logout', [OwnerAuthController::class, 'logout'])->setArgument(PanelAuthMiddleware::HOLDS_SESSION, 'true')->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
            $panel->put('/auth/credentials', [OwnerAuthController::class, 'credentials'])->setArgument(PanelAuthMiddleware::HOLDS_SESSION, 'true');
            $panel->get('/shops', [OwnerAuthController::class, 'shops']);
            $operations($panel);
            $configuration($panel);
            $system($panel);
            $panel->group('', fn(RouteCollectorProxy $owner) => $everywhere($owner))->add('shop.everywhere');
            $panel->group('', fn(RouteCollectorProxy $owner) => $main($owner))->add('shop.main');
        })->add('panel.admin');
    })->add(SessionMiddleware::class)->add(JsonCsrfMiddleware::class)->add(InstalledMiddleware::class);

    // An agent's panel: signed in by the one-time link the main bot gives them, always in their bot's shop.
    $app->group('/api/agent', function (RouteCollectorProxy $api) use ($operations, $configuration, $agentAccount): void {
        $api->post('/auth/link', [AgentAuthController::class, 'link']);

        $api->group('', function (RouteCollectorProxy $panel) use ($operations, $configuration, $agentAccount): void {
            $panel->get('/auth/me', [AgentAuthController::class, 'me']);
            $panel->post('/auth/logout', [AgentAuthController::class, 'logout'])->setArgument(PanelAuthMiddleware::HOLDS_SESSION, 'true');
            $panel->post('/auth/sessions/end', [AgentAuthController::class, 'endSessions'])->setArgument(PanelAuthMiddleware::HOLDS_SESSION, 'true');
            $agentAccount($panel);
            $operations($panel);
            $configuration($panel);
        })->add('panel.agent');
    })->add(SessionMiddleware::class)->add(JsonCsrfMiddleware::class)->add(InstalledMiddleware::class);

    // The shop's management from its bot's private chat (Telegram\Admin): the panels' very routes, run in-process — the
    // owner's in the main bot (its linked Telegram accounts and its admins), the agent's in an agent's bot (the agent and
    // its admins). No session, no cookie, no CSRF header: BotAdminDoor lets a request in only with the seat the bot put on
    // it in-process — from outside, every path here is a 404.
    $app->group(BotAdminDoor::PATH, function (RouteCollectorProxy $door) use ($operations, $configuration, $system, $everywhere, $main, $agentAccount): void {
        $door->group('/owner', function (RouteCollectorProxy $owner) use ($operations, $configuration, $system, $everywhere, $main): void {
            $owner->get('/shops', [OwnerAuthController::class, 'shops']);
            $operations($owner);
            $configuration($owner);
            $system($owner);
            $owner->group('', fn(RouteCollectorProxy $group) => $everywhere($group))->add('shop.everywhere');
            $owner->group('', fn(RouteCollectorProxy $group) => $main($group))->add('shop.main');
        });
        $door->group('/agent', function (RouteCollectorProxy $agent) use ($operations, $configuration, $agentAccount): void {
            $agentAccount($agent);
            $operations($agent);
            $configuration($agent);
        });
        // Any other method or path here: the router's fallback for every method, so a wrong method is no 405 that names
        // the methods a route takes — the door answers it with its 404 as it answers everything from outside.
        $door->map(['*'], '/{path:.*}', static fn(ServerRequestInterface $request): never => throw new HttpNotFoundException($request));
    })->add(BotAdminDoor::class);

    // The Store API: the store key names a shop's website or its Telegram mini app (each has a key of its own), and the
    // request runs in that shop. Customers use bearer tokens — no cookie, so no CSRF header — and bodies are JSON (a form
    // only where a picture is uploaded), so another site's page cannot send one without the preflight only the website's
    // origins pass (the mini app is on the shop's own address). The catalogue and reviews are public (read as the customer
    // when a token comes with them); a customer's own data and checkout need their token. What only one door has — the
    // website's ways in, its captcha and its admins' API; the mini app's sign-in, logo and fingerprint secret — is the
    // other's 404.
    $app->group(Urls::STORE, function (RouteCollectorProxy $store) use ($operations): void {
        $store->get('', [StoreController::class, 'show']);
        $store->get('/plans', [CatalogController::class, 'plans'])->add(OptionalCustomerMiddleware::class);
        $store->get('/plans/{id:[0-9]+}', [CatalogController::class, 'plan'])->add(OptionalCustomerMiddleware::class);
        $store->get('/status', [CatalogController::class, 'status']);
        $store->get('/sales', [CatalogController::class, 'sales'])->add(OptionalCustomerMiddleware::class);
        $store->get('/tutorial', [StoreController::class, 'tutorial']);
        $store->get('/tutorial/media/{id:[0-9]+}', [StoreController::class, 'tutorialMedia']);
        $store->get('/custom-services', [CustomServicesController::class, 'show']);
        $store->get('/reviews', [StoreReviewsController::class, 'index']);
        $store->post('/reviews', [StoreReviewsController::class, 'store'])->add(OptionalCustomerMiddleware::class);

        $store->group('', function (RouteCollectorProxy $website): void {
            $website->post('/auth/nonce', [StoreAuthController::class, 'nonce']);
            $website->post('/auth/telegram/authorize', [StoreAuthController::class, 'authorize']);
            $website->post('/auth/telegram', [StoreAuthController::class, 'telegram']);
            $website->post('/auth/google', [StoreAuthController::class, 'google']);
            $website->post('/auth/register', [StoreAuthController::class, 'register']);
            $website->post('/auth/register/verify', [StoreAuthController::class, 'verify']);
            $website->post('/auth/login', [StoreAuthController::class, 'login']);
            $website->post('/auth/login/2fa', [StoreAuthController::class, 'twoFactor']);
            $website->post('/auth/password/forgot', [StoreAuthController::class, 'forgot']);
            $website->post('/auth/password/reset', [StoreAuthController::class, 'reset']);
            $website->post('/auth/phone', [StoreAuthController::class, 'phone']);
            $website->post('/auth/phone/verify', [StoreAuthController::class, 'verifyPhone']);
            // The website's captcha for forms of its own: its widget's challenge, and a token its backend asks the shop to judge.
            $website->get(Storefront::CHALLENGE, [CaptchaController::class, 'challenge']);
            $website->post('/captcha/verify', [CaptchaController::class, 'verify']);
        })->add(WebsiteOnlyMiddleware::class);

        $store->group('', function (RouteCollectorProxy $miniApp): void {
            $miniApp->post('/auth/mini-app', [StoreAuthController::class, 'miniApp']);
            $miniApp->get(Storefront::LOGO, MiniAppLogoController::class);
        })->add(MiniAppOnlyMiddleware::class);

        $store->group('', function (RouteCollectorProxy $customer): void {
            $customer->post('/auth/logout', [MeController::class, 'logout']);
            $customer->get('/me', [MeController::class, 'show']);
            $customer->patch('/me', [MeController::class, 'update']);
            $customer->post('/me/reauthenticate', [MeController::class, 'reauthenticate']);
            $customer->get('/me/sessions', [MeController::class, 'sessions']);
            $customer->delete('/me/sessions/{id:[0-9]+}', [MeController::class, 'endSession']);

            // What changes how the account is signed in to asks a recent sign-in of the session — its own, or a way in
            // proven again (POST /me/reauthenticate): a bearer token alone takes no account over. An account that holds a
            // role in running a shop is asked a strong one first: a password or an SMS alone changes nothing of it.
            $customer->group('', function (RouteCollectorProxy $credentials): void {
                $credentials->put('/me/password', [MeController::class, 'password']);
                $credentials->post('/me/2fa/setup', [TwoFactorController::class, 'setup']);
                $credentials->post('/me/2fa/enable', [TwoFactorController::class, 'enable']);
                $credentials->post('/me/2fa/disable', [TwoFactorController::class, 'disable']);
                $credentials->post('/me/identities/email', [IdentitiesController::class, 'email']);
                $credentials->post('/me/identities/email/verify', [IdentitiesController::class, 'verifyEmail']);
                $credentials->delete('/me/identities/{kind:telegram|google|email|phone}', [IdentitiesController::class, 'remove']);
                $credentials->post('/me/merge', [IdentitiesController::class, 'merge']);
            })->add(RecentSignInMiddleware::class)->add(StaffSignInMiddleware::class);

            $customer->get('/subscriptions', [StoreSubscriptionsController::class, 'index']);
            $customer->post('/subscriptions/claim', [StoreSubscriptionsController::class, 'claim']);
            $customer->get('/subscriptions/{id:[0-9]+}', [StoreSubscriptionsController::class, 'show']);
            $customer->patch('/subscriptions/{id:[0-9]+}', [StoreSubscriptionsController::class, 'update']);
            $customer->post('/subscriptions/{id:[0-9]+}/refresh', [StoreSubscriptionsController::class, 'refresh']);
            $customer->post('/subscriptions/{id:[0-9]+}/rotate-link', [StoreSubscriptionsController::class, 'rotateLink']);
            $customer->get('/subscriptions/{id:[0-9]+}/configs', [StoreSubscriptionsController::class, 'configs']);
            $customer->get('/subscriptions/{id:[0-9]+}/qr', [StoreSubscriptionsController::class, 'qr']);
            $customer->get('/subscriptions/{id:[0-9]+}/transfer', [StoreSubscriptionsController::class, 'transferRecipient']);
            // Handing a service to someone else asks a recent sign-in too: a bearer token alone gives no service away.
            $customer->post('/subscriptions/{id:[0-9]+}/transfer', [StoreSubscriptionsController::class, 'transfer'])->add(RecentSignInMiddleware::class);
            // So does deleting one (only a service the wallet pays as it is used): a bearer token alone deletes none.
            $customer->post('/subscriptions/{id:[0-9]+}/delete', [StoreSubscriptionsController::class, 'delete'])->add(RecentSignInMiddleware::class);
            $customer->get('/subscriptions/{id:[0-9]+}/renewal', [CheckoutController::class, 'renewal']);
            $customer->post('/subscriptions/{id:[0-9]+}/renewal', [CheckoutController::class, 'renew']);
            $customer->get('/subscriptions/{id:[0-9]+}/renewal-plans', [CheckoutController::class, 'renewalPlans']);
            $customer->get('/subscriptions/{id:[0-9]+}/extras', [CheckoutController::class, 'extras']);
            $customer->post('/subscriptions/{id:[0-9]+}/extra-traffic', [CheckoutController::class, 'extraTraffic']);
            $customer->post('/subscriptions/{id:[0-9]+}/extra-time', [CheckoutController::class, 'extraTime']);
            $customer->post('/subscriptions/{id:[0-9]+}/extra-devices', [CheckoutController::class, 'extraDevices']);
            $customer->get('/payment-methods', [CheckoutController::class, 'methods']);
            $customer->get('/orders', [StoreOrdersController::class, 'index']);
            $customer->post('/orders', [CheckoutController::class, 'purchase']);
            // A built service's price, which the mini app's builder asks by itself: a preview may ask it — but with a
            // discount code, whose tries are the customer's to spend.
            $customer->post('/custom-services/quote', [CustomServicesController::class, 'quote'])->setArgument(CustomerAuthMiddleware::PREVIEW_READS, 'discount_code');
            $customer->post('/custom-services/orders', [CustomServicesController::class, 'buy']);
            $customer->get('/orders/{id:[0-9]+}', [StoreOrdersController::class, 'show']);
            $customer->get('/discount-codes', [CheckoutController::class, 'ownCodes']);
            $customer->post('/discount-codes/check', [CheckoutController::class, 'checkCode']);
            $customer->post('/payments/{id:[0-9]+}/receipt', [CheckoutController::class, 'receipt'])->setArgument(JsonBodiesMiddleware::UPLOAD, 'picture');
            $customer->post('/payments/{id:[0-9]+}/check', [CheckoutController::class, 'check']);
            $customer->post('/payments/{id:[0-9]+}/transaction', [CheckoutController::class, 'transaction']);
            $customer->get('/wallet', [WalletController::class, 'show']);
            $customer->post('/wallet/top-up', [CheckoutController::class, 'topUp']);
            $customer->get('/wallet/transfer', [WalletController::class, 'transferRecipient']);
            // Sending money to someone else asks a recent sign-in too: a bearer token alone gives no money away.
            $customer->post('/wallet/transfer', [WalletController::class, 'transfer'])->add(RecentSignInMiddleware::class);
            $customer->get('/wallet/transactions', [WalletController::class, 'transactions']);
            $customer->post('/gift-codes/redeem', [StoreGiftCodesController::class, 'redeem']);
            $customer->get('/referral', [ReferralController::class, 'show']);
            $customer->get('/test-account', [StoreTestAccountController::class, 'show']);
            $customer->post('/test-account', [StoreTestAccountController::class, 'take']);
            $customer->get('/wheel', [StoreWheelController::class, 'show']);
            $customer->post('/wheel/spin', [StoreWheelController::class, 'spin']);
            $customer->get('/lottery', [StoreLotteryController::class, 'show']);
            $customer->get('/notifications', [NotificationsController::class, 'index']);
            $customer->post('/notifications/read', [NotificationsController::class, 'read']);
            $customer->get('/tickets', [StoreTicketsController::class, 'index']);
            $customer->post('/tickets', [StoreTicketsController::class, 'open'])->setArgument(JsonBodiesMiddleware::UPLOAD, 'picture');
            $customer->get('/tickets/{id:[0-9]+}', [StoreTicketsController::class, 'show']);
            $customer->post('/tickets/{id:[0-9]+}/read', [StoreTicketsController::class, 'read']);
            $customer->post('/tickets/{id:[0-9]+}/messages', [StoreTicketsController::class, 'write'])->setArgument(JsonBodiesMiddleware::UPLOAD, 'picture');
            $customer->get('/tickets/{id:[0-9]+}/messages/{message:[0-9]+}/attachment', [StoreTicketsController::class, 'attachment']);
            $customer->post('/tickets/{id:[0-9]+}/close', [StoreTicketsController::class, 'close']);
            $customer->post('/tickets/{id:[0-9]+}/rating', [StoreTicketsController::class, 'rate']);
        })->add(CustomerAuthMiddleware::class);

        // A signed-in customer's website ways in: Telegram's redirect for them, a code to their mobile to prove it again,
        // and Telegram's and Google's own sign-ins and a mobile number added to their account under the website's own
        // ways (guarded as above). Through the mini app these are the router's 404 before the customer
        // or their sign-in is asked anything.
        $store->group('', function (RouteCollectorProxy $website): void {
            $website->post('/me/reauthenticate/phone', [MeController::class, 'reauthenticationCode']);
            $website->post('/me/telegram/authorize', [StoreAuthController::class, 'authorize']);
            $website->group('', function (RouteCollectorProxy $credentials): void {
                $credentials->post('/me/identities/telegram', [IdentitiesController::class, 'telegram']);
                $credentials->post('/me/identities/google', [IdentitiesController::class, 'google']);
                $credentials->post('/me/identities/phone', [IdentitiesController::class, 'phone']);
                $credentials->post('/me/identities/phone/verify', [IdentitiesController::class, 'verifyPhone']);
            })->add(RecentSignInMiddleware::class)->add(StaffSignInMiddleware::class);
        })->add(CustomerAuthMiddleware::class)->add(WebsiteOnlyMiddleware::class);

        // A signed-in customer's fingerprint in the mini app: the secret it keeps behind the device's fingerprint or
        // face (Telegram's BiometricManager), set — a recent sign-in's alone, as proving it again proves a way in — and
        // forgotten. A website has nothing to keep it behind but the bearer token beside it: through its key these are
        // the router's 404.
        $store->group('', function (RouteCollectorProxy $miniApp): void {
            $miniApp->put('/me/biometric', [MeController::class, 'biometric'])->add(RecentSignInMiddleware::class);
            $miniApp->delete('/me/biometric', [MeController::class, 'forgetBiometric']);
        })->add(CustomerAuthMiddleware::class)->add(MiniAppOnlyMiddleware::class);

        // The shop's daily work again, for its admins — its customers whose role is admin — while the website lets them
        // in, each operation the panels' own: never the shop's configuration.
        $store->group('/admin', function (RouteCollectorProxy $staff) use ($operations): void {
            $operations($staff);
        })->add(StaffMiddleware::class)->add(CustomerAuthMiddleware::class)->add(WebsiteOnlyMiddleware::class);
    })->add(JsonBodiesMiddleware::class)->add(StoreMiddleware::class)->add(InstalledMiddleware::class);
};
