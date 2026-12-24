<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Trial;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Providers\Drivers\Custom\CustomApiException;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\CustomProvider;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\UserReading;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PackageTerms;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Providers\Support\PanelHttp;
use App\Support\Input;
use App\Support\Persian;
use Psr\Log\LoggerInterface;

/**
 * «آزمایش کامل»: a «پنل سفارشی» draft run on its panel step by step, one request each — sign in, make a test user, read
 * it, change it and read it, switch it off and on and read it each time, reset, rotate (and read) and list when the
 * recipe can, delete it and read it gone —, each step's request and answer kept to show (secrets masked, a user's
 * password among them in what was read). A package panel's draft (Recipe::sellsPackages()) reads its packages first and
 * makes the test user on the one the owner picked — a real purchase, the cost confirmed —, changes its details and adds
 * a day when the recipe can, and buys the package once more (the renewal) before it is switched off and on: one create
 * and one renewal bought, never more. A failed step stops the run; the test user, once made (or maybe made: a create
 * whose answer never came, or came but not as the recipe says), is deleted whatever happened — one not surely made read
 * first, and deleted only when there —, and a delete that failed says so. Something no step expects (a bug) deletes it
 * too before the failure goes on. Every step passed: the pass (CustomPass) the save takes as `recipe_pass`. Nothing is
 * saved. One run every TRIAL_SECONDS per admin.
 *
 * A run ends within STEPS_SECONDS and CLEANUP_SECONDS together — under the cut of about 100 seconds a proxy in front of
 * the shop may make, so its answer and its pass reach the owner: its steps share STEPS_SECONDS — a request is given what
 * time is left as its timeout, and none is sent once it is gone (the step fails) —, the test user's delete (and the read
 * of it gone) another CLEANUP_SECONDS of its own, so the clean-up runs however long the steps took.
 */
final class CustomTrial
{
    /** The least time between two runs of one admin. */
    public const TRIAL_SECONDS = 10;

    /** The longest a run's steps take, the test user's delete aside. */
    public const STEPS_SECONDS = 60;

    /** The longest the test user's delete (and the read of it gone) takes, after the steps. */
    public const CLEANUP_SECONDS = 25;

    /** The time limit a run's request is given (LongRunning): past both its budgets. */
    public const TIME_LIMIT = self::STEPS_SECONDS + self::CLEANUP_SECONDS + 60;

    /** A package panel's run refused without the package to buy or the cost confirmed. */
    public const COST = 'آزمایش کامل یک پکیج واقعی می‌خرد و یک بار تمدیدش می‌کند؛ پکیج را انتخاب و هزینه را تایید کنید.';

    /** The steps only a package panel's run has. */
    private const PACKAGE_STEPS = ['packages', 'add_days', 'get_extended', 'renew', 'get_renewed'];

    /** The steps only a terms panel's run has: a package sets a user's traffic. */
    private const TERMS_STEPS = ['reset'];

    private const GIB = 1024 ** 3;
    private const DAY = 86400;

    /** How far a quota read back may be from the one sent: a panel may round to its own unit. */
    private const QUOTA_SLACK = 0.01;

    /** How far a deadline read back may be from the one sent: a panel may keep whole days. */
    private const DEADLINE_SLACK = self::DAY + 120;

    /**
     * The least an end sent a day on must have moved: DEADLINE_SLACK alone takes one that stayed, and one counted in days
     * left drifts with the clock.
     */
    private const DEADLINE_MOVED = self::DAY / 2;

