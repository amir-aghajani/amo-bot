<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Core\Exceptions\ValidationException;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\PanelConnection;
use App\Support\Persian;

/**
 * «بدون آزمایش کامل بفروش»: the owner's choice to sell on a «پنل سفارشی» server no full test run (CustomTrial) passed for
 * — on a package panel that run buys a package and renews it once. It is given at a save (`sell_untried`) once the
 * read-only checks pass on the form's credentials (check()), and kept beside the form (`meta.recipe_waiver`) as a pass
 * is: the fingerprint of what was saved (CustomPass::fingerprint(): the recipe, the address, the delivery), who chose it
 * and when. A save of another recipe, address or delivery drops it — it never comes back with them —, and a pass of what
 * the server holds stands in its place (standing()); asked for again on other credentials or another way to the panel
 * (sameWay()), the checks run again.
 */
final class CustomWaiver
{
    /** Where a server keeps it, in `meta`. */
    public const META = 'recipe_waiver';

    /** The longest the read-only checks take, their every request together (CustomTry's time). */
    public const SECONDS = 60;

    /** What the screens say of a server it lets sell: beside its name in a list, over its card. */
    public const SOLD = 'بدون آزمایش کامل';

    /** Over a server's card: what selling so means, and what ends it. */
    public const MEANS = 'این سرور بدون آزمایش کامل فروخته می‌شود؛ اگر دستورها اشتباهی داشته باشند، در اولین خرید یا تمدید یک مشتری معلوم می‌شود. آزمایش کامل موفقی که با سرور ذخیره شود جای آن را می‌گیرد.';

    /** A recipe whose catalogue the panel answered with no package read from it. */
    public const NO_PACKAGES = 'پیش از فروش بدون آزمایش کامل، از جواب «خواندن پکیج‌ها» هیچ پکیجی خوانده نشد؛ جای پکیج‌ها را در «خواندن جواب › پکیج‌ها» بررسی کنید، یا پنل الان پکیجی برای فروش ندارد.';

    /** The checks' time (SECONDS, their every request together) ran out: the panel's own timeout is no matter then. */
    public const TIME_UP = 'زمان بررسی تمام شد: بررسی‌های پیش از فروش بدون آزمایش کامل روی هم بیش از %s ثانیه طول کشید و پنل در این مدت جواب نداد؛ کند بودن پنل یا راه سرور تا پنل را بررسی کنید و دوباره ذخیره کنید.';

    /**
     * A recipe whose «کاربر پیدا نشد» is a status alone, with no read of its own that answers: any wrong address answering
     * that status would pass the connection test, so nothing would prove the panel is where the form says.
     */
    public const UNPROVEN = 'پیش از فروش بدون آزمایش کامل باید معلوم شود که آدرس پنل درست است، اما در «خطاها › کاربر پیدا نشد» فقط کد وضعیت آمده و آدرس اشتباه هم همین کد را می‌دهد. متنی را که پنل برای «کاربر پیدا نشد» در جوابش می‌نویسد در «خطاها» بدهید، یا درخواست «لیست کاربرها» یا «تست اتصال» را به دستورها اضافه کنید.';

    /** A check that failed, by what it read: its failure follows as the owner reads it (ProviderErrorPresenter). */
    public const FAILED = [
        'test' => 'تست اتصال پیش از فروش بدون آزمایش کامل ناموفق بود: %s',
        'packages' => 'خواندن پکیج‌ها پیش از فروش بدون آزمایش کامل ناموفق بود: %s',
        'balance' => 'خواندن اعتبار پنل پیش از فروش بدون آزمایش کامل ناموفق بود: %s',
        'list' => 'خواندن لیست کاربرها پیش از فروش بدون آزمایش کامل ناموفق بود: %s',
    ];

    /**
     * What a server keeps of the choice made for what fingerprint `$fingerprint` stands for, by `$by` (the name decisions
     * are recorded under; null for none), now.
     *
     * @return array{fingerprint: string, by: string|null, at: string}
     */
    public static function of(string $fingerprint, ?string $by): array
    {
        return ['fingerprint' => $fingerprint, 'by' => $by, 'at' => now()->toIso8601String()];
    }

