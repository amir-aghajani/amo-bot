<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Forms;

use App\Core\Security\Encrypter;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\DescribedFields;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\NameEmoji;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\BankCard;
use App\Support\Persian;
use App\Support\Unit;

/**
 * A driver's form as the API describes it (Core\Forms\Form::describe(): GET /servers/drivers, GET
 * /payment-methods/drivers), and a draft of it as the bot holds it (DescribedFields): a secret is sent only when typed,
 * else the kept one stays — unless cleared (`clear_<name>`). A field only its own editor in the web panel draws («پنل
 * سفارشی»'s recipe) is left out: never drawn nor sent, so a save keeps what is kept of it. A screen may add fields of
 * its own in the same shape (a payment method's label).
 */
final class DescribedForm
{
    use DescribedFields;

    /** A secret kept, as the API says it (Secret::KEPT): nothing of it to show. */
    private const DOTS = '••••••••';

    /** The kinds of field only the web panel draws (Core\Forms\FieldType::Recipe). */
    private const UNDRAWN = ['panel_recipe'];

    /** @var list<array<string, mixed>> The fields the bot draws, each as Field::describe() gives it */
    public readonly array $fields;

    /**
     * @param list<array<string, mixed>> $fields Each as Field::describe() gives it
     */
    public function __construct(
        array $fields,
        private readonly Encrypter $crypt,
    ) {
        $this->fields = array_values(array_filter($fields, static fn(array $field): bool => !self::undrawn($field)));
    }

    /**
     * Whether `$fields` (as Field::describe() gives them) has one only the web panel draws: a server of such a form is
     * added there, and its card says that part is edited there.
     *
     * @param list<array<string, mixed>> $fields
     */
    public static function webOnly(array $fields): bool
    {
        return array_filter($fields, self::undrawn(...)) !== [];
    }

    /** @param array<string, mixed> $field */
    private static function undrawn(array $field): bool
    {
        return in_array($field['type'] ?? null, self::UNDRAWN, true);
    }

    /**
     * A field of a screen's own, in the API's shape — with what the API's have not: `walk` false keeps it out of a new
     * draft's walk (a switch on by default), `presets` are values a tap types (the panel's 7/30 days).
     *
     * @param array<int|string, string> $options A choice's values and their labels
     * @param array<int|string, string> $presets Values a tap types, and their labels
     * @param array<string, list<string>> $when
     * @return array<string, mixed>
     */
    public static function field(string $name, string $type, string $label, string $hint = '', bool $required = false, mixed $default = '', array $options = [], bool $walk = true, array $presets = [], array $when = [], string $unit = '', string $placeholder = ''): array
    {
        return [
            'name' => $name, 'type' => $type, 'label' => $label, 'hint' => $hint === '' ? null : $hint, 'placeholder' => $placeholder === '' ? null : $placeholder,
            'required' => $required, 'secret' => false, 'bound_to' => [], 'moved' => null, 'advanced' => false, 'options' => self::pairs($options), 'when' => $when,
            'unit' => $unit === '' ? null : $unit, 'min' => null, 'max' => null, 'ltr' => false, 'default' => $default, 'walk' => $walk, 'presets' => self::pairs($presets),
        ];
    }

    /**
     * The draft a form starts from: what is kept for it (`$stored`, as the API presents it), else each field's default.
     *
     * @param array<string, mixed>|null $stored
     * @return array<string, string|bool>
     */
    public function draft(?array $stored): array
    {
        return self::startOf($this->fields, $stored ?? []);
    }

    /**
     * The fields shown, in order, by their index.
     *
     * @param array<string, string|bool> $draft
     * @return array<int, array<string, mixed>>
     */
    public function shown(array $draft): array
    {
        return self::shownOf($this->fields, $draft);
    }

    /**
     * What the form sends: its fields shown, as typed — a secret only when typed, beside its clear flag.
     *
     * @param array<string, string|bool> $draft
     * @return array<string, string|bool>
     */
    public function payload(array $draft): array
    {
        $payload = [];
        foreach ($this->shown($draft) as $field) {
            $name = self::name($field);
            $value = $draft[$name] ?? ($field['type'] === 'toggle' ? false : '');
            if (self::isSecret($field)) {
                if ($value !== '') {
                    $payload[$name] = self::unseal((string) $value, $this->crypt);
                }
                $payload['clear_' . $name] = ($draft['clear_' . $name] ?? false) === true;

                continue;
            }
            $payload[$name] = $value;
        }

        return $payload;
    }