    public function __construct(
        private readonly ServerService $servers,
        private readonly CustomDriver $driver,
        private readonly CustomPass $passes,
        private readonly PanelHttp $http,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Run the draft `$input` (the server form, as `POST /servers/test` takes it; for a package panel's recipe, the
     * package to buy, `package`, and `confirm_cost`) as `$admin`.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, test_user: string|null, steps: list<array<string, mixed>>, pass: string|null}
     * @throws ValidationException for a form refused, one of another connector, or a package panel's without its package or the cost confirmed
     * @throws TooManyAttemptsException within TRIAL_SECONDS of the admin's last run
     */
    public function run(array $input, string $admin): array
    {
        if (($input['driver'] ?? null) !== CustomDriver::KEY) {
            throw ValidationException::on('driver', 'آزمایش کامل فقط برای پنل سفارشی است.');
        }
        $server = $this->servers->draft($input);
        $recipe = Recipe::parse($server->meta['recipe'] ?? null);
        $package = $recipe->sellsPackages() ? self::package($input) : null;
        // A form refused costs no run: the wait counts from a run that reaches the panel.
        $wait = $this->limiter->attempt([['custom-panel-trial|' . $admin, 1, self::TRIAL_SECONDS]]);
        if ($wait > 0) {
            throw new TooManyAttemptsException(sprintf('آزمایش کامل همین حالا اجرا شد؛ %s ثانیه دیگر دوباره امتحان کنید.', Persian::digits((string) $wait)), $wait);
        }
        $provider = $this->driver->connectWith($server, $this->http, $recipe);
        $steps = new Steps();
        $steps->watch($provider->client());

        $name = $this->walk($provider, $recipe, $server->delivery(), $steps, $package);
        $pass = null;
        if (!$steps->failed()) {
            $pass = $this->passes->token(CustomPass::fingerprint($recipe, $server->base_url, $server->delivery()));
        }
        $this->logger->info('A custom panel at {host} was tried in full: {result}', ['host' => parse_url($server->base_url, PHP_URL_HOST), 'result' => $pass !== null ? 'passed' : 'failed']);

        return ['ok' => !$steps->failed(), 'test_user' => $name, 'steps' => $steps->all(), 'pass' => $pass];
    }

