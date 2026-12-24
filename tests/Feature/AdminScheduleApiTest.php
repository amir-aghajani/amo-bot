<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Scheduler;
use App\Modules\Backups\Tasks\SendBackupsTask;
use App\Modules\Bots\Models\Bot;
use App\Modules\Rates\Tasks\UpdateRatesTask;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * «زمان‌بندی کارها», the owner's: every scheduled task with what it does, when it ran and when it is next due on the
 * shop's clock, each set by its interval, its start and the times it decides by — saved whole, checked against their
 * bounds, kept with the main shop (a default kept as none), and read by the scheduler and the tasks at once.
 */
final class AdminScheduleApiTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testEveryScheduledTaskIsListedInTheRunsOrderWithItsWordsAndFields(): void
    {
        $schedule = $this->decode($this->get('/api/admin/schedule'))['schedule'];
        $tasks = array_column($schedule['tasks'], null, 'key');

        self::assertSame(array_column($this->service(Scheduler::class)->tasks(), 'key'), array_keys($tasks), 'every task, in the order a run takes them');
        self::assertSame([], array_values(array_diff(array_keys($tasks), array_keys(ScheduleSettings::TASKS))), 'each has its words: a new task cannot be left unnamed');

        $sync = $tasks['sync_subscriptions'];
        self::assertSame(['همگام‌سازی سرویس‌ها', false, null, null], [$sync['title'], $sync['each_shop'], $sync['last_ran_at'], $sync['next_run_at']]);
        self::assertSame([['name' => 'sync_subscriptions_minutes', 'label' => 'فاصله اجرا', 'hint' => null, 'unit' => 'دقیقه', 'value' => 15, 'default' => 15, 'min' => 1, 'max' => ScheduleSettings::EVERY_MAX]], $sync['fields']);
        self::assertSame(['name' => 'sync_subscriptions_start', 'label' => 'ساعت شروع', 'hint' => ScheduleSettings::START_HINT, 'value' => '00:05', 'default' => '00:05'], $sync['start'], 'its runs counted from 00:05: :05, :20, :35, :50');
        self::assertSame(['00:00', '03:00'], [$tasks['send_backups']['start']['default'], $tasks['prune_imports']['start']['default']], 'the backup at midnight, the heavier tasks apart');
        self::assertTrue($tasks['expire_orders']['each_shop']);
        self::assertSame(['online_payments_minutes', 'online_payments_check_minutes', 'online_payments_late_hours', 'online_payments_late_check_minutes', 'online_payments_review_hours'], array_column($tasks['online_payments']['fields'], 'name'), 'its interval first, then the times it decides by');
        self::assertSame(['expire_orders_minutes', 'expire_orders_after_minutes'], array_column($tasks['expire_orders']['fields'], 'name'), 'its interval, then the minutes an unpaid order waits');
        self::assertSame([2880, 'دقیقه', 10, 43200], [$tasks['expire_orders']['fields'][1]['value'], $tasks['expire_orders']['fields'][1]['unit'], $tasks['expire_orders']['fields'][1]['min'], $tasks['expire_orders']['fields'][1]['max']]);
    }

    public function testTheScheduleSavesWholeKeepsItWithTheMainShopAndADefaultAsNone(): void
    {
        $this->service(Scheduler::class)->run(force: true);
        $listed = $this->decode($this->get('/api/admin/schedule'))['schedule'];
        self::assertNotNull($listed['last_run_at']);
        $sync = array_column($listed['tasks'], null, 'key')['sync_subscriptions'];
        self::assertNotNull($sync['last_ran_at']);
        [$last, $next] = [strtotime((string) $sync['last_ran_at']), strtotime((string) $sync['next_run_at'])];
        self::assertTrue($next > $last && $next <= $last + 15 * 60 && (int) gmdate('i', $next) % 15 === 5 && gmdate('s', $next) === '00', 'due again at the next moment of its grid: :05, :20, :35 or :50');

        $saved = $this->decode($this->putJson('/api/admin/schedule', ['sync_subscriptions_minutes' => '۶۰', 'auto_renew_minutes' => 20, 'expire_orders_after_minutes' => 30, 'send_backups_start' => '۰۲:۳۰', 'check_releases_start' => '3:5'] + $this->defaults()))['schedule'];
        $fields = self::fields($saved);
        self::assertSame([60, 20, 30], [$fields['sync_subscriptions_minutes'], $fields['auto_renew_minutes'], $fields['expire_orders_after_minutes']], 'Persian digits too');
        $starts = array_column(array_column($saved['tasks'], 'start'), 'value', 'name');
        self::assertSame(['02:30', '03:05'], [$starts['send_backups_start'], $starts['check_releases_start']], 'a time as typed: Persian digits, one digit for the hour or the minute');
        self::assertSame(150, $this->service(Scheduler::class)->start(SendBackupsTask::class), 'the scheduler reads it');

        self::assertSame(60 * 60, $this->service(Scheduler::class)->interval(SyncSubscriptionsTask::class), 'the scheduler reads it');
        self::assertSame(20 + AutoRenewal::LATE_RUN_MINUTES, $this->service(AutoRenewal::class)->lastRunMinutes(), 'a renewal by a fresh term waits for the last run before its end, by the owner\'s interval');
        self::assertSame(30, $this->service(ScheduleSettings::class)->orderMinutes());
        self::assertSame(
            ['schedule.auto_renew.minutes', 'schedule.check_releases.start', 'schedule.expire_orders_after_minutes', 'schedule.send_backups.start', 'schedule.sync_subscriptions.minutes'],
            Setting::query()->where('bot_id', Bot::MAIN)->where('key', 'like', 'schedule.%')->orderBy('key')->pluck('key')->all(),
            'only what differs from its default is kept, with the main shop',
        );

        $this->putJson('/api/admin/schedule', $this->defaults());
        self::assertSame(0, Setting::query()->where('key', 'like', 'schedule.%')->count(), 'back to the defaults: nothing kept, so a later default reaches the shop');
        self::assertSame(15 * 60, $this->service(Scheduler::class)->interval(SyncSubscriptionsTask::class));
    }

    /**
     * «مهلت سفارش پرداخت‌نشده» kept in hours before 0.11.1 shows as so many minutes, so a whole-form save keeps it; the
     * save keeps the minutes and drops the hours — at the default too, which then is the default.
     */
    public function testTheHoursKeptBeforeShowAsMinutesAndASaveKeepsMinutesAlone(): void
    {
        $this->service(Settings::class)->set(ScheduleSettings::ORDER_HOURS_KEY, 72, Bot::MAIN);
        $fields = self::fields($this->decode($this->get('/api/admin/schedule'))['schedule']);
        self::assertSame(72 * 60, $fields['expire_orders_after_minutes']);

        $saved = self::fields($this->decode($this->putJson('/api/admin/schedule', ['expire_orders_after_minutes' => $fields['expire_orders_after_minutes']] + $this->defaults()))['schedule']);
        self::assertSame(72 * 60, $saved['expire_orders_after_minutes']);
        self::assertSame(['schedule.expire_orders_after_minutes'], Setting::query()->where('key', 'like', 'schedule.%')->pluck('key')->all(), 'the minutes kept, the hours gone');

        $this->service(Settings::class)->set(ScheduleSettings::ORDER_HOURS_KEY, 72, Bot::MAIN);
        $this->putJson('/api/admin/schedule', $this->defaults());
        self::assertSame(0, Setting::query()->where('key', 'like', 'schedule.%')->count(), 'saved at the default: neither is kept');
        self::assertSame(ScheduleSettings::ORDER_MINUTES, $this->service(ScheduleSettings::class)->orderMinutes());
    }

    public function testTheNextRunIsOnTheShopsClockAndAStartTypedWithACommaIsRead(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'UTC'));
        $this->service(Scheduler::class)->run(force: true);

        $backup = array_column($this->decode($this->get('/api/admin/schedule'))['schedule']['tasks'], null, 'key')['send_backups'];
        self::assertSame('2026-11-26T20:30:00+00:00', $backup['next_run_at'], 'the daily backup at the shop\'s midnight: 00:00 in Tehran is 20:30 UTC');

        $saved = $this->decode($this->putJson('/api/admin/schedule', ['send_backups_start' => '۰۲،۳۰', 'prune_imports_start' => '4,15', 'check_releases_start' => "\u{00A0}9\t:\u{202F}30"] + $this->defaults()))['schedule'];
        $starts = array_column(array_column($saved['tasks'], 'start'), 'value', 'name');
        self::assertSame(['02:30', '04:15', '09:30'], [$starts['send_backups_start'], $starts['prune_imports_start'], $starts['check_releases_start']], '«،» or "," for the colon, any space left out: a tab, a non-breaking one');
        $backup = array_column($saved['tasks'], null, 'key')['send_backups'];
        self::assertSame('2026-11-26T23:00:00+00:00', $backup['next_run_at'], 'and its next run with it: 02:30 in Tehran');
    }

    public function testWhatNoTaskCouldRunByIsRefusedEveryRefusalAtOnceAndNothingKept(): void
    {
        $response = $this->putJson('/api/admin/schedule', ['sync_subscriptions_minutes' => 0, 'notices_keep_days' => 5000, 'online_payments_late_hours' => 10, 'online_payments_review_hours' => 5, 'prune_imports_start' => '24:00', 'check_releases_start' => '9:30am'] + $this->defaults());

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([
            'sync_subscriptions_minutes' => ['فاصله اجرای «همگام‌سازی سرویس‌ها» باید عددی بین 1 تا 10080 دقیقه باشد.'],
            'notices_keep_days' => ['نگه‌داری اعلان‌های وب‌سایت باید عددی بین 1 تا 3650 روز باشد.'],
            'prune_imports_start' => ['ساعت شروع را به شکل ۰۰:۰۳ بنویسید، از ۰۰:۰۰ تا ۲۳:۵۹.'],
            'check_releases_start' => ['ساعت شروع را به شکل ۰۰:۰۳ بنویسید، از ۰۰:۰۰ تا ۲۳:۵۹.'],
            'online_payments_review_hours' => ['مهلت پول تسویه‌نشده نمی‌تواند از پرسیدن پس از بسته شدن صفحه کمتر باشد.'],
        ], $this->decode($response)['errors']);
        self::assertSame(0, Setting::query()->where('key', 'like', 'schedule.%')->count());

        $missing = $this->defaults();
        unset($missing['send_reports_minutes']);
        self::assertSame(422, $this->unchecked()->putJson('/api/admin/schedule', $missing)->getStatusCode(), 'saved whole: a field left out is refused');
    }

    public function testTheRatesAreReadAtLeastTwiceInTheirMaxAgeEveryRefusalAtOnce(): void
    {
        $response = $this->putJson('/api/admin/schedule', ['update_rates_minutes' => 181, 'sync_subscriptions_minutes' => 0] + $this->defaults());

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([
            'update_rates_minutes' => ['فاصله اجرای «به‌روزرسانی نرخ ارز» حداکثر نصف «حداکثر عمر نرخ» است، یعنی 180 دقیقه؛ وگرنه نرخ‌ها پیش از خواندن بعدی قدیمی می‌شوند.'],
            'sync_subscriptions_minutes' => ['فاصله اجرای «همگام‌سازی سرویس‌ها» باید عددی بین 1 تا 10080 دقیقه باشد.'],
        ], $this->decode($response)['errors'], 'half of six hours; and the form\'s own refusals with it');
        self::assertSame(0, Setting::query()->where('key', 'like', 'schedule.%')->count(), 'nothing kept');

        $this->putJson('/api/admin/schedule', ['update_rates_minutes' => '۱۸۰'] + $this->defaults());
        self::assertSame(180 * 60, $this->service(Scheduler::class)->interval(UpdateRatesTask::class));
    }

    public function testTheRequestNamesEveryFieldTheScreenHasAndNothingElse(): void
    {
        $request = self::apiDescription()->components->schemas['ScheduleRequest'];

        self::assertEqualsCanonicalizing([...array_keys($this->defaults()), 'opened'], array_keys($request->properties));
        self::assertEqualsCanonicalizing(array_keys($this->defaults()), $request->required);
    }

    public function testItIsTheOwnersAlone(): void
    {
        $bot = $this->agentBot();
        $this->loginAsAgent($bot);

        self::assertSame(404, $this->get('/api/agent/schedule')->getStatusCode());
    }

    /** @return array<string, int|string> Every field and start, at its default */
    private function defaults(): array
    {
        $fields = [];
        foreach ($this->decode($this->get('/api/admin/schedule'))['schedule']['tasks'] as $task) {
            foreach ($task['fields'] as $field) {
                $fields[$field['name']] = $field['default'];
            }
            $fields[$task['start']['name']] = $task['start']['default'];
        }

        return $fields;
    }

    /**
     * @param array{tasks: list<array{fields: list<array{name: string, value: int}>}>} $schedule
     * @return array<string, int>
     */
    private static function fields(array $schedule): array
    {
        $fields = [];
        foreach ($schedule['tasks'] as $task) {
            foreach ($task['fields'] as $field) {
                $fields[$field['name']] = $field['value'];
            }
        }

        return $fields;
    }
}