    /**
     * Each field's label by its name, for a refusal's lines.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        $labels = [];
        foreach ($this->fields as $field) {
            $labels[self::name($field)] = self::label($field);
        }

        return $labels;
    }

    /**
     * The field's label, its unit after it («تایم‌اوت اتصال (ثانیه)»).
     *
     * @param array<string, mixed> $field
     */
    public static function label(array $field): string
    {
        $label = is_string($field['label'] ?? null) ? $field['label'] : self::name($field);

        return is_string($field['unit'] ?? null) && $field['unit'] !== '' ? "{$label} ({$field['unit']})" : $label;
    }

    /**
     * Whether the field may be left as it is in a walk (its default, or nothing).
     *
     * @param array<string, mixed> $field
     */
    public static function optional(array $field): bool
    {
        return ($field['required'] ?? false) !== true || in_array($field['type'] ?? null, ['toggle', 'choice'], true);
    }

    /**
     * The field's value as the form shows it (HTML).
     *
     * @param array<string, mixed> $field
     * @param array<string, string|bool> $draft
     * @param array<string, mixed>|null $stored
     */
    public function display(array $field, array $draft, ?array $stored): string
    {
        $name = self::name($field);
        $value = $draft[$name] ?? '';
        if (self::isSecret($field)) {
            $kept = is_array($stored[$name] ?? null) ? $stored[$name] : [];

            return match (true) {
                $value !== '' => '•••• (تازه نوشته شده)',
                ($draft['clear_' . $name] ?? false) === true => '🗑 پاک می‌شود',
                ($kept['set'] ?? false) === true => 'ذخیره شده' . (is_string($kept['hint'] ?? null) && $kept['hint'] !== '' && $kept['hint'] !== self::DOTS ? ' ' . Fmt::ltr($kept['hint']) : ''),
                default => 'ندارد',
            };
        }
        if ($field['type'] === 'toggle') {
            return Fmt::onOff($value === true);
        }
        $text = is_string($value) ? trim($value) : '';
        if ($text === '') {
            return Fmt::NONE;
        }

        return match ($field['type']) {
            'choice' => Fmt::e(self::option($field, $text) ?? $text),
            // A port: an identifier, its digits Latin and never grouped (docs/Conventions.md).
            'number', 'decimal' => (($field['ltr'] ?? false) === true ? Fmt::e(Persian::latinDigits($text)) : self::number(Persian::latinDigits($text))) . (is_string($field['unit'] ?? null) && $field['unit'] !== '' ? ' ' . Fmt::e($field['unit']) : ''),
            'amount' => is_numeric(Persian::latinDigits($text)) ? Fmt::money(Persian::latinDigits($text)) : Fmt::e($text),
            'card' => Fmt::ltr(self::grouped(BankCard::normalize($text))),
            'premium_emoji' => '✅ دارد',
            'url', 'host', 'email', 'path', 'list' => Fmt::ltr($text),
            'textarea' => Fmt::e(Fmt::cut($text, 60)),
            default => ($field['ltr'] ?? false) === true ? Fmt::ltr(Fmt::cut($text, 60)) : Fmt::e(Fmt::cut($text, 60)),
        };
    }

    /** A card's number as the panel's form shows it, in groups of four («6037 9977 0000 1119»). */
    public static function grouped(string $number): string
    {
        return trim(chunk_split($number, 4, ' '));
    }

    /** A number as a draft holds it, said with every decimal it has («۱٬۵۰۰», «۱٫۵»), none rounded away (HTML). */
    private static function number(string $number): string
    {
        if (!is_numeric($number)) {
            return Fmt::e($number);
        }
        $parts = explode('.', $number, 2);
        $fraction = rtrim($parts[1] ?? '', '0');

        return Fmt::number($parts[0]) . ($fraction === '' ? '' : '٫' . Fmt::digits($fraction));
    }

    /**
     * Whether a blank secret would keep the stored one although a field it is bound to moved, which the API refuses: its
     * `moved` words are said before the save.
     *
     * @param array<string, mixed> $field
     * @param array<string, string|bool> $draft
     * @param array<string, mixed>|null $stored
     */
    public function moved(array $field, array $draft, ?array $stored): bool
    {
        return self::movedOf($field, $this->fields, $draft, $stored ?? []);
    }

