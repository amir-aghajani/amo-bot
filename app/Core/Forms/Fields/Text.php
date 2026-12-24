<?php

declare(strict_types=1);

namespace App\Core\Forms\Fields;

use App\Core\Forms\FieldSpec;
use App\Core\Forms\FieldType;
use App\Support\Input;
use App\Support\Text as Characters;
use App\Support\Validation;

/**
 * A line of text, trimmed — or a file's path, or a few lines (`type`): at most `max` characters, required (it must then
 * show something: Support\Text::blank()) or not, never
 * a control character (a line or a path: no line break either; a few lines keep their breaks and tabs), and — when it
 * has a `pattern` — of that shape (`mismatch` says which). `normalize` tidies what was typed before it is checked (a
 * leading "@" off a username).
 *
 * @extends Field<string>
 */
final class Text extends Field
{
    /** What a line or a path never holds: C0 controls (line breaks among them) and DEL. */
    private const LINE_CONTROLS = '/[\x00-\x1F\x7F]/';

    /** What a few lines never hold: the same, but the line breaks and the tab they keep. */
    private const LINES_CONTROLS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /** @param (\Closure(string): string)|null $normalize */
    public function __construct(
        string $name,
        string $key,
        string $default,
        /** What the messages call it */
        public readonly string $label,
        private readonly int $max,
        private readonly bool $required = false,
        private readonly ?string $pattern = null,
        private readonly string $mismatch = '',
        private readonly ?\Closure $normalize = null,
        private readonly FieldType $type = FieldType::Text,
        ?FieldSpec $spec = null,
    ) {
        if (!in_array($type, [FieldType::Text, FieldType::Path, FieldType::Textarea], true)) {
            throw new \LogicException("The text \"{$name}\" holds text, a path or lines — not a {$type->value}.");
        }
        parent::__construct($name, $key, $default, $spec);
    }

    public function type(): FieldType
    {
        return $this->type;
    }

    public function required(): bool
    {
        return $this->required;
    }

    public function read(array $input, mixed $kept): string
    {
        $value = Input::text($input, $this->name);
        if ($this->normalize !== null) {
            $value = ($this->normalize)($value);
        }

        if ($this->required && Characters::blank($value)) {
            throw new FieldRefused("{$this->label} را وارد کنید.");
        }
        if ($value === '') {
            return '';
        }
        if (mb_strlen($value) > $this->max) {
            throw new FieldRefused(Validation::tooLong($this->label, $this->max));
        }
        if ($this->pattern !== null && preg_match($this->pattern, $value) !== 1) {
            throw new FieldRefused($this->mismatch);
        }
        // After the pattern, whose own words say more where it refuses them; a pattern that lets them by does not.
        if ($this->type === FieldType::Textarea ? preg_match(self::LINES_CONTROLS, $value) === 1 : preg_match(self::LINE_CONTROLS, $value) === 1) {
            throw new FieldRefused($this->type === FieldType::Textarea ? Validation::noControl($this->label) : Validation::oneLine($this->label));
        }

        return $value;
    }

    public function cast(mixed $kept): string
    {
        return is_scalar($kept) ? trim((string) $kept) : $this->default;
    }
}
