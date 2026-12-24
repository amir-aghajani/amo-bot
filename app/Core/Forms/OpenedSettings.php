<?php

declare(strict_types=1);

namespace App\Core\Forms;

use App\Core\Exceptions\SettingsChangedException;
use App\Support\Input;

/**
 * A settings form's save, never over someone else's unsaid (the row forms' twin: Core\Database\OpenedRow). Beside its
 * fields the form sends `opened`: `values`, what it would have sent untouched, and `save_over`, true once its reader was
 * told. Saved now, an untouched form must change nothing; a field it would change was changed by someone since, and the
 * save is refused — unless what it sends of the field is what is kept already (a save sent again after no answer).
 */
final class OpenedSettings
{
    /**
     * @param array<string, mixed> $input The form, its `opened` with it; one without (an older client's) is not asked
     * @param array<string, mixed> $now What is kept, as a form filled with it would send it
     * @param \Closure(array<string, mixed>): array<string, mixed> $read What a form comes to once read, each field it can
     *                                                                   judge under the name a refusal gives it — `$now`
     *                                                                   too, so a value kept in a spelling of its own
     *                                                                   (config.php written by hand) is no change
     * @param-immediately-invoked-callable $read
     * @throws SettingsChangedException
     */
    public static function ask(array $input, array $now, \Closure $read): void
    {
        $opened = $input['opened'] ?? null;
        if (!is_array($opened) || Input::truthy($opened['save_over'] ?? false)) {
            return;
        }

        $was = $read(array_intersect_key(self::values($input), $input));
        $wanted = $read(array_diff_key($input, ['opened' => true]));
        $changed = [];
        foreach ($read($now) as $name => $value) {
            if (array_key_exists($name, $was) && !self::same($was[$name], $value) && !self::same($wanted[$name] ?? null, $value)) {
                $changed[$name] = $value;
            }
        }
        if ($changed !== []) {
            throw new SettingsChangedException($changed);
        }
    }

    /**
     * ask() for a form of the field engine, `$kept` what is kept under a field's key.
     *
     * @param array<string, mixed> $input
     * @param \Closure(Fields\Field<mixed>): mixed $kept
     * @throws SettingsChangedException
     */
    public static function askForm(Form $form, array $input, \Closure $kept): void
    {
        self::ask($input, $form->present($kept), static fn(array $sent): array => $form->readings($sent, $kept));
    }

    /**
     * What the form would have sent untouched; nothing for one that does not say.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function values(array $input): array
    {
        $values = is_array($input['opened'] ?? null) ? $input['opened']['values'] ?? null : null;

        return is_array($values) ? $values : [];
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return self::plain($a) === self::plain($b);
    }

    /** A value whatever its JSON spelling: a map in any order, a number or its text, blank or null. */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map(self::plain(...), $value);
        }

        return is_bool($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }
}
