<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\PricedRows;
use App\Core\Forms\Form;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Forms\CurrencyChoice;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedSettings;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Settings\Exceptions\UnknownGroupException;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Forms\UnitPrice;
use App\Support\Input;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;

/**
 * The settings stage: the other bot's settings the shop has never set, each checked by its group's own form as the bot
 * settings screen saves it — the group's other fields as the shop has them —, and kept alone: the rest of the group stays
 * as it is, unwritten. A setting the owner set already is theirs (counted, never overwritten), and so is every one of a
 * feature the owner runs already (its switch on: ImportedSettings::$guard) — both read afresh, as the owner may save a
 * card while a long import runs, and written only where no row is yet, so a card saved meanwhile is never replaced. One
 * the form refuses is named with its words, the others of the group written all the same; one the group hides by a choice
 * of the shop's is not written either. Each is set once (Links::SETTING, by the shop's key), so a later import leaves the
 * owner's change of it alone. A list's prices and its «ارز قیمت» (the extras', the builder's tiers) go together: while the
 * shop keeps the list in another currency than the one they are written in, its prices are not written either — they
 * would be read in that currency — and are named so (otherCurrency()).
 */
final class SettingsWriter
{
    private const KIND = 'settings';

    private const NO_GROUP = 'این بخش از تنظیمات در این فروشگاه نیست.';

    private const HIDDEN = 'با انتخاب فعلی همین بخش در فروشگاه، این مورد پنهان است و منتقل نشد.';

    /** A list's price written in one currency while the shop keeps the list in another: «… به تومان است و … دلار آمریکا …». */
    private const OTHER_CURRENCY = 'این قیمت به %s است و «ارز قیمت» همین بخش در فروشگاه %s است؛ منتقل نشد تا با ارز دیگری خوانده نشود.';