    /**
     * The package a package panel's run buys (`package`), its cost confirmed (`confirm_cost` true).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    private static function package(array $input): string
    {
        $package = Input::text($input, 'package');
        if ($package === '') {
            throw ValidationException::on('package', self::COST);
        }
        if (($input['confirm_cost'] ?? null) !== true) {
            throw ValidationException::on('confirm_cost', self::COST);
        }

        return $package;
    }

    /**
     * Every step, in order, until one fails; then the test user's delete, if it was made. The test user's name, or null
     * when none was made. `$package` is the package a package panel's run buys; null for a terms panel's.
     */
    private function walk(CustomProvider $provider, Recipe $recipe, Delivery $delivery, Steps $steps, ?string $package): ?string
    {
        $name = $provider->fresh('amotest', 3);
        $ipLimit = CustomDriver::limitsDevices($recipe);
        // A package panel's user is made on its package, its terms the package's: only its details are sent.
        $first = $package !== null
            ? new ClientSpec(name: $name, comment: 'AmoBot test')
            : new ClientSpec(name: $name, totalBytes: self::GIB, expiry: Expiry::at(self::from(self::DAY)), ipLimit: $ipLimit ? 1 : 0, comment: 'AmoBot test');
        $second = $package !== null
            ? new ClientSpec(name: $name, comment: 'AmoBot test 2')
            : new ClientSpec(name: $name, totalBytes: 2 * self::GIB, expiry: Expiry::at(self::from(2 * self::DAY)), ipLimit: $ipLimit ? 2 : 0, comment: 'AmoBot test');
        $configsStep = $delivery->configs() && $recipe->user->configsPath === null && $recipe->request('configs') !== null;
        // A package panel's recipe may have no update («ویرایش مشخصات»); a terms panel's always has one.
        $updates = $recipe->request('update') !== null;
        $addsDays = $recipe->request('add_days') !== null;
        /** @var UserReading|null $user */
        $user = null;
        /** @var list<string>|null $configs The configs request's links, once its step read them */
        $configs = null;
        /** @var PackageTerms|null $terms The package's, once the catalogue was read */
        $terms = null;
        /** @var string|null $secret The secret the last create or rotation sent: the test user's password where the panel shows none */
        $secret = null;
        // Whether the test user is (or may be) on the panel, whether it ever was, and whether its create surely made it.
        $made = false;
        $created = false;
        $sure = false;

        $plan = [
            'login' => $recipe->auth->mode === Auth::LOGIN ? static function () use ($provider): array {
                $session = $provider->client()->signIn();

                return ['session' => $session['kind']];
            } : null,
            'packages' => static function () use ($provider, $package, &$terms): array {
                $packages = $provider->packages();
                $read = ['count' => count($packages), 'packages' => array_map(Steps::package(...), $packages)];
                $terms = self::chosen($packages, (string) $package, $read);

                return $read;
            },
            'create' => static function () use ($provider, $first, $package, &$made, &$created, &$sure, &$secret): ?array {
                try {
                    $secret = $provider->create($first, $package);
                } catch (ProviderException $e) {
                    $made = $created = $e->mayHaveBeenDone() || self::answeredOtherwise($e);

                    throw $e;
                }
                $made = $created = $sure = true;

                return null;
            },
            'get' => function () use ($provider, $first, $delivery, $ipLimit, $package, &$terms, &$user, &$secret): array {
                $user = $this->found($provider, $first->name, $secret);
                $recipe = $provider->recipe();
                if ($recipe->user->id !== null && trim((string) $user->id) === '') {
                    throw new StepFailed('شناسه کاربر آزمایشی خوانده نشد، اما دستورها جای آن را گفته‌اند؛ «خواندن جواب › شناسه کاربر» را بررسی کنید.');
                }
                if ($recipe->user->secondId !== null && trim((string) $user->secondId) === '') {
                    throw new StepFailed('شناسه دوم کاربر آزمایشی خوانده نشد، اما دستورها جای آن را گفته‌اند؛ «خواندن جواب › شناسه دوم» را بررسی کنید.');
                }
                if (($user->read['ended'] ?? null) === true) {
                    throw new StepFailed('کاربر آزمایشی تازه ساخته شده تمام شده خوانده شد؛ «خواندن جواب › تمام شده» را بررسی کنید.');
                }
                if ($package !== null) {
                    self::packaged($user, $terms ?? throw new StepFailed('پکیج آزمایش خوانده نشده است.'));
                } else {
                    self::terms($user, self::GIB, (int) $first->expiry->deadline()?->getTimestamp());
                }
                self::switch($user, true);
                self::delivered($user, $recipe->user->configsPath, $recipe->request('configs') !== null, $delivery);
                if ($ipLimit && $user->client->ipLimit !== 1) {
                    throw new StepFailed('تعداد کاربر هم‌زمان کاربر آزمایشی 1 فرستاده شد اما چیز دیگری خوانده شد؛ «خواندن جواب › تعداد کاربر هم‌زمان» را بررسی کنید.');
                }

                return Steps::user($user);
            },
            'configs' => $configsStep ? static function () use ($provider, $first, &$user, &$configs): array {
                $configs = $provider->configs($first->name, $user?->id, $user?->secondId);
                if ($configs === []) {
                    throw new StepFailed('جواب درخواست خواندن کانفیگ‌ها کانفیگی نداشت؛ «خواندن جواب › جای کانفیگ‌ها در جواب» را بررسی کنید.');
                }

                return ['configs' => $configs];
            } : null,
            'update' => $updates ? static function () use ($provider, $second, &$user): ?array {
                $provider->update($second, $user?->id, $user?->secondId);

                return null;
            } : null,
            'get_updated' => $updates ? function () use ($provider, $second, $ipLimit, $package, &$user, &$secret): array {
                $before = $user?->client->expiry->deadline()?->getTimestamp();
                $user = $this->found($provider, $second->name, $secret);
                // A package panel's update changes details alone: the user there, switched on, is all there is to hold.
                if ($package === null) {
                    self::terms($user, 2 * self::GIB, (int) $second->expiry->deadline()?->getTimestamp());
                    if (!self::moved($user, $before)) {
                        throw new StepFailed('ویرایش یک روز به زمان کاربر آزمایشی اضافه می‌کرد، اما انقضایش جلو نرفت؛ مقدار انقضا در درخواست «ویرایش کاربر» را بررسی کنید.');
                    }
                }
                self::switch($user, true);
                if ($ipLimit && $user->client->ipLimit !== 2) {
                    throw new StepFailed('تعداد کاربر هم‌زمان کاربر آزمایشی با ویرایش 2 فرستاده شد اما چیز دیگری خوانده شد؛ درخواست «ویرایش کاربر» و «خواندن جواب › تعداد کاربر هم‌زمان» را بررسی کنید.');
                }

                return Steps::user($user);
            } : null,
            'add_days' => $addsDays ? static function () use ($provider, $name, &$user): ?array {
                $provider->extend($name, $user?->id, $user?->secondId, 1);

                return null;
            } : null,
            'get_extended' => $addsDays ? function () use ($provider, $name, &$user, &$secret): array {
                $before = $user?->client->expiry->deadline()?->getTimestamp();
                $user = $this->found($provider, $name, $secret);
                self::extended($user, $before);

                return Steps::user($user);
            } : null,
            'renew' => static function () use ($provider, $name, $package, &$user): ?array {
                $provider->renew($name, $user?->id, $user?->secondId, (string) $package);

                return null;
            },
            'get_renewed' => function () use ($provider, $name, &$user, &$secret): array {
                // The panel may queue the package behind the one in use: what it shows of the terms is not held.
                $user = $this->found($provider, $name, $secret);
                self::switch($user, true);

                return Steps::user($user);
            },
            'disable' => static function () use ($provider, &$user): ?array {
                $provider->switched($user ?? throw new StepFailed('کاربر آزمایشی خوانده نشده است.'), false);

                return null;
            },
            'get_disabled' => function () use ($provider, $name, &$user, &$secret): array {
                $user = $this->found($provider, $name, $secret);
                self::switch($user, false);

                return Steps::user($user);
            },
            'enable' => static function () use ($provider, &$user): ?array {
                $provider->switched($user ?? throw new StepFailed('کاربر آزمایشی خوانده نشده است.'), true);

                return null;
            },
            'get_enabled' => function () use ($provider, $name, &$user, &$secret): array {
                $user = $this->found($provider, $name, $secret);
                self::switch($user, true);

                return Steps::user($user);
            },
            'reset' => $recipe->request('reset') !== null ? static function () use ($provider, $name, &$user): ?array {
                $provider->reset($name, $user?->id, $user?->secondId);

                return null;
            } : null,
            'rotate' => $recipe->request('rotate') !== null ? static function () use ($provider, $name, &$user, &$secret): ?array {
                // A rotation that sends no secret leaves the password the shop keeps as it was.
                $secret = $provider->rotate($name, $user?->id, $user?->secondId) ?? $secret;

                return null;
            } : null,
            'get_rotated' => $recipe->request('rotate') !== null ? function () use ($provider, $name, $delivery, &$user, &$configs, &$secret): array {
                $before = $user;
                $user = $this->found($provider, $name, $secret);
                $map = $provider->recipe()->user;
                // What the customer is handed: the link where the recipe reads one, else the configs — get's, or the
                // configs request's, read again now against what its step read — (null: neither read); and, for a
                // delivery of them, the username and password: a rotation changes one of the two at least.
                $again = $map->linkPath === null && $map->configsPath === null && $configs !== null ? $provider->configs($name, $user->id, $user->secondId) : null;
                $handed = match (true) {
                    $map->linkPath !== null => $user->client->subscriptionUrl === $before?->client->subscriptionUrl,
                    $map->configsPath !== null => self::sameConfigs($before->configs ?? [], $user->configs ?? []),
                    $again !== null => self::sameConfigs($configs ?? [], $again),
                    default => null,
                };
                $kept = $delivery->credentials()
                    ? ($handed ?? true) && self::sameCredentials($before?->client->credentials, $user->client->credentials)
                    : $handed ?? false;
                if ($kept) {
                    throw new StepFailed('بعد از تغییر لینک، لینک اشتراک، کانفیگ‌ها یا نام کاربری و رمز کاربر آزمایشی همان قبلی ماند؛ درخواست «تغییر لینک» را بررسی کنید.');
                }

                return $again !== null ? ['configs' => $again] + Steps::user($user) : Steps::user($user);
            } : null,
            'list' => $recipe->request('list') !== null ? static function () use ($provider, $name): array {
                ['users' => $users, 'total' => $total] = $provider->listed();
                $holds = array_filter($users, static fn(UserReading $user): bool => strcasecmp($user->client->name, $name) === 0) !== [];
                // A list of fewer users than the total it says need not show the test user: the sync asks for the rest one by one.
                $oneByOne = $total !== null && $total > count($users);
                if (!$holds && !$oneByOne) {
                    throw new StepFailed('کاربر آزمایشی در جواب لیست کاربرها نبود؛ «خواندن جواب › جای کاربرها» را بررسی کنید.');
                }

                return ['count' => count($users), 'total' => $total, 'holds_test_user' => $holds] + ($oneByOne ? ['one_by_one' => true] : []);
            } : null,
            'delete' => static function () use ($provider, $name, &$user, &$made): ?array {
                $provider->remove($name, $user?->id, $user?->secondId);
                $made = false;

                return null;
            },
            'get_deleted' => static function () use ($provider, $name): ?array {
                if ($provider->read($name) !== null) {
                    throw new StepFailed('کاربر آزمایشی بعد از حذف هنوز در پنل هست؛ درخواست «حذف کاربر» را بررسی کنید.');
                }

                return null;
            },
        ];
        $plan = array_diff_key($plan, array_flip($package !== null ? self::TERMS_STEPS : self::PACKAGE_STEPS));

        $stopped = false;
        $provider->client()->until(self::STEPS_SECONDS);
        try {
            foreach ($plan as $step => $do) {
                if ($step === 'delete') {
                    $provider->client()->until(self::CLEANUP_SECONDS);
                }
                if ($stopped && $step === 'delete' && $made) {
                    $this->cleanUp($provider, $name, $user, $sure, $steps);

                    continue;
                }
                if ($stopped || $do === null) {
                    $steps->skip($step);

                    continue;
                }
                if (!$steps->run($step, $do, $step === 'delete' ? sprintf('کاربر آزمایشی %s را در پنل دستی حذف کنید.', $name) : '')) {
                    $stopped = true;
                    // A delete that failed is the clean-up's failure: nothing to delete again.
                    $made = $made && $step !== 'delete';
                }
            }
        } catch (\Throwable $e) {
            // Something no step expects (a bug, a transport's own error): the test user is deleted before it goes on —
            // the first failure is the one that goes on, whatever the clean-up meets.
            if ($made) {
                $provider->client()->until(self::CLEANUP_SECONDS);
                try {
                    $this->cleanUp($provider, $name, $user, $sure, $steps);
                } catch (\Throwable $left) {
                    $this->logger->warning('The test user {name} may be left on its custom panel: its clean-up broke too', ['name' => $name, 'exception' => $left]);
                }
            }

            throw $e;
        }

        return $created ? $name : null;
    }

