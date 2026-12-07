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
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Providers\Support\PanelHttp;
use App\Support\Persian;
use Psr\Log\LoggerInterface;

/**
 * «آزمایش کامل»: a «پنل سفارشی» draft run on its panel step by step, one request each — sign in, make a test user, read
 * it, change it and read it, switch it off and on and read it each time, reset, rotate (and read) and list when the
 * recipe can, delete it and read it gone —, each step's request and answer kept to show (secrets masked). A failed step
 * stops the run; the test user, once made (or maybe made: a create whose answer never came, or came but not as the
 * recipe says), is deleted whatever happened — one not surely made read first, and deleted only when there —, and a
 * delete that failed says so. Something no step expects (a bug) deletes it too before the failure goes on. Every step
 * passed: the pass (CustomPass) the save takes as `recipe_pass`. Nothing is saved. One run every TRIAL_SECONDS per admin.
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

    private const GIB = 1024 ** 3;
    private const DAY = 86400;

    /** How far a quota read back may be from the one sent: a panel may round to its own unit. */
    private const QUOTA_SLACK = 0.01;

    /** How far a deadline read back may be from the one sent: a panel may keep whole days. */
    private const DEADLINE_SLACK = self::DAY + 120;

    public function __construct(
        private readonly ServerService $servers,
        private readonly CustomDriver $driver,
        private readonly CustomPass $passes,
        private readonly PanelHttp $http,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Run the draft `$input` (the server form, as `POST /servers/test` takes it) as `$admin`.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, test_user: string|null, steps: list<array<string, mixed>>, pass: string|null}
     * @throws ValidationException for a form refused, or one of another connector
     * @throws TooManyAttemptsException within TRIAL_SECONDS of the admin's last run
     */
    public function run(array $input, string $admin): array
    {
        if (($input['driver'] ?? null) !== CustomDriver::KEY) {
            throw ValidationException::on('driver', 'آزمایش کامل فقط برای پنل سفارشی است.');
        }
        $server = $this->servers->draft($input);
        $recipe = Recipe::parse($server->meta['recipe'] ?? null);
        // A form refused costs no run: the wait counts from a run that reaches the panel.
        $wait = $this->limiter->attempt([['custom-panel-trial|' . $admin, 1, self::TRIAL_SECONDS]]);
        if ($wait > 0) {
            throw new TooManyAttemptsException(sprintf('آزمایش کامل همین حالا اجرا شد؛ %s ثانیه دیگر دوباره امتحان کنید.', Persian::digits((string) $wait)), $wait);
        }
        $provider = $this->driver->connectWith($server, $this->http, $recipe);
        $steps = new Steps();
        $steps->watch($provider->client());

        $name = $this->walk($provider, $recipe, $server->delivery(), $steps);
        $pass = null;
        if (!$steps->failed()) {
            $pass = $this->passes->token(CustomPass::fingerprint($recipe, $server->base_url, $server->delivery()));
        }
        $this->logger->info('A custom panel at {host} was tried in full: {result}', ['host' => parse_url($server->base_url, PHP_URL_HOST), 'result' => $pass !== null ? 'passed' : 'failed']);

        return ['ok' => !$steps->failed(), 'test_user' => $name, 'steps' => $steps->all(), 'pass' => $pass];
    }

    /**
     * Every step, in order, until one fails; then the test user's delete, if it was made. The test user's name, or null
     * when none was made.
     */
    private function walk(CustomProvider $provider, Recipe $recipe, Delivery $delivery, Steps $steps): ?string
    {
        $name = $provider->fresh('amotest', 3);
        $ipLimit = CustomDriver::limitsDevices($recipe);
        $first = new ClientSpec(name: $name, totalBytes: self::GIB, expiry: Expiry::at(self::from(self::DAY)), ipLimit: $ipLimit ? 1 : 0, comment: 'AmoBot test');
        $second = new ClientSpec(name: $name, totalBytes: 2 * self::GIB, expiry: Expiry::at(self::from(2 * self::DAY)), ipLimit: $ipLimit ? 2 : 0, comment: 'AmoBot test');
        $configsStep = $delivery->configs() && $recipe->user->configsPath === null && $recipe->request('configs') !== null;
        /** @var UserReading|null $user */
        $user = null;
        /** @var list<string>|null $configs The configs request's links, once its step read them */
        $configs = null;
        // Whether the test user is (or may be) on the panel, whether it ever was, and whether its create surely made it.
        $made = false;
        $created = false;
        $sure = false;

        $plan = [
            'login' => $recipe->auth->mode === Auth::LOGIN ? static function () use ($provider): array {
                $session = $provider->client()->signIn();

                return ['session' => $session['kind']];
            } : null,
            'create' => static function () use ($provider, $first, &$made, &$created, &$sure): ?array {
                try {
                    $provider->create($first);
                } catch (ProviderException $e) {
                    $made = $created = $e->mayHaveBeenDone() || self::answeredOtherwise($e);

                    throw $e;
                }
                $made = $created = $sure = true;

                return null;
            },
            'get' => function () use ($provider, $first, $delivery, $ipLimit, &$user): array {
                $user = $this->found($provider, $first->name);
                $recipe = $provider->recipe();
                if ($recipe->user->id !== null && trim((string) $user->id) === '') {
                    throw new StepFailed('شناسه کاربر آزمایشی خوانده نشد، اما دستورها جای آن را گفته‌اند؛ «خواندن جواب › شناسه کاربر» را بررسی کنید.');
                }
                self::terms($user, self::GIB, (int) $first->expiry->deadline()?->getTimestamp());
                self::switch($user, true);
                if ($delivery->link() && $user->client->subscriptionUrl === null) {
                    throw new StepFailed('لینک اشتراک کاربر آزمایشی خوانده نشد، اما «تحویل سرویس» این سرور لینک اشتراک دارد؛ «خواندن جواب › لینک اشتراک» را بررسی کنید.');
                }
                if ($delivery->configs() && $recipe->user->configsPath !== null && ($user->configs ?? []) === []) {
                    throw new StepFailed('کانفیگی برای کاربر آزمایشی خوانده نشد، اما «تحویل سرویس» این سرور کانفیگ دارد؛ «خواندن جواب › کانفیگ‌ها» را بررسی کنید.');
                }
                if ($delivery->configs() && $recipe->user->configsPath === null && $recipe->request('configs') === null) {
                    throw new StepFailed('«تحویل سرویس» این سرور کانفیگ دارد، اما دستورها جای کانفیگ‌ها را نگفته‌اند (خواندن جواب › کانفیگ‌ها، یا درخواست خواندن کانفیگ‌ها).');
                }
                if ($ipLimit && $user->client->ipLimit !== 1) {
                    throw new StepFailed('تعداد کاربر هم‌زمان کاربر آزمایشی 1 فرستاده شد اما چیز دیگری خوانده شد؛ «خواندن جواب › تعداد کاربر هم‌زمان» را بررسی کنید.');
                }

                return $user->read;
            },
            'configs' => $configsStep ? static function () use ($provider, $first, &$user, &$configs): array {
                $configs = $provider->configs($first->name, $user?->id);
                if ($configs === []) {
                    throw new StepFailed('جواب درخواست خواندن کانفیگ‌ها کانفیگی نداشت؛ «خواندن جواب › جای کانفیگ‌ها در جواب» را بررسی کنید.');
                }

                return ['configs' => $configs];
            } : null,
            'update' => static function () use ($provider, $second, &$user): ?array {
                $provider->update($second, $user?->id);

                return null;
            },
            'get_updated' => function () use ($provider, $second, $ipLimit, &$user): array {
                $user = $this->found($provider, $second->name);
                self::terms($user, 2 * self::GIB, (int) $second->expiry->deadline()?->getTimestamp());
                self::switch($user, true);
                if ($ipLimit && $user->client->ipLimit !== 2) {
                    throw new StepFailed('تعداد کاربر هم‌زمان کاربر آزمایشی با ویرایش 2 فرستاده شد اما چیز دیگری خوانده شد؛ درخواست «ویرایش کاربر» و «خواندن جواب › تعداد کاربر هم‌زمان» را بررسی کنید.');
                }

                return $user->read;
            },
            'disable' => static function () use ($provider, &$user): ?array {
                $provider->switched($user ?? throw new StepFailed('کاربر آزمایشی خوانده نشده است.'), false);

                return null;
            },
            'get_disabled' => function () use ($provider, $name, &$user): array {
                $user = $this->found($provider, $name);
                self::switch($user, false);

                return $user->read;
            },
            'enable' => static function () use ($provider, &$user): ?array {
                $provider->switched($user ?? throw new StepFailed('کاربر آزمایشی خوانده نشده است.'), true);

                return null;
            },
            'get_enabled' => function () use ($provider, $name, &$user): array {
                $user = $this->found($provider, $name);
                self::switch($user, true);

                return $user->read;
            },
            'reset' => $recipe->request('reset') !== null ? static function () use ($provider, $name, &$user): ?array {
                $provider->reset($name, $user?->id);

                return null;
            } : null,
            'rotate' => $recipe->request('rotate') !== null ? static function () use ($provider, $name, &$user): ?array {
                $provider->rotate($name, $user?->id);

                return null;
            } : null,
            'get_rotated' => $recipe->request('rotate') !== null ? function () use ($provider, $name, &$user, &$configs): array {
                $before = $user;
                $user = $this->found($provider, $name);
                $map = $provider->recipe()->user;
                // What the customer is handed: the link where the recipe reads one, else the configs — get's, or the
                // configs request's, read again now against what its step read.
                $again = $map->linkPath === null && $map->configsPath === null && $configs !== null ? $provider->configs($name, $user->id) : null;
                $kept = match (true) {
                    $map->linkPath !== null => $user->client->subscriptionUrl === $before?->client->subscriptionUrl,
                    $map->configsPath !== null => self::sameConfigs($before->configs ?? [], $user->configs ?? []),
                    $again !== null => self::sameConfigs($configs ?? [], $again),
                    default => false,
                };
                if ($kept) {
                    throw new StepFailed('بعد از تغییر لینک، لینک اشتراک یا کانفیگ‌های کاربر آزمایشی همان قبلی ماند؛ درخواست «تغییر لینک» را بررسی کنید.');
                }

                return $again !== null ? ['configs' => $again] + $user->read : $user->read;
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
                $provider->remove($name, $user?->id);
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
                } catch (\Throwable) {
                }
            }

            throw $e;
        }

        return $created ? $name : null;
    }

    /**
     * The test user's delete after a step failed. One its create did not surely make — or whose id the delete needs and
     * no get read — is read first: not there, nothing is deleted; a get that cannot read it leaves a delete by its name
     * to go all the same. A delete that failed says to remove it by hand.
     */
    private function cleanUp(CustomProvider $provider, string $name, ?UserReading $user, bool $sure, Steps $steps): void
    {
        $steps->run('delete', static function () use ($provider, $name, $user, $sure): ?array {
            $id = $user?->id;
            $byId = $provider->recipe()->requests['delete']->uses('id');
            if (!$sure || ($byId && $id === null)) {
                try {
                    $found = $provider->read($name);
                    if ($found === null) {
                        // Never made, or gone already: nothing to delete.
                        return null;
                    }
                    $id = $found->id;
                } catch (ProviderException $e) {
                    if ($byId && $id === null) {
                        throw $e;
                    }
                }
            }
            try {
                $provider->remove($name, $id);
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

    /**
     * The test user as get reads it; none is a failure of the step.
     *
     * @throws ProviderException|StepFailed
     */
    private function found(CustomProvider $provider, string $name): UserReading
    {
        return $provider->read($name) ?? throw new StepFailed(sprintf('کاربر آزمایشی %s پیدا نشد؛ جواب «خواندن کاربر» یا «خطاها › کاربر پیدا نشد» را بررسی کنید.', $name));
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