    public function __construct(
        private readonly Settings $settings,
        private readonly BotSettingsScreen $screen,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    public function write(Run $run, ImportedSettings $record): void
    {
        // What another process (the panel, the bot) saved since this one first read a setting is the owner's too.
        $this->settings->refresh();
        $form = $this->form($record->group);
        $fields = [];
        foreach ($form->fields ?? [] as $field) {
            $fields[$field->key] = $field;
        }
        $guarded = $record->guard !== null && $this->on($record->guard);
        $apart = $this->otherCurrency($record, $fields);

        $bring = [];
        foreach ($record->keys() as $key) {
            $source = $record->sources[$key] ?? $key;
            if ($this->links->brought($run->import, Links::SETTING, $key)) {
                $run->linked(self::KIND);
            } elseif ($guarded || $this->kept($key)) {
                $run->skipped(self::KIND, $source, ProblemReason::SetAlready);
            } elseif ($apart !== null && isset($fields[$key]) && self::priced($fields[$key])) {
                $run->skipped(self::KIND, $source, ProblemReason::Refused, $apart);
            } elseif (!isset($fields[$key])) {
                $run->skipped(self::KIND, $source, ProblemReason::Refused, self::NO_GROUP);
            } elseif (array_key_exists($key, $record->servers)) {
                $servers = array_map(static fn(Server $server): int => $server->id, $run->servers($record->servers[$key]));
                if ($servers === []) {
                    $run->skipped(self::KIND, $source, ProblemReason::PanelSkipped);
                } else {
                    $bring[$key] = $servers;
                }
            } else {
                $bring[$key] = $record->values[$key] ?? null;
            }
        }
        if ($form === null || $bring === []) {
            return;
        }

        $checked = $this->checked($run, $record, $form, $fields, $bring);
        if ($checked !== []) {
            $this->keep($run, $record, $checked);
        }
    }

    /**
     * What the group's form keeps of the settings brought, by key: checked with the group's other fields as the shop has
     * them, so its rules across fields hold. One it refuses is named in its words and left out, and the rest checked
     * again; a rule of a field not brought refuses only the ones brought it holds against (tied()). One the form hides —
     * by a choice the shop has kept — is not kept either, and is said so.
     *
     * @param array<string, Field<mixed>> $fields The group's, by key
     * @param array<string, mixed> $bring By key
     * @return array<string, mixed>
     */
    private function checked(Run $run, ImportedSettings $record, Form $form, array $fields, array $bring): array
    {
        $kept = fn(Field $field): mixed => $this->settings->get($field->key);
        while ($bring !== []) {
            try {
                $values = self::judge($form, $fields, $bring, $kept);
            } catch (ValidationException $e) {
                $errors = $e->errors();
                $refused = array_filter($bring, static fn(string $key): bool => isset($errors[$fields[$key]->name]), ARRAY_FILTER_USE_KEY);
                // Refused for a field of the shop's own: the settings brought that rule holds against, or — none found —
                // none of them beside it.
                $refused = $refused !== [] ? $refused : (self::tied($form, $fields, $bring, $kept, array_keys($errors)) ?: $bring);
                foreach ($refused as $key => $value) {
                    $words = isset($errors[$fields[$key]->name]) ? implode(' ', $errors[$fields[$key]->name]) : Run::words($e);
                    $run->skipped(self::KIND, $record->sources[$key] ?? $key, ProblemReason::Refused, (is_int($value) || is_string($value) ? Text::isolated((string) $value) . ': ' : '') . $words);
                    unset($bring[$key]);
                }

                continue;
            }
            foreach (array_diff_key($bring, $values) as $key => $_) {
                $source = $record->sources[$key] ?? $key;
                if ($this->hiddenByOwner($fields[$key], $fields)) {
                    $run->skipped(self::KIND, $source, ProblemReason::SetAlready);
                } else {
                    $run->skipped(self::KIND, $source, ProblemReason::Refused, self::HIDDEN);
                }
            }

            return array_intersect_key($values, $bring);
        }

        return [];
    }

    /**
     * Keep the settings checked where the shop has no row of them yet — a row another process wrote meanwhile stays, as
     * does every one of a feature switched on meanwhile —, each linked to this import as it is written.
     *
     * @param array<string, mixed> $checked By key
     */
    private function keep(Run $run, ImportedSettings $record, array $checked): void
    {
        $bot = CurrentBot::id();
        try {
            $written = $this->db->transaction(function () use ($run, $record, $checked, $bot): array {
                if ($record->guard !== null && $this->onNow($bot, $record->guard)) {
                    return [];
                }
                $written = [];
                foreach ($checked as $key => $value) {
                    $row = ['bot_id' => $bot, 'key' => $key, 'value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'updated_at' => now()];
                    if (Setting::query()->insertOrIgnore($row) > 0) {
                        $this->links->add($run->import, Links::SETTING, $key, null);
                        $written[$key] = true;
                    }
                }

                return $written;
            });
        } finally {
            // Written past the cache, or kept by another process instead: read afresh.
            $this->settings->refresh();
        }
        foreach (array_keys($checked) as $key) {
            if (isset($written[$key])) {
                $run->created(self::KIND);
            } else {
                $run->skipped(self::KIND, $record->sources[$key] ?? $key, ProblemReason::SetAlready);
            }
        }
    }

    /**
     * The form's check of the group with the settings brought in it, the rest as the shop has them.
     *
     * @param array<string, Field<mixed>> $fields
     * @param array<string, mixed> $bring
     * @param \Closure(Field<mixed>): mixed $kept
     * @return array<string, mixed>
     * @throws ValidationException
     */
    private static function judge(Form $form, array $fields, array $bring, \Closure $kept): array
    {
        $input = $form->present($kept);
        foreach ($bring as $key => $value) {
            $input[$fields[$key]->name] = $value;
        }

        return $form->check($input, $kept);
    }

    /**
     * The settings brought a refusal of the fields `$names` (none of them brought) holds against: each one without which
     * those fields are refused no more.
     *
     * @param array<string, Field<mixed>> $fields
     * @param array<string, mixed> $bring
     * @param \Closure(Field<mixed>): mixed $kept
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private static function tied(Form $form, array $fields, array $bring, \Closure $kept, array $names): array
    {
        $tied = [];
        foreach ($bring as $key => $value) {
            $without = $bring;
            unset($without[$key]);
            try {
                self::judge($form, $fields, $without, $kept);
                $tied[$key] = $value;
            } catch (ValidationException $e) {
                if (array_intersect($names, array_map(strval(...), array_keys($e->errors()))) === []) {
                    $tied[$key] = $value;
                }
            }
        }

        return $tied;
    }

    /**
     * Whether a field the form hid is hidden by a choice the owner kept: a field its showing hangs on (its `when`) has a
     * row.
     *
     * @param Field<mixed> $field
     * @param array<string, Field<mixed>> $fields The group's, by key
     */
    private function hiddenByOwner(Field $field, array $fields): bool
    {
        foreach ($fields as $other) {
            if (array_key_exists($other->name, $field->spec->when ?? []) && $this->kept($other->key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the record's prices of a list may not come: it brings the list's «ارز قیمت» (a CurrencyChoice of the group) and
     * the shop keeps another — the owner's, or one an earlier save chose —, in the words naming both; null when they
     * may (the same currency, or none kept).
     *
     * @param array<string, Field<mixed>> $fields The group's, by key
     */
    private function otherCurrency(ImportedSettings $record, array $fields): ?string
    {
        foreach ($fields as $key => $field) {
            if (!$field instanceof CurrencyChoice || !array_key_exists($key, $record->values) || !$this->kept($key)) {
                continue;
            }
            $kept = $this->settings->get($key);
            if ($kept !== $record->values[$key]) {
                $title = static fn(mixed $code): string => (is_string($code) ? Currency::tryFrom($code)?->title() : null) ?? Text::isolated(is_scalar($code) ? (string) $code : '?');

                return sprintf(self::OTHER_CURRENCY, $title($record->values[$key]), $title($kept));
            }
        }

        return null;
    }

    /**
     * Whether the field holds amounts read in its list's «ارز قیمت»: a price, or a list of prices.
     *
     * @param Field<mixed> $field
     */
    private static function priced(Field $field): bool
    {
        return $field instanceof UnitPrice || $field instanceof PricedRows;
    }

    /** The group's form as the bot settings screen has it; null when the shop has no such group. */
    private function form(string $group): ?Form
    {
        try {
            $names = $this->screen->names($group);
        } catch (UnknownGroupException) {
            return null;
        }

        return new Form($group, array_values(array_filter(array_map($this->screen->field(...), $names))));
    }

    /** Whether the shop keeps a row of the setting: one the owner set (a row exists only once set). */
    private function kept(string $key): bool
    {
        $none = new \stdClass();

        return $this->settings->get($key, $none) !== $none;
    }

    /** Whether a switch is kept on. */
    private function on(string $key): bool
    {
        $value = $this->settings->get($key);

        return Input::isBoolean($value) && Input::truthy($value);
    }

    /**
     * Whether a switch is on as the table has it now, its row held till the writing ends — found first, then locked by its
     * id: a locking read that finds none would hold up other settings' rows.
     */
    private function onNow(int $bot, string $key): bool
    {
        $id = Setting::query()->where('bot_id', $bot)->where('key', $key)->value('id');
        $row = $id === null ? null : Setting::query()->whereKey($id)->lockForUpdate()->value('value');
        $value = is_string($row) ? json_decode($row, true) : null;

        return Input::isBoolean($value) && Input::truthy($value);
    }
}
