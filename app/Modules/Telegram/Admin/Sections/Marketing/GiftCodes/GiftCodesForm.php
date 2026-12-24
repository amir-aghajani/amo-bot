<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Marketing\GiftCodes;

use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Services\GiftCodes;
use App\Modules\Telegram\Admin\Sections\Customers\Customer;
use App\Modules\Telegram\Admin\Sections\Marketing\Form\FormScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\Form\Step;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Services\WalletSettings;
use App\Support\LocalTime;
use App\Support\Persian;

/**
 * «➕ افزودن کدهای هدیه» (the panel's MakeCodesModal): what each code is worth — Toman for the wallet, or a plan's free
 * service —, how many, the batch's name, a prefix and how many days they work. One save: POST /gift-codes; the codes
 * made are sent as a text file to hand out (the panel shows them to copy), and the new batch opens.
 */
final class GiftCodesForm extends FormScreen
{
    public const ID = 'gcf';

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(int $id, array $draft): string
    {
        return Words::add(Marketing::GIFT_CODES);
    }

    protected function path(): array
    {
        return Marketing::in(Marketing::GIFT_CODES);
    }

    protected function steps(Admin $admin): array
    {
        $most = self::daysMost();

        return [
            Step::choice('kind', 'ارزش هر کد', ['wallet' => GiftCodeKind::Wallet->label(), 'plan' => GiftCodeKind::Plan->label()])->asks('هر کد چه بدهد؟'),
            Step::money('amount', 'مبلغ هر کد', 'به کیف پول مشتری اضافه می‌شود.')->asks('هر کد چه مبلغی بدهد؟')->example('۲۰۰۰۰')->range(Reward::WALLET_MIN, WalletSettings::TOPUP_MAX)->when('kind', ['wallet']),
            Step::choice('plan_id', 'پلن', static fn(): array => Marketing::giftPlans($admin), 'هر کد یک سرویس رایگان از این پلن می‌دهد، روی اولین سروری که همان لحظه تحویل بدهد. پلن غیرفعال را هم می‌توانید انتخاب کنید؛ مثلا پلنی که فقط برای هدیه ساخته‌اید.')->asks('سرویس رایگان از کدام پلن؟')->when('kind', ['plan']),
            Step::count('count', 'تعداد کدها', 'کد')->asks('چند کد ساخته شود؟')->range(1, GiftCodes::COUNT_MAX)->quick('۱۰', 10)->quick('۵۰', 50)->quick('۱۰۰', 100),
            Step::text('batch', 'نام سری', 'کدهای یک سری با هم دیده، فرستاده و حذف می‌شوند.')->asks('اسم این سری چه باشد؟')->example('نوروز ۱۴۰۵'),
            Step::code('prefix', 'پیشوند', 'حروف انگلیسی و رقم، حداکثر ' . Fmt::number(GiftCodes::PREFIX_MAX) . ' کاراکتر؛ اول همه کدها می‌آید.')->asks('کدها با چه پیشوندی شروع شوند؟')->example('NOWRUZ')->optional('ندارد'),
            Step::count('expires_days', 'مهلت استفاده', 'روز', 'از امروز؛ بدون مهلت، کدها همیشه معتبرند.')->asks('کدها تا چند روز کار کنند؟')->as('expires_on')->range(0, $most)->optional('همیشه معتبر')
                ->quick('۷ روز', 7)->quick('۳۰ روز', 30)->quick('۹۰ روز', 90)
                ->says(static fn(mixed $days): ?string => is_int($days) ? Fmt::number($days) . ' روز — تا پایان ' . Persian::date(self::day($days)) : null),
        ];
    }

    protected function blank(Admin $admin): array
    {
        return ['kind' => 'wallet', 'amount' => null, 'plan_id' => null, 'count' => 10, 'batch' => '', 'prefix' => null, 'expires_days' => null, 'nonce' => bin2hex(random_bytes(8))];
    }

    protected function back(int $id): array
    {
        return [GiftCodesScreen::ID, 'show', []];
    }

    protected function body(array $draft): array
    {
        $body = ['count' => $draft['count'] ?? null, 'kind' => $draft['kind'] ?? null, 'batch' => $draft['batch'] ?? ''];
        if (($draft['kind'] ?? null) === 'wallet') {
            $body['amount'] = $draft['amount'] ?? null;
        } elseif (is_int($draft['plan_id'] ?? null)) {
            $body['plan_id'] = $draft['plan_id'];
        }
        if (is_string($draft['prefix'] ?? null) && $draft['prefix'] !== '') {
            $body['prefix'] = $draft['prefix'];
        }
        if (is_int($draft['expires_days'] ?? null)) {
            $body['expires_on'] = self::day($draft['expires_days'])->format('Y-m-d');
        }

        return $body;
    }

    /** The batch made once, under the key its draft keeps for these very values. */
    protected function store(Admin $admin, int $id, array $body): array
    {
        $draft = Json::part($admin->state(self::ID), 'draft');

        return $admin->api->post('/gift-codes', $body, Customer::onceKey($draft, $body));
    }

    protected function done(Admin $admin, array $row, bool $created): View
    {
        $codes = array_values(array_filter((array) ($row['codes'] ?? []), is_string(...)));
        $batch = (string) ($row['batch'] ?? '');
        if ($codes !== []) {
            $admin->send(GiftBatchScreen::file($codes), Icons::GIFT_CODES . ' کدهای «' . Fmt::e($batch) . '»: ' . Fmt::number(count($codes)) . ' کد؛ آن‌ها را به مشتری‌ها بدهید.');
        }
        $admin->notice('✅ ' . Fmt::number(count($codes)) . ' کد هدیه ساخته شد');
        $admin->remember(GiftBatchScreen::ID, ['batch' => $batch]);

        return $admin->open(GiftBatchScreen::ID);
    }

    /** The shop's day `$days` from today, at noon on its clock. */
    private static function day(int $days): \DateTimeImmutable
    {
        return LocalTime::of(now())->setTime(12, 0)->modify("+{$days} days");
    }

    /** The longest life a batch is given today, in days: to the last day the shop keeps (LocalTime::LAST_DAY). */
    private static function daysMost(): int
    {
        $last = new \DateTimeImmutable(LocalTime::LAST_DAY . ' 12:00', LocalTime::zone());

        return max(0, (int) floor(($last->getTimestamp() - self::day(0)->getTimestamp()) / 86_400));
    }
}
