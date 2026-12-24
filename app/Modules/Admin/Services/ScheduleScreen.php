<?php

declare(strict_types=1);

namespace App\Modules\Admin\Services;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\Models\Bot;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Rates\Tasks\UpdateRatesTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Settings\Services\Settings;
use App\Support\Input;

/**
 * «زمان‌بندی کارها», the owner's screen: every scheduled task in the order a run takes them — what it does, whether it
 * runs in each shop, when it last ran and is next due (Scheduler::nextRun()) — with the fields it is set by: how often it
 * runs, the time of day its runs are counted from (`start`, "HH:MM"), and the times it decides by (ScheduleSettings).
 * Saved as one form, kept with the main shop; a value equal to its default is not kept, so a default a later version
 * improves still reaches the shop.
 */
final class ScheduleScreen
{
    public function __construct(
        private readonly Scheduler $scheduler,
        private readonly ScheduleSettings $schedule,
        private readonly Settings $settings,
        private readonly RateSettings $rates,
    ) {}

    /** @return array{tasks: list<array<string, mixed>>, last_run_at: string|null} */
    public function present(): array
    {
        $runs = $this->scheduler->lastRuns();
        $tasks = [];
        foreach ($this->scheduler->tasks() as $class => $task) {
            [$title, $description] = ScheduleSettings::TASKS[$task['key']] ?? [$task['key'], ''];
            $last = $runs[$class] ?? null;
            $tasks[] = [
                'key' => $task['key'],
                'title' => $title,
                'description' => $description,
                'each_shop' => $task['eachBot'],
                'last_ran_at' => $last?->format(DATE_ATOM),
                'next_run_at' => $last === null ? null : $this->scheduler->nextRun($class, $last->getTimestamp())->format(DATE_ATOM),
                'start' => $this->start($task['key'], $task['start']),
                'fields' => array_map($this->field(...), $this->fieldsOf($task['key'], $task['interval'])),
            ];
        }

        return ['tasks' => $tasks, 'last_run_at' => $this->scheduler->lastRunAt()?->format(DATE_ATOM)];
    }

    /**
     * Check every field and keep them all, or nothing; one equal to its default is forgotten, and so are the hours
     * «مهلت سفارش پرداخت‌نشده» was kept in before 0.11.1 (ScheduleSettings::ORDER_HOURS_KEY): its minutes are saved now.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    public function save(array $input): void
    {
        $form = new Form('schedule', $this->fields());
        $this->refuseSlowRates($form, $input);
        $this->settings->save($form, $input, Bot::MAIN);
        foreach ($form->fields as $field) {
            if ($this->settings->read($field, Bot::MAIN) === $field->default) {
                $this->settings->forget($field->key, Bot::MAIN);
            }
        }
        $this->schedule->forgetOrderHours();
    }

    /**
     * «به‌روزرسانی نرخ ارز» less often than every half of «حداکثر عمر نرخ» refused — a rate would grow too old between
     * two runs —, with every other refusal of the form at once.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    private function refuseSlowRates(Form $form, array $input): void
    {
        $name = Scheduler::key(UpdateRatesTask::class) . '_minutes';
        $minutes = Input::integerOf($input[$name] ?? null);
        $most = intdiv($this->rates->read()->maxAgeHours * 60, 2);
        if ($minutes === null || $minutes <= $most) {
            return;
        }

        $errors = [$name => ["فاصله اجرای «به‌روزرسانی نرخ ارز» حداکثر نصف «حداکثر عمر نرخ» است، یعنی {$most} دقیقه؛ وگرنه نرخ‌ها پیش از خواندن بعدی قدیمی می‌شوند."]];
        try {
            $form->check($input, fn(Field $field): mixed => $this->settings->get($field->key, null, Bot::MAIN));
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }

        throw new ValidationException($errors);
    }

    /**
     * Every task's fields, in the screen's order: its interval, its start, the times it decides by.
     *
     * @return list<Field<mixed>>
     */
    private function fields(): array
    {
        $fields = [];
        foreach ($this->scheduler->tasks() as $task) {
            // Its interval off the front (a list assignment takes no spread), then its start, then its timings.
            $timings = $this->fieldsOf($task['key'], $task['interval']);
            $interval = array_shift($timings);
            array_push($fields, $interval, $this->schedule->startField($task['key'], $task['start']), ...$timings);
        }

        return $fields;
    }

    /**
     * A task's fields: its interval — its default the schedule's — and the times it decides by.
     *
     * @return non-empty-list<Number>
     */
    private function fieldsOf(string $key, int $defaultSeconds): array
    {
        return [$this->schedule->intervalField($key, intdiv($defaultSeconds, 60)), ...$this->schedule->timingFields($key)];
    }

    /**
     * A task's start as the screen shows it: its field's name and words, "HH:MM" now and by default.
     *
     * @return array{name: string, label: string, hint: string|null, value: string, default: string}
     */
    private function start(string $key, int $default): array
    {
        $field = $this->schedule->startField($key, $default);
        $spec = $field->spec ?? new FieldSpec($field->label);

        return [
            'name' => $field->name,
            'label' => $spec->label,
            'hint' => $spec->hint,
            'value' => Scheduler::clock($this->schedule->start($key, $default)),
            'default' => Scheduler::clock($default),
        ];
    }

    /** @return array{name: string, label: string, hint: string|null, unit: string, value: int, default: int, min: int, max: int} */
    private function field(Number $field): array
    {
        $spec = $field->spec ?? new FieldSpec($field->label);

        return [
            'name' => $field->name,
            'label' => $spec->label,
            'hint' => $spec->hint,
            'unit' => $field->unit,
            'value' => $this->schedule->value($field),
            'default' => $field->default,
            'min' => $field->min,
            'max' => $field->max,
        ];
    }
}