    /**
     * The test user's delete after a step failed. One its create did not surely make — or whose id or second id the
     * delete needs and no get read — is read first: not there, nothing is deleted; a get that cannot read it leaves a
     * delete by its name to go all the same. A delete that failed says to remove it by hand.
     */
    private function cleanUp(CustomProvider $provider, string $name, ?UserReading $user, bool $sure, Steps $steps): void
    {
        $steps->run('delete', static function () use ($provider, $name, $user, $sure): ?array {
            $id = $user?->id;
            $secondId = $user?->secondId;
            $delete = $provider->recipe()->requests['delete'];
            $unread = ($delete->uses('id') && $id === null) || ($delete->uses('second_id') && $secondId === null);
            if (!$sure || $unread) {
                try {
                    $found = $provider->read($name);
                    if ($found === null) {
                        // Never made, or gone already: nothing to delete.
                        return null;
                    }
                    $id = $found->id;
                    $secondId = $found->secondId;
                } catch (ProviderException $e) {
                    if ($unread) {
                        throw $e;
                    }
                }
            }
            try {
                $provider->remove($name, $id, $secondId);
            } catch (NotFoundException) {
                // Never made after all.
            }

            return null;
        }, sprintf('کاربر آزمایشی %s را در پنل دستی حذف کنید.', $name));
    }

