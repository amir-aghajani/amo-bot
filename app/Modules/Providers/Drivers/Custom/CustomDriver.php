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
use App\Modules\Providers\Contracts\SoldOnceTried;
use App\Modules\Providers\Drivers\Custom\Recipe\Absent;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\PanelBalances;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelTokens;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Support\Input;

/**
 * «پنل سفارشی»: a panel none of the connectors speaks, with an HTTP API the owner describes in the admin web panel — how
 * to sign in, the request for each action, where things are in its answers (Recipe\Recipe, kept under `meta.recipe`).
 * Its form is the panel's address, the credentials the recipe's sign-in may use (each optional: the recipe is refused
 * when its mode needs one the form does not keep), the recipe, then the shared options. What one of its servers can do
 * is what its recipe says (capabilitiesOf()) — a package panel's sells its packages (PackagePanel) —; it sells once a
 * full test run passed for the recipe, address and delivery it is saved with (problemOf(), CustomPass), or once its
 * owner chose to sell without one, the read-only checks passed (CustomWaiver) — what a save keeps beside the form
 * (besideForm()).
 */
final class CustomDriver implements ShapedPerServer, KeepsBesideItsForm, SoldOnceTried
{
    public const KEY = 'custom';

    /** Why a server whose recipe is missing or refused does not sell. */
    public const INCOMPLETE = 'دستورهای پنل سفارشی کامل نیست؛ در پنل وب، تنظیمات اتصال سرور.';

    /** Why a server whose recipe, address or delivery has no passing test run, nor the choice to sell without one, does not sell. */
    public const UNTRIED = 'آزمایش کامل این پنل با دستورها، آدرس پنل و تحویل سرویس فعلی هنوز موفق نشده و فروش بدون آن هم انتخاب نشده؛ در پنل وب، تنظیمات اتصال سرور › آزمایش کامل (یا «بدون آزمایش کامل بفروش»).';

    /** Why a server whose recipe maps no link serves none. */
    public const NO_LINKS = 'در دستورهای این پنل جای لینک اشتراک مشخص نشده است.';

    /** A pass sent for another recipe, address or delivery than the save's. */
    public const PASS_REFUSED = 'این آزمایش کامل برای همین دستورها، آدرس پنل و تحویل سرویس نبود؛ آزمایش کامل را دوباره اجرا کنید یا بدون آن ذخیره کنید.';

    /**
     * A save whose recipe no longer switches a user off and on (switches()) on a server that has «پرداخت به ازای مصرف»
     * services, which are switched off on it while their wallets cannot pay.
     */
    public const SWITCH_KEPT = 'روی این سرور سرویس «پرداخت به ازای مصرف» هست و با این دستورها پنل نمی‌تواند سرویسی را خاموش و روشن کند؛ درخواست خاموش و روشن کردن کاربر، یا وضعیت او در درخواست ویرایش، را نگه دارید.';

    /**
     * …nor while services are frozen there, or still to be switched on after a freeze
     * (Subscriptions\Services\ServerFreezes).
     */
    public const SWITCH_FROZEN = 'سرویس‌های این سرور متوقف شده‌اند یا هنوز همه دوباره روشن نشده‌اند، و با این دستورها پنل نمی‌تواند سرویسی را خاموش و روشن کند؛ درخواست خاموش و روشن کردن کاربر، یا وضعیت او در درخواست ویرایش، را نگه دارید.';

    /** The requests that set a user's terms. */
    private const TERMS = ['create', 'update', 'create_on_hold', 'update_on_hold'];