    /**
     * What an admin typed (or sent) for the field, as the draft keeps it: the fields it changes by name — a premium
     * emoji's id, and its plain emoji put at the start of the name it is for.
     *
     * @param array<string, mixed> $field
     * @param array<string, string|bool> $draft
     * @return array<string, string|bool>
     * @throws ApiRefusal 422 under the field's name for what is no value of it
     */
    public function read(array $field, Answer $answer, array $draft): array
    {
        $name = self::name($field);
        $refused = static fn(string $message): ApiRefusal => ApiRefusal::typed($name, $message);
        if ($field['type'] === 'premium_emoji') {
            $for = (string) (((array) ($field['bound_to'] ?? []))[0] ?? 'name');
            [$title, $emoji] = NameEmoji::read($answer, (string) ($draft[$for] ?? ''));

            return [$name => $emoji, $for => $title];
        }
        $value = match ($field['type']) {
            'number' => (string) ($answer->integer() ?? throw $refused(Words::NOT_NUMBER)),
            'decimal' => $answer->decimal() ?? throw $refused('یک عدد بنویسید، مثل ۱۰ یا ۱٫۵.'),
            'amount' => (string) ($answer->amount(Unit::Toman) ?? throw $refused(Words::NOT_TOMAN)),
            'list' => $answer->numbers() !== [] ? implode(', ', $answer->numbers()) : throw $refused('عددها را با فاصله یا «،» جدا بنویسید.'),
            'card' => BankCard::normalize($answer->text()) ?: throw $refused('شماره کارت را به عدد بنویسید.'),
            'url', 'host', 'email', 'path' => $answer->latin(),
            'toggle' => self::yes($answer->text()) ?? throw $refused('«بله» یا «خیر» بنویسید، یا یکی از دکمه‌ها را بزنید.'),
            'choice' => self::pick($field, $answer->text()) ?? throw $refused('یکی از دکمه‌ها را بزنید.'),
            default => self::isSecret($field) ? self::seal($answer->text(), $this->crypt) : (($field['ltr'] ?? false) === true ? $answer->latin() : $answer->text()),
        };
        $changes = [$name => $value];
        if (self::isSecret($field)) {
            $changes['clear_' . $name] = false;
        }

        return $changes;
    }

    /**
     * A choice's label for `$value`; null for none.
     *
     * @param array<string, mixed> $field
     */
    public static function option(array $field, string $value): ?string
    {
        return self::options($field)[$value] ?? null;
    }

    /**
     * A choice's values, in order.
     *
     * @param array<string, mixed> $field
     * @return list<string>
     */
    public static function values(array $field): array
    {
        return array_map(strval(...), array_keys(self::options($field)));
    }

    /**
     * A choice typed by its label or its value; null for none of them.
     *
     * @param array<string, mixed> $field
     */
    private static function pick(array $field, string $typed): ?string
    {
        $typed = trim(Persian::latinDigits($typed));
        foreach (self::options($field) as $value => $label) {
            if (in_array($typed, [(string) $value, trim($label)], true)) {
                return (string) $value;
            }
        }

        return null;
    }

    /** «بله» or «خیر» (on or off) typed; null for neither. */
    private static function yes(string $typed): ?bool
    {
        return match (mb_strtolower(trim($typed))) {
            'بله', 'آره', 'روشن', 'yes', 'on', '1' => true,
            'خیر', 'نه', 'خاموش', 'no', 'off', '0' => false,
            default => null,
        };
    }

    /**
     * What identifies a field's value, as the API compares a bound secret's fields: a number its digits, an address its
     * origin, a host in lower case, without brackets.
     *
     * @param array<string, mixed> $field
     */
    private static function identity(array $field, mixed $value): string
    {
        $text = trim(Persian::latinDigits(is_scalar($value) ? (string) $value : ''));

        return match ($field['type']) {
            'host' => trim(strtolower($text), '[]'),
            'number' => preg_replace('/\D/', '', $text) ?? '',
            'url' => self::origin($text),
            default => $text,
        };
    }

    /** An address's scheme, host and port, in lower case. */
    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return strtolower($url);
        }

        return strtolower(($parts['scheme'] ?? '') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
    }
}