    /**
     * Whether a create that failed so may have made the test user all the same: the panel answered it, but not as the
     * recipe says — a 2xx its `ok` test fails or that is no JSON, a redirect —, so it may have taken it. Not a sign-in
     * answered so on the way: the panel refused the create for its session, and the create was not sent again.
     */
    private static function answeredOtherwise(ProviderException $e): bool
    {
        $status = 0;
        if ($e instanceof CustomApiException || $e instanceof UnexpectedResponseException) {
            $status = $e->httpStatus;
        }

        return $status >= 200 && $status < 400 && !CustomApiException::unsent($e);
    }

    /**
     * Whether configs read after a rotation are the old ones still: the same links, or one of their credentials kept
     * (ClientLink) — a panel may draw random parts on every read, so links that differ alone do not tell.
     *
     * @param list<string> $before
     * @param list<string> $after
     */
    private static function sameConfigs(array $before, array $after): bool
    {
        if ($before === $after) {
            return true;
        }
        $old = ClientLink::find(implode("\n", $before))->credentials ?? [];
        $new = ClientLink::find(implode("\n", $after))->credentials ?? [];

        return array_intersect($old, $new) !== [];
    }

    /** Whether a username and password read after a rotation are the old ones still. */
    private static function sameCredentials(?Credentials $before, ?Credentials $after): bool
    {
        return $before?->username === $after?->username && $before?->password === $after?->password;
    }

