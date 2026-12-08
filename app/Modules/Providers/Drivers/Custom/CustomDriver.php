<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Core\Drivers\Descriptor;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Providers\Contracts\KeepsBesideItsForm;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Marzban\MarzbanTokens;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Support\Input;

/**
 * «پنل سفارشی»: a panel none of the connectors speaks, with an HTTP API the owner describes in the admin web panel — how
 * to sign in, the request for each action, where things are in its answers (Recipe\Recipe, kept under `meta.recipe`).
 * Its form is the panel's address, the credentials the recipe's sign-in may use (each optional: the recipe is refused
 * when its mode needs one the form does not keep), the recipe, then the shared options. What one of its servers can do
 * is what its recipe says (capabilitiesOf()) — a package panel's sells its packages (PackagePanel) —; it sells only
 * once a full test run passed for the recipe, address and delivery it is saved with (problemOf(), CustomPass) — the
 * pass a save keeps beside the form (besideForm()).
 */
final class CustomDriver implements ShapedPerServer, KeepsBesideItsForm
{
    public const KEY = 'custom';

    /** Why a server whose recipe is missing or refused does not sell. */
    public const INCOMPLETE = 'دستورهای پنل سفارشی کامل نیست؛ در پنل وب، تنظیمات اتصال سرور.';

    /** Why a server whose recipe, address or delivery has no passing test run does not sell. */
    public const UNTRIED = 'آزمایش کامل این پنل با دستورهای فعلی هنوز موفق نشده؛ در پنل وب، تنظیمات اتصال سرور › آزمایش کامل.';

    /** Why a server whose recipe maps no link serves none. */
    public const NO_LINKS = 'در دستورهای این پنل جای لینک اشتراک مشخص نشده است.';

    /** A pass sent for another recipe, address or delivery than the save's. */
    public const PASS_REFUSED = 'این آزمایش کامل برای همین دستورها، آدرس پنل و تحویل سرویس نبود؛ آزمایش کامل را دوباره اجرا کنید یا بدون آن ذخیره کنید.';

    /** The panel's address refuses no page of the panel's: its recipe's paths are joined to it as it is. */
    private const NO_PAGES = '/(?!)/';

