<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Core\Security\Encrypter;

/**
 * What the two screens that edit a draft of described fields (DescribedFields) say and ask the same way: a driver's form
 * (Owner\Forms\FormScreen) and a form the panel saves whole (Panel\Forms\DraftScreen). A field is named in a button by its
 * API name (DescribedFields::place()), never by its place. What they keep apart, on purpose: a driver's form is walked
 * and its draft holds every value, begun once; a form saved whole is read again at each tap and its draft holds only
 * what it changes, so what the panel changes meanwhile is not put back.
 */
abstract class DescribedScreen extends BaseScreen
{
    public function __construct(protected readonly Encrypter $crypt) {}

    /** The screen's id, as Screens registers it. */
    abstract protected function screen(): string;

    /**
     * A field's hint as the card's folded help says it (HTML), under its label; null for none.
     *
     * @param array<string, mixed> $field
     */
    protected static function helpOf(string $label, array $field): ?string
    {
        $hint = $field['hint'] ?? null;

        return is_string($hint) && $hint !== '' ? '<b>' . Fmt::e($label) . '</b>: ' . Fmt::e($hint) : null;
    }

    /**
     * An example of a field's value: its placeholder as the panel's input shows it («مثلا آلمان ۱»), without its
     * «مثلا»; '' for none.
     *
     * @param array<string, mixed> $field
     */
    protected static function exampleOf(array $field): string
    {
        return is_string($field['placeholder'] ?? null) ? trim((string) preg_replace('/^مثلا\s*:?\s*/u', '', $field['placeholder'])) : '';
    }

    /**
     * The bounds of a number («از ۱ تا ۶۰ ثانیه»); '' for a field with none.
     *
     * @param array<string, mixed> $field
     */
    protected static function limitsOf(array $field): string
    {
        if (!in_array($field['type'] ?? null, ['number', 'decimal'], true) || !is_numeric($field['min'] ?? null) || !is_numeric($field['max'] ?? null)) {
            return '';
        }
        $unit = is_string($field['unit'] ?? null) && $field['unit'] !== '' ? ' ' . $field['unit'] : '';

        return 'از ' . Fmt::number($field['min']) . ' تا ' . Fmt::number($field['max']) . $unit;
    }

    /**
     * What a field comes with, as a draft holds it; null for a switch, or a field with no default.
     *
     * @param array<string, mixed> $field
     */
    protected static function defaultOf(array $field): ?string
    {
        $default = $field['default'] ?? null;

        return is_scalar($default) && !is_bool($default) ? (string) $default : null;
    }

    /**
     * «↩️ پیش‌فرض» on the question of a field that comes with a value and holds another (`$now`): its `df`.
     *
     * @param array<string, mixed> $field
     */
    protected function resettable(Prompt $prompt, array $field, string $name, string $now): void
    {
        $default = self::defaultOf($field);
        if ($default !== null && $default !== '' && $default !== $now) {
            $prompt->resettable($this->screen(), 'df', $name);
        }
    }
}