    /**
     * The terms of package `$key` in the catalogue `$packages` — none listed, one without a title, or none of that key a
     * failure of the step, shown with what it read (`$read`).
     *
     * @param list<InboundInfo> $packages
     * @param array<string, mixed> $read
     * @throws StepFailed
     */
    private static function chosen(array $packages, string $key, array $read): PackageTerms
    {
        if ($packages === []) {
            throw new StepFailed('جواب «خواندن پکیج‌ها» پکیجی نداشت؛ «خواندن جواب › پکیج‌ها › جای پکیج‌ها» و «شناسه پکیج» را بررسی کنید.', $read);
        }
        $chosen = null;
        foreach ($packages as $inbound) {
            if (($inbound->package->title ?? '') === '') {
                throw new StepFailed(sprintf('نام پکیج %s خوانده نشد؛ «خواندن جواب › پکیج‌ها › نام پکیج» را بررسی کنید.', $inbound->key), $read);
            }
            if ($inbound->key === $key) {
                $chosen = $inbound->package;
            }
        }

        return $chosen ?? throw new StepFailed(sprintf('پکیج %s در جواب «خواندن پکیج‌ها» نبود؛ پکیج آزمایش را از همین فهرست انتخاب کنید.', $key), $read);
    }

    /**
     * The test user as get reads it — with the password `$secret` the run last sent where the panel shows none —; none
     * is a failure of the step.
     *
     * @throws ProviderException|StepFailed
     */
    private function found(CustomProvider $provider, string $name, ?string $secret): UserReading
    {
        $user = $provider->read($name) ?? throw new StepFailed(sprintf('کاربر آزمایشی %s پیدا نشد؛ جواب «خواندن کاربر» یا «خطاها › کاربر پیدا نشد» را بررسی کنید.', $name));

        return $provider->withSecret($user, $secret);
    }

    /**
     * Hold the user's quota and deadline to what was sent: the quota within QUOTA_SLACK, the deadline within a day.
     *
     * @throws StepFailed
     */
    private static function terms(UserReading $user, int $bytes, int $deadline): void
    {
        $read = $user->client->totalBytes;
        if (abs($read - $bytes) > $bytes * self::QUOTA_SLACK) {
            throw new StepFailed(sprintf('حجم %s بایت فرستاده شد اما %s بایت خوانده شد؛ واحد یا جای «حجم» در خواندن جواب، یا مقدار حجم در درخواست را بررسی کنید.', Persian::digits((string) $bytes), Persian::digits((string) $read)));
        }
        $at = $user->client->expiry->deadline()?->getTimestamp();
        if ($at === null || abs($at - $deadline) > self::DEADLINE_SLACK) {
            throw new StepFailed($at === null
                ? 'انقضای کاربر آزمایشی خوانده نشد (بدون انقضا خوانده شد)؛ واحد یا جای «انقضا» در خواندن جواب، یا مقدار انقضا در درخواست را بررسی کنید.'
                : 'انقضایی جز آنچه فرستاده شد خوانده شد؛ واحد یا جای «انقضا» در خواندن جواب، یا مقدار انقضا در درخواست را بررسی کنید.');
        }
    }

    /**
     * Hold a package panel's new user to its package: the package's traffic (within QUOTA_SLACK; 0 none), and an end its
     * days from now (within a day) — none for a package that never ends.
     *
     * @throws StepFailed
     */
    private static function packaged(UserReading $user, PackageTerms $package): void
    {
        $read = $user->client->totalBytes;
        if (abs($read - $package->totalBytes) > $package->totalBytes * self::QUOTA_SLACK) {
            throw new StepFailed(sprintf('حجم پکیج %s بایت است اما %s بایت برای کاربر آزمایشی خوانده شد؛ واحد یا جای «حجم» در خواندن جواب، یا «حجم پکیج» در جواب پکیج‌ها را بررسی کنید.', Persian::digits((string) $package->totalBytes), Persian::digits((string) $read)));
        }
        $at = $user->client->expiry->deadline()?->getTimestamp();
        if ($package->days === 0) {
            if ($at !== null) {
                throw new StepFailed('پکیج پایانی ندارد اما برای کاربر آزمایشی انقضا خوانده شد؛ «روزهای پکیج» در جواب پکیج‌ها یا «انقضا» در خواندن جواب را بررسی کنید.');
            }

            return;
        }
        if ($at === null || abs($at - (now()->getTimestamp() + $package->days * self::DAY)) > self::DEADLINE_SLACK) {
            throw new StepFailed($at === null
                ? 'انقضای کاربر آزمایشی خوانده نشد (بدون انقضا خوانده شد)؛ واحد یا جای «انقضا» در خواندن جواب را بررسی کنید.'
                : sprintf('پکیج %s روزه است اما انقضای دیگری برای کاربر آزمایشی خوانده شد؛ واحد یا جای «انقضا» در خواندن جواب، یا «روزهای پکیج» در جواب پکیج‌ها را بررسی کنید.', Persian::digits((string) $package->days)));
        }
    }