    public function __construct(
        private readonly MarzbanTokens $tokens,
        private readonly CustomPass $passes,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'پنل سفارشی',
            description: "برای پنلی که هیچ‌کدام از کانکتورها آن را نمی‌شناسد اما \u{2068}API\u{2069} از نوع \u{2068}HTTP\u{2069} دارد: نحوه ورود، درخواست هر کار و جای هر مقدار در جواب‌های پنل را خودتان در پنل وب تعریف می‌کنید.",
            form: new Form(self::KEY, [
                PanelConnection::address(
                    hint: "آدرسی که مسیر درخواست‌های دستورها به آن اضافه می‌شود (مثل \u{2068}https://panel.example.com\u{2069})؛ هیچ درخواستی جز به همین آدرس فرستاده نمی‌شود.",
                    placeholder: 'https://panel.example.com',
                    pages: self::NO_PAGES,
                    pagesRefusal: '',
                ),
                new Secret(
                    'api_token',
                    'api_token',
                    '',
                    pattern: '/^[^\x00-\x1f\x7f]{1,4096}$/u',
                    mismatch: "توکن \u{2068}API\u{2069} باید در یک خط و بدون کاراکتر کنترلی باشد.",
                    boundTo: PanelConnection::bound(),
                    moved: PanelConnection::MOVED . "توکن \u{2068}API\u{2069} را دوباره وارد کنید.",
                    spec: new FieldSpec("توکن \u{2068}API\u{2069}", hint: "اگر دستورها ورود با توکن دارند: توکن یا کلید \u{2068}API\u{2069} پنل، که جای‌نمای \u{2068}{{token}}\u{2069} می‌شود."),
                ),
                new Text('username', 'username', '', label: 'نام کاربری', max: 128, spec: new FieldSpec('نام کاربری', hint: "اگر دستورها ورود با نام کاربری و رمز دارند: نام کاربری یک ادمین پنل (جای‌نمای \u{2068}{{username}}\u{2069} در درخواست ورود).", ltr: true)),
                new Secret(
                    'password',
                    'password',
                    '',
                    pattern: '/^[^\x00-\x1f\x7f]{1,255}$/u',
                    mismatch: 'رمز عبور حداکثر 255 کاراکتر است، بدون کاراکترهای کنترلی.',
                    hint: Secret::hidden(),
                    boundTo: PanelConnection::bound(),
                    moved: PanelConnection::MOVED . 'رمز عبور را دوباره وارد کنید.',
                    spec: new FieldSpec('رمز عبور', hint: "رمز همان ادمین (جای‌نمای \u{2068}{{password}}\u{2069} در درخواست ورود)."),
                ),
                new RecipeField('recipe', 'meta.recipe', spec: new FieldSpec(
                    'دستورهای پنل',
                    hint: 'نحوه ورود، درخواست هر کار و جای هر مقدار در جواب‌های پنل؛ بعد از هر تغییر، آزمایش کامل را دوباره اجرا کنید.',
                )),
                ...PanelConnection::options(
                    subscriptionHint: 'اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از بخش آخر لینک را بدهید؛ خالی = همان لینکی که دستورها از جواب پنل می‌خوانند.',
                    subscriptionPlaceholder: 'https://sub.example.com/sub',
                ),
            ]),
            notes: [
                'درخواست‌ها و جای مقدارها در پنل وب، در بخش «دستورهای پنل» تعریف می‌شوند؛ در ربات، بقیه تنظیمات سرور ویرایش می‌شود.',
                'قبل از فروش، «آزمایش کامل» باید روی همان پنل موفق شود: یک کاربر آزمایشی ساخته، خوانده، ویرایش، خاموش و روشن و حذف می‌شود. بعد از هر تغییر دستورها، آدرس پنل یا تحویل سرویس، آزمایش دوباره لازم است.',
                'سرور کامل فروخته می‌شود (انتخاب اینباند ندارد)؛ مگر پنلی که پکیج می‌فروشد: هر پلن با یکی از پکیج‌های آن جفت می‌شود و هر فروش و تمدید، پکیجی از اعتبار شما در پنل می‌خرد.',
                'تغییر لینک، محدودیت دستگاه، کانفیگ‌ها، لینک اشتراک و نام کاربری و رمز همان‌قدر کار می‌کنند که دستورها تعریف کرده‌اند.',
            ],
            traits: [self::MARK => 'CP', self::VENDOR => 'تعریف‌شده توسط شما'] + $this->capabilities()->traits(),
        );
    }

    /**
     * What a custom server can do at most: a recipe may give rotation, an IP limit, configs, a user's username and
     * password, and a package panel's packages and days added. Inbounds are a package panel's packages alone, so the card
     * says none: a server of a terms panel is sold whole (capabilitiesOf() says it per server).
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(inbounds: false, linkRotation: true, ipLimit: true, configs: true, packages: true, addDays: true, credentials: true);
    }

    /**
     * What this server's recipe gives: rotation with a rotate request; an IP limit when the recipe reads it and sends it
     * (limitsDevices()); configs when it says where they are; its name rule; no link without `user.link`. A recipe that
     * sends or reads only whole days keeps its terms so (`wholeDays`, `wholeDayTerms`). A package panel's recipe sells
     * its packages — its inbounds, any number of them on sale — and adds days with an add-days request; credentials are
     * given where the recipe reads them or makes the secret.
     */
    public function capabilitiesOf(Server $server): Capabilities
    {
        $recipe = Recipe::tryParse($server->meta['recipe'] ?? null);
        if ($recipe === null) {
            return new Capabilities(noLinks: self::NO_LINKS);
        }
        $writes = array_merge(...array_map(static fn(string $key): array => $recipe->request($key)?->placeholders() ?? [], ['create', 'update', 'create_on_hold', 'update_on_hold']));
        $exactDeadline = array_intersect($writes, ['expire_unix', 'expire_unix_ms', 'expire_iso']) !== [];
        $dayDeadline = array_intersect($writes, ['expire_days', 'expire_date']) !== [];
        $onHold = $recipe->request('create_on_hold') !== null || $recipe->request('update_on_hold') !== null;

        return new Capabilities(
            inbounds: $recipe->sellsPackages(),
            linkRotation: $recipe->request('rotate') !== null,
            ipLimit: self::limitsDevices($recipe),
            names: $recipe->names,
            wholeDays: ($dayDeadline && !$exactDeadline) || $recipe->user->expire->unit === 'days_left',
            wholeDayTerms: $onHold && ((in_array('on_hold_days', $writes, true) && !in_array('on_hold_seconds', $writes, true)) || $recipe->user->onHold?->unit === 'days'),
            noLinks: $recipe->user->linkPath === null ? self::NO_LINKS : null,
            configs: $recipe->user->configsPath !== null || $recipe->request('configs') !== null,
            packages: $recipe->sellsPackages(),
            addDays: $recipe->sellsPackages() && $recipe->request('add_days') !== null,
            credentials: $recipe->user->credentials !== null || $recipe->secret !== null,
        );
    }

    /**
     * Whether `$recipe` keeps a user's device limit: it reads it (`user.ip_limit`) and every request that sets a user's
     * terms — create and update, and their on-hold forms when it has them — sends `{{ip_limit}}`, so «کاربر اضافه»,
     * which goes by an update, changes it on the panel.
     */
    public static function limitsDevices(Recipe $recipe): bool
    {
        if ($recipe->user->ipLimit === null) {
            return false;
        }
        foreach (['create', 'update', 'create_on_hold', 'update_on_hold'] as $key) {
            if (!($recipe->request($key)?->uses('ip_limit') ?? true)) {
                return false;
            }
        }

        return true;
    }

    public function problemOf(Server $server): ?string
    {
        return match (true) {
            Recipe::tryParse($server->meta['recipe'] ?? null) === null => self::INCOMPLETE,
            !CustomPass::holds($server) => self::UNTRIED,
            default => null,
        };
    }

    /**
     * The pass of a test run a save sends (`recipe_pass`) kept as its fingerprint, when it is the pass of what the save
     * keeps — the recipe, the address, the delivery —; refused when it is not. Without one, the pass the server had stays
     * (no longer matching once any of the three changed).
     */
    public function besideForm(array $input, array $columns, ?Server $saved): array
    {
        $token = Input::text($input, 'recipe_pass');
        $meta = is_array($columns['meta'] ?? null) ? $columns['meta'] : [];
        if ($token === '') {
            $kept = $saved?->meta[CustomPass::META] ?? null;

            return is_string($kept) ? [CustomPass::META => $kept] : [];
        }
        $recipe = Recipe::tryParse($meta['recipe'] ?? null);
        $fingerprint = $recipe === null ? null : CustomPass::fingerprint($recipe, (string) ($columns['base_url'] ?? ''), Delivery::of($meta['delivery'] ?? null));
        if ($fingerprint === null || !$this->passes->verify($token, $fingerprint)) {
            throw ValidationException::on('recipe_pass', self::PASS_REFUSED);
        }

        return [CustomPass::META => $fingerprint];
    }

    /** Whether its recipe reads a link: all that serving one takes here (null while the recipe is refused). */
    public function servesSubscriptionsBy(array $columns): ?bool
    {
        $recipe = Recipe::tryParse(is_array($columns['meta'] ?? null) ? $columns['meta']['recipe'] ?? null : null);

        return $recipe === null ? null : $recipe->user->linkPath !== null;
    }

    public function connect(Server $server, PanelHttp $http): ProviderInterface
    {
        $recipe = Recipe::tryParse($server->meta['recipe'] ?? null);
        if ($recipe === null) {
            return new UnreadyProvider();
        }

        return $this->connectWith($server, $http, $recipe);
    }

    /** The client of `$server`'s panel by `$recipe` — a test run's, whose recipe is the draft's. */
    public function connectWith(Server $server, PanelHttp $http, Recipe $recipe): CustomProvider
    {
        $connection = PanelConnection::of($server);

        return new CustomProvider($this->client($server, $http, $recipe->auth, $recipe->errors->message), $recipe, $connection);
    }

    /**
     * The transport of `$server`'s panel signing in as `$auth` says: its credentials as the server keeps them, a sign-in
     * kept across requests for a saved server alone.
     */
    public function client(Server $server, PanelHttp $http, Auth $auth, ?string $messagePath = null): CustomClient
    {
        return new CustomClient(
            $http,
            PanelConnection::of($server),
            $auth,
            $server->api_token,
            $server->username,
            $server->password,
            $messagePath,
            $this->tokens,
            $server->exists ? $server->id : null,
        );
    }
}