    public function __construct(
        private readonly PanelTokens $tokens,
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
                ),
                new Secret(
                    'api_token',
                    'api_token',
                    '',
                    pattern: '/^[^\x00-\x1f\x7f]{1,4096}\z/u',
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
                    pattern: '/^[^\x00-\x1f\x7f]{1,255}\z/u',
                    mismatch: 'رمز عبور حداکثر 255 کاراکتر است، بدون کاراکترهای کنترلی.',
                    hint: Secret::hidden(),
                    boundTo: PanelConnection::bound(),
                    moved: PanelConnection::MOVED . 'رمز عبور را دوباره وارد کنید.',
                    spec: new FieldSpec('رمز عبور', hint: "رمز همان ادمین (جای‌نمای \u{2068}{{password}}\u{2069} در درخواست ورود)."),
                ),
                new RecipeField('recipe', 'meta.recipe', spec: new FieldSpec(
                    'دستورهای پنل',
                    hint: 'نحوه ورود، درخواست هر کار و جای هر مقدار در جواب‌های پنل؛ بعد از هر تغییر، آزمایش کامل را دوباره اجرا کنید (یا بدون آن بفروشید).',
                )),
                ...PanelConnection::options(
                    subscriptionHint: 'اگر لینک اشتراک باید از آدرس دیگری داده شود، پیشوند کامل تا پیش از بخش آخر لینک را بدهید؛ خالی = همان لینکی که دستورها از جواب پنل می‌خوانند.',
                    subscriptionPlaceholder: 'https://sub.example.com/sub',
                ),
            ]),
            notes: [
                'درخواست‌ها و جای مقدارها در پنل وب، در بخش «دستورهای پنل» تعریف می‌شوند؛ در ربات، بقیه تنظیمات سرور ویرایش می‌شود.',
                'قبل از فروش، «آزمایش کامل» روی همان پنل اجرا می‌شود: یک کاربر آزمایشی ساخته، خوانده، ویرایش، خاموش و روشن و حذف می‌شود. با «بدون آزمایش کامل بفروش» از آن می‌گذرید: فقط اتصال، پکیج‌ها و اعتبار پنل بررسی می‌شود و اشتباه دستورها در اولین خرید یا تمدید یک مشتری معلوم می‌شود. بعد از هر تغییر دستورها، آدرس پنل یا تحویل سرویس، یکی از این دو دوباره لازم است.',
                'سرور کامل فروخته می‌شود (انتخاب اینباند ندارد)؛ مگر پنلی که پکیج می‌فروشد: هر پلن با یکی از پکیج‌های آن جفت می‌شود و هر فروش و تمدید، پکیجی از اعتبار شما در پنل می‌خرد.',
                'تغییر لینک، محدودیت حجم و دستگاه، کانفیگ‌ها، لینک اشتراک و نام کاربری و رمز همان‌قدر کار می‌کنند که دستورها تعریف کرده‌اند.',
            ],
            traits: [self::MARK => 'CP', self::VENDOR => 'تعریف‌شده توسط شما'] + $this->capabilities()->traits(),
        );
    }

    /**
     * What a custom server can do at most: a recipe may give rotation, an IP limit, configs, a user's username and
     * password, a package panel's packages and days added, and a user switched off and on. Inbounds are a package panel's
     * packages alone, so the card says none: a server of a terms panel is sold whole (capabilitiesOf() says it per server).
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(inbounds: false, linkRotation: true, ipLimit: true, configs: true, packages: true, addDays: true, credentials: true, switches: true);
    }

    /**
     * What this server's recipe gives: rotation with a rotate request; an IP limit when the recipe reads it and sends it
     * (limitsDevices()); a traffic limit when it sends it, or its packages set it (limitsTraffic()); configs when it says
     * where they are; its name rule; no link without `user.link`. A recipe that sends or reads only whole days keeps its
     * terms so (`wholeDays`, `wholeDayTerms`). A package panel's recipe sells its packages — its inbounds, any number of
     * them on sale — and adds days with an add-days request; credentials are given where the recipe reads them or makes
     * the secret. It switches a user off and on when it can each way (switches()).
     */
    public function capabilitiesOf(Server $server): Capabilities
    {
        $recipe = Recipe::tryParse($server->meta['recipe'] ?? null);
        if ($recipe === null) {
            return new Capabilities(noLinks: self::NO_LINKS);
        }
        $writes = array_merge(...array_map(static fn(string $key): array => $recipe->request($key)?->placeholders() ?? [], self::TERMS));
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
            switches: self::switches($recipe),
            quota: self::limitsTraffic($recipe),
        );
    }

    /** Whether the server's recipe as it is saved switches a user off and on (switches()). */
    private static function switchedBy(Server $server): bool
    {
        $recipe = Recipe::tryParse($server->meta['recipe'] ?? null);

        return $recipe !== null && self::switches($recipe);
    }

    /** Whether «پرداخت به ازای مصرف» services of any shop — but deleted ones — are on the server. */
    private static function hasMetered(Server $server): bool
    {
        return Subscription::acrossShops()->where('server_id', $server->id)->where('metered', true)->where('status', '!=', SubscriptionStatus::Deleted->value)->exists();
    }

    /** Whether the server's services are frozen, or one of them still is since a freeze that is over. */
    private static function hasFrozen(Server $server): bool
    {
        return $server->isFrozen() || Subscription::acrossShops()->where('server_id', $server->id)->where('status', SubscriptionStatus::Frozen->value)->exists();
    }

    /**
     * Whether `$recipe` switches a user off and on, each way: by its disable (enable) request, else by its update, which
     * CustomProvider::switched() sends with the switch — only while the update sends `{{status}}` or `{{enabled}}`; one
     * that sends neither would leave the user as it was without a word. (A user switched has no term waiting: the update
     * goes, never its on-hold form.)
     */
    private static function switches(Recipe $recipe): bool
    {
        $byUpdate = self::updateSwitches($recipe);

        return ($byUpdate || $recipe->request('disable') !== null) && ($byUpdate || $recipe->request('enable') !== null);
    }

    /**
     * Whether `$recipe`'s update sends the switch as CustomProvider::switched() sends it: `{{status}}` or `{{enabled}}` in
     * a part it writes — in a JSON body, only in a value that holds none of the placeholders a switch leaves out (what
     * the shop did not read of the user: its comment, its Telegram id, a device limit the recipe does not read; a quota
     * or a term of none the recipe sends by leaving it out — a usage service has neither), for such a value is left out
     * whole (Templates::json()).
     */
    private static function updateSwitches(Recipe $recipe): bool
    {
        $update = $recipe->request('update');
        if ($update === null) {
            return false;
        }
        $switch = static fn(string $text): bool => array_intersect(['status', 'enabled'], Templates::names($text)) !== [];
        $texts = [$update->path, ...array_column($update->query, 1), ...array_column($update->headers, 1), ...($update->body === 'json' ? [] : array_column($update->form, 1))];
        foreach ($texts as $text) {
            if (is_string($text) && $switch($text)) {
                return true;
            }
        }
        if ($update->body !== 'json') {
            return false;
        }
        $tree = json_decode($update->json, true, 64);
        $values = is_array($tree) ? [] : [$update->json];
        if (is_array($tree)) {
            array_walk_recursive($tree, static function (mixed $value) use (&$values): void {
                if (is_string($value)) {
                    $values[] = $value;
                }
            });
        }
        foreach ($values as $value) {
            if ($switch($value) && !self::leftOut(Templates::names($value), $recipe)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one of `$names` is left out of a switch's update by `$recipe` (CustomProvider::switched()'s unknowns, and a
     * "no limit" it sends by leaving the key out).
     *
     * @param list<string> $names
     */
    private static function leftOut(array $names, Recipe $recipe): bool
    {
        foreach ($names as $name) {
            if (in_array($name, ['comment', 'telegram_id'], true)
                || ($name === 'ip_limit' && $recipe->user->ipLimit === null)
                || (str_starts_with($name, 'traffic_') && $recipe->values->unlimitedTraffic === Absent::Omit)
                || (str_starts_with($name, 'expire_') && $recipe->values->neverExpires === Absent::Omit)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$recipe` keeps a user's device limit: it reads it (`user.ip_limit`) and every request that sets a user's
     * terms — create and update, and their on-hold forms when it has them — sends `{{ip_limit}}`, so «کاربر اضافه»,
     * which goes by an update, changes it on the panel.
     */
    public static function limitsDevices(Recipe $recipe): bool
    {
        return $recipe->user->ipLimit !== null && self::termsSend($recipe, ['ip_limit']);
    }

    /**
     * Whether `$recipe`'s panel is told a user's traffic limit: a package panel's sets it itself, by the package; any
     * other is sent it, in whatever unit, by every request that sets a user's terms (termsSend()) — a create without it
     * makes a user of no limit, an update without it leaves the one before. (Where the limit is read back every recipe
     * says: UserMap.)
     */
    private static function limitsTraffic(Recipe $recipe): bool
    {
        return $recipe->sellsPackages() || self::termsSend($recipe, array_keys(Vars::TRAFFIC));
    }

    /**
     * Whether every request of `$recipe` that sets a user's terms (TERMS) sends one of the placeholders `$names`; one it
     * has not is asked nothing.
     *
     * @param list<string> $names
     */
    private static function termsSend(Recipe $recipe, array $names): bool
    {
        foreach (self::TERMS as $key) {
            $request = $recipe->request($key);
            if ($request !== null && array_intersect($names, $request->placeholders()) === []) {
                return false;
            }
        }

        return true;
    }

    public function problemOf(Server $server): ?string
    {
        $recipe = Recipe::tryParse($server->meta['recipe'] ?? null);
        if ($recipe === null) {
            return self::INCOMPLETE;
        }
        // What a pass, or the choice to sell without one, is kept for: the recipe read once.
        $now = CustomPass::fingerprint($recipe, $server->base_url, $server->delivery());

        return CustomPass::keeps($server, $now) || CustomWaiver::kept($server->meta[CustomWaiver::META] ?? null, $now) !== null ? null : self::UNTRIED;
    }

    public function passed(Server $server): bool
    {
        return CustomPass::holds($server);
    }

    public function soldUntriedSince(Server $server): ?string
    {
        return CustomWaiver::standing($server)['at'] ?? null;
    }

    /**
     * What a save keeps beside the form: the pass of a test run it sends (`recipe_pass`), or the choice to sell without
     * one (`sell_untried`) — the one or the other, of what the save keeps (the recipe, the address, the delivery). A pass
     * of anything else is refused; without one, the pass the server had stays (no longer matching once any of the three
     * changed). A pass of what is saved sells the server: no choice is kept beside it. A recipe that would stop
     * switching a user off and on is refused while the server has «پرداخت به ازای مصرف» services (SWITCH_KEPT) or frozen
     * ones (SWITCH_FROZEN).
     */
    public function besideForm(array $input, array $columns, ?Server $saved, ?\Closure $reach = null, ?string $by = null): array
    {
        $meta = is_array($columns['meta'] ?? null) ? $columns['meta'] : [];
        $recipe = Recipe::tryParse($meta['recipe'] ?? null);
        if ($saved !== null && !($recipe !== null && self::switches($recipe)) && self::switchedBy($saved)) {
            $needed = self::hasMetered($saved) ? self::SWITCH_KEPT : (self::hasFrozen($saved) ? self::SWITCH_FROZEN : null);
            if ($needed !== null) {
                throw ValidationException::on('recipe', $needed);
            }
        }
        $fingerprint = $recipe === null ? null : CustomPass::fingerprint($recipe, (string) ($columns['base_url'] ?? ''), Delivery::of($meta['delivery'] ?? null));
        $token = Input::text($input, 'recipe_pass');
        if ($token !== '' && ($fingerprint === null || !$this->passes->verify($token, $fingerprint))) {
            throw ValidationException::on('recipe_pass', self::PASS_REFUSED);
        }
        $sent = isset($input['sell_untried']) ? Input::switch($input, 'sell_untried') : null;
        $pass = $token !== '' ? $fingerprint : $saved?->meta[CustomPass::META] ?? null;
        if (!is_string($pass)) {
            return $this->untried($sent, $columns, $fingerprint, $saved, $reach, $by);
        }

        return [CustomPass::META => $pass] + ($fingerprint !== null && hash_equals($pass, $fingerprint) ? [] : $this->untried($sent, $columns, $fingerprint, $saved, $reach, $by));
    }

    /**
     * The choice to sell without a test run a save keeps (CustomWaiver), for a server no pass sells, by what was sent
     * (`sell_untried`): true, one of what is saved stays while the panel is reached as before (CustomWaiver::sameWay():
     * no check again), else the read-only checks run on the form's credentials through `$reach` and, all passed, it is
     * `$by`'s now (with the credit they read, PanelBalances); false, none; left out (null: the bot's save), the
     * one kept stays while it is of what is saved. One of anything else is dropped: it never comes back with what it was of.
     *
     * @param array<string, mixed> $columns
     * @param (\Closure(Server): ProviderInterface)|null $reach
     * @return array<string, mixed>
     * @throws ValidationException on `sell_untried`: a check failed
     */
    private function untried(?bool $sent, array $columns, ?string $fingerprint, ?Server $saved, ?\Closure $reach, ?string $by): array
    {
        if ($fingerprint === null || $sent === false) {
            return [];
        }
        $kept = CustomWaiver::kept($saved?->meta[CustomWaiver::META] ?? null, $fingerprint);
        if ($sent === null) {
            return $kept === null ? [] : [CustomWaiver::META => $kept];
        }
        $draft = new Server($columns + ['driver' => self::KEY]);
        if ($kept !== null && $saved !== null && CustomWaiver::sameWay($draft, $saved)) {
            return [CustomWaiver::META => $kept];
        }
        $panel = $reach === null ? null : $reach($draft);
        if (!$panel instanceof CustomProvider) {
            throw new \LogicException('A choice to sell without a test run needs the panel of what is saved.');
        }
        $balance = CustomWaiver::check($panel);

        // The credit just read is kept as the sync keeps it: a blocked account does not sell until it is paid.
        return [CustomWaiver::META => CustomWaiver::of($fingerprint, $by)] + ($balance === null ? [] : [PanelBalances::META => $balance + ['read_at' => now()->toIso8601String()]]);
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