    /** Whether the user's end is later than `$before` (read before it was sent a day on), DEADLINE_MOVED at least. */
    private static function moved(UserReading $user, ?int $before): bool
    {
        return (int) $user->client->expiry->deadline()?->getTimestamp() - (int) $before >= self::DEADLINE_MOVED;
    }

    /**
     * Hold a user given a day to an end a day past `$before` (within a day, and moved()): none to move for a user that
     * never ended.
     *
     * @throws StepFailed
     */
    private static function extended(UserReading $user, ?int $before): void
    {
        if ($before === null) {
            return;
        }
        $at = $user->client->expiry->deadline()?->getTimestamp();
        if ($at === null || !self::moved($user, $before) || abs($at - ($before + self::DAY)) > self::DEADLINE_SLACK) {
            throw new StepFailed('یک روز افزوده شد، اما انقضای کاربر آزمایشی یک روز جلو نرفت؛ درخواست «افزودن روز» و «خواندن جواب › انقضا» را بررسی کنید.');
        }
    }

    /**
     * Hold the user to what «تحویل سرویس» hands over: the link, the configs (get's, else the configs request's —
     * `$configsPath` and `$configsRequest` say which the recipe has), the username and password.
     *
     * @throws StepFailed
     */
    private static function delivered(UserReading $user, ?string $configsPath, bool $configsRequest, Delivery $delivery): void
    {
        if ($delivery->link() && $user->client->subscriptionUrl === null) {
            throw new StepFailed('لینک اشتراک کاربر آزمایشی خوانده نشد، اما «تحویل سرویس» این سرور لینک اشتراک دارد؛ «خواندن جواب › لینک اشتراک» را بررسی کنید.');
        }
        if ($delivery->configs() && $configsPath !== null && ($user->configs ?? []) === []) {
            throw new StepFailed('کانفیگی برای کاربر آزمایشی خوانده نشد، اما «تحویل سرویس» این سرور کانفیگ دارد؛ «خواندن جواب › کانفیگ‌ها» را بررسی کنید.');
        }
        if ($delivery->configs() && $configsPath === null && !$configsRequest) {
            throw new StepFailed('«تحویل سرویس» این سرور کانفیگ دارد، اما دستورها جای کانفیگ‌ها را نگفته‌اند (خواندن جواب › کانفیگ‌ها، یا درخواست خواندن کانفیگ‌ها).');
        }
        if (!$delivery->credentials()) {
            return;
        }
        $credentials = $user->client->credentials;
        if (($credentials->username ?? '') === '') {
            throw new StepFailed('نام کاربری کاربر آزمایشی خوانده نشد، اما «تحویل سرویس» این سرور نام کاربری و رمز دارد؛ «خواندن جواب › نام کاربری و رمز» را بررسی کنید.');
        }
        if (($credentials->password ?? '') === '') {
            throw new StepFailed('رمز کاربر آزمایشی خوانده نشد و دستورها رمزی هم برایش نساختند، اما «تحویل سرویس» این سرور نام کاربری و رمز دارد؛ «خواندن جواب › نام کاربری و رمز › رمز» یا «رمز کاربرها» را بررسی کنید.');
        }
    }

    /** @throws StepFailed */
    private static function switch(UserReading $user, bool $on): void
    {
        if ($user->client->enabled !== $on) {
            throw new StepFailed($on
                ? 'کاربر آزمایشی روشن خوانده نشد؛ «خواندن جواب › روشن بودن» یا مقدار وضعیت در درخواست را بررسی کنید.'
                : 'کاربر آزمایشی بعد از خاموش کردن خاموش خوانده نشد؛ درخواست خاموش کردن (یا ویرایش با وضعیت خاموش) و «خواندن جواب › روشن بودن» را بررسی کنید.');
        }
    }

    /** `$seconds` from now. */
    private static function from(int $seconds): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . (now()->getTimestamp() + $seconds));
    }
}