    /**
     * The choice `$kept` (a server's `meta.recipe_waiver`) when it is of fingerprint `$now`; null for none, one of
     * anything else, or one not as of() writes it.
     *
     * @return array{fingerprint: string, by: string|null, at: string}|null
     */
    public static function kept(mixed $kept, ?string $now): ?array
    {
        if (!is_array($kept) || !is_string($kept['fingerprint'] ?? null) || !is_string($kept['at'] ?? null) || $now === null || !hash_equals($kept['fingerprint'], $now)) {
            return null;
        }

        return ['fingerprint' => $kept['fingerprint'], 'by' => is_string($kept['by'] ?? null) ? $kept['by'] : null, 'at' => $kept['at']];
    }

    /**
     * Who chose to sell on `$server` without a full test run, and when, while that is what lets it sell: kept of what it
     * holds now, and no pass of it standing in its place; null otherwise.
     *
     * @return array{by: string|null, at: string}|null
     */
    public static function standing(Server $server): ?array
    {
        $now = CustomPass::of($server);
        $kept = CustomPass::keeps($server, $now) ? null : self::kept($server->meta[self::META] ?? null, $now);

        return $kept === null ? null : ['by' => $kept['by'], 'at' => $kept['at']];
    }

    /**
     * Whether `$draft` reaches its panel as `$saved` does — the same credentials (token, username, password) and the same
     * way there (TLS, timeout, SOCKS5 proxy and its login) —: a choice kept stands for it without the checks again.
     */
    public static function sameWay(Server $draft, Server $saved): bool
    {
        $way = static function (Server $server): string {
            $connection = PanelConnection::of($server);

            return (string) json_encode([$server->api_token, $server->username, $server->password, $connection->verifyTls, $connection->timeout, $connection->proxy]);
        };

        return hash_equals($way($saved), $way($draft));
    }

    /**
     * The read-only checks the choice is given on, through `$panel` (a draft's, as the form has it): the connection test
     * (CustomProvider::testConnection()), the packages when the recipe sells them — one at least read —, the credit when
     * it reads one; then, when none of them proved the address (proven()), the list's first page as the recipe reads it —
     * none to read refused (UNPROVEN) —; all within SECONDS (a request past them said as the checks' time run out,
     * TIME_UP). None of them writes on the panel. The credit read is answered, for the save to keep as the sync would
     * (PanelBalances): a blocked account sells nothing, from now on.
     *
     * @return array{available: string|null, blocked: bool}|null The credit read; null for none
     * @throws ValidationException on `sell_untried`: the first that failed, as the owner reads a panel's failure
     */
    public static function check(CustomProvider $panel): ?array
    {
        $recipe = $panel->recipe();
        $panel->within(self::SECONDS);
        $step = 'test';
        try {
            $panel->testConnection();
            if ($recipe->sellsPackages()) {
                $step = 'packages';
                if ($panel->packages() === []) {
                    throw ValidationException::on('sell_untried', self::NO_PACKAGES);
                }
            }
            $step = 'balance';
            $balance = $recipe->request('balance') !== null ? $panel->balance() : null;
            if (!self::proven($recipe)) {
                if ($recipe->request('list') === null) {
                    throw ValidationException::on('sell_untried', self::UNPROVEN);
                }
                $step = 'list';
                $panel->tryList();
            }

            return $balance;
        } catch (ProviderException $e) {
            if ($panel->ranOutOfTime($e)) {
                throw ValidationException::on('sell_untried', sprintf(self::TIME_UP, Persian::digits((string) self::SECONDS)));
            }

            throw ValidationException::on('sell_untried', sprintf(self::FAILED[$step], ProviderErrorPresenter::describe($e)));
        } finally {
            $panel->within(null);
        }
    }

    /**
     * Whether the checks prove the panel is at the address given without another read: a `test` request (a 2xx it
     * checks), «کاربر پیدا نشد» said in words (a wrong address's bare 404 is not), or a package panel's catalogue or credit
     * read (a 2xx each).
     */
    private static function proven(Recipe $recipe): bool
    {
        return $recipe->request('test') !== null || $recipe->errors->notFound->contains !== '' || $recipe->sellsPackages() || $recipe->request('balance') !== null;
    }
}
