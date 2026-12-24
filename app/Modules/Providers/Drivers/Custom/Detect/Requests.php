<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Templates;

/**
 * A recipe request made of a described operation: its method and path, its query and header rows and its body (JSON, a
 * form or a multipart form, as the operation takes it), each parameter and property put as what it stands for
 * (Mapping): the user's name or id where the operation names the user, its traffic in the unit decided (Units), its end
 * in the format decided, the package, the switch … — a create's and an update's optional ones too, of the user and its
 * terms; another request's only what it requires. Of two fields of one kind in a body, only the one Mapping picks stands
 * for it, the other named in a `guessed` finding. A required one nothing stands for takes the value the description
 * gives it (its default, its one enum value) — never an invented one: else it is left blank and found missing.
 */
final class Requests
{
    /**
     * What a required value the builder cannot fill is written as: a placeholder there is not, so the recipe is refused —
     * by the editor and the server — until the owner puts the panel's value there.
     */
    public const FILL = '{{fill_in}}';

    /** Header parameters the shop sends itself, or that carry the sign-in. */
    private const OWN_HEADERS = ['authorization', 'content-type', 'accept', 'user-agent', 'host', 'content-length', 'cookie', 'connection'];

    /** The requests that write a user's terms. */
    private const WRITES = ['create', 'update', 'create_on_hold', 'update_on_hold'];

    /** The kinds a body's field stands for, one field each, in the order a field is read as one. */
    private const KINDS = [
        Mapping::SECOND, Mapping::PACKAGE, Mapping::SECRET, Mapping::DAYS, Mapping::TRAFFIC, Mapping::EXPIRE, Mapping::IP_LIMIT,
        Mapping::TELEGRAM, Mapping::COMMENT, Mapping::ENABLED, Mapping::STATUS,
    ];

    /** Each kind a request's body may hold two of, in the editor's words. */
    private const KIND_WORDS = [
        Mapping::TRAFFIC => 'حجم', Mapping::EXPIRE => 'تاریخ پایان', Mapping::DAYS => 'روزها', Mapping::IP_LIMIT => 'تعداد کاربر هم‌زمان',
        Mapping::COMMENT => 'یادداشت', Mapping::ENABLED => 'وضعیت', Mapping::STATUS => 'وضعیت', Mapping::PACKAGE => 'پکیج',
        Mapping::SECOND => 'شناسه دوم', Mapping::SECRET => 'رمز', Mapping::TELEGRAM => 'شناسه تلگرام',
    ];

    /** Each place of a request, in the editor's words. */
    private const PLACES = ['path' => 'مسیر', 'query' => "پارامترهای \u{2068}query\u{2069}", 'header' => 'هدرها', 'cookie' => 'هدرها', 'body' => 'بدنه درخواست'];

    private const NO_BODY = ['type' => 'none', 'json' => '', 'form' => []];

    /** @var array<string, list<string>> The placeholders each request was given */
    private array $placed = [];

    /** Whether the body being made has a field of the end: then a field of days is not one too. */
    private bool $ends = false;

    /** Whether the values being made go in a JSON body, where an unknown contact goes as null rather than blank. */
    private bool $json = false;

    /** @var array<string, Field> The field of each kind in the body being made, as Mapping picks it */
    private array $picked = [];

    /** Whether the values being made are the body's fields (else a parameter's). */
    private bool $inBody = false;

    /** @var array<string, list<string>> The required names of the request being made nothing fills, by where they are */
    private array $missing = [];

    /** The operation the request being made is of. */
    private ?Facts $fact = null;

    /** @var list<array{string, Field, string}> Each request's field sent in a unit: its key, the field, Units' kind */
    private array $measured = [];

    /** @param array{string, string}|null $onOff The words `{{status}}` becomes, switched on and off */
    public function __construct(
        private readonly bool $packages,
        /** The create's field the shop's name for a user goes to. */
        private readonly ?string $nameField,
        private readonly Units $units,
        private readonly Findings $findings,
        private readonly ?array $onOff,
        /** The status field `$onOff` was read from: the same name elsewhere, of no values said, takes them too. */
        private readonly ?string $statusField = null,
    ) {}

    /**
     * The request `$key` made of `$fact` — `$given` setting a parameter or property by its name (a template or a value:
     * `true`, `"active"`; null leaves a body's field out).
     *
     * @param array<string, mixed> $given
     * @return array{method: string, path: string, query: list<array{string, string}>, headers: list<array{string, string}>, body: array{type: string, json: string, form: list<array{string, string}>}}
     */
    public function build(string $key, Facts $fact, array $given = []): array
    {
        $operation = $fact->operation;
        $allowed = Templates::allowed($key, $this->packages);
        $this->placed[$key] = [];
        $this->fact = $fact;
        $this->ends = false;
        $this->json = false;
        $this->picked = [];
        $this->missing = [];

        $path = $this->path($key, $fact, $given, $allowed);
        [$query, $headers] = $this->parameters($key, $fact, $given, $allowed);
        [$values, $durations] = $operation->body === null ? [[], []] : $this->values($key, $fact, $operation->body, $given, $allowed);
        $body = $operation->body === null ? self::NO_BODY : $this->body($key, $operation->body, $values, $fact);
        $this->unfilled($key, $fact, $durations);

        return ['method' => $operation->method, 'path' => $path, 'query' => $query, 'headers' => $headers, 'body' => $body];
    }

    /**
     * Note the required names of request `$key` nothing filled (fill()), by where they are; `$durations` said beside the
     * body's.
     *
     * @param list<string> $durations
     */
    private function unfilled(string $key, Facts $fact, array $durations): void
    {
        foreach ($this->missing as $in => $names) {
            $this->findings->add(
                "requests.{$key}.{$in}",
                Findings::request($key, $this->packages) . ' › ' . self::PLACES[$in],
                Finding::MISSING,
                sprintf(
                    '%s %s را لازم می‌داند، اما فروشگاه مقداری برایش ندارد و آن را از خودش نمی‌سازد. جای آن %s نوشته شد تا دستورها پیش از نوشتن مقدار درست پذیرفته نشوند؛ به جایش مقداری را بنویسید که پنل برای آن می‌خواهد (مثلا شناسه‌ای از پنل).',
                    Findings::API,
                    implode('، ', array_map(Problems::latin(...), $names)),
                    Problems::latin(self::FILL),
                ) . ($in === 'body' && $durations !== [] ? ' ' . implode(' ', $durations) : ''),
                $fact->label(),
            );
        }
    }

    /**
     * The path of request `$key`, each parameter in it filled.
     *
     * @param array<string, mixed> $given
     * @param list<string> $allowed
     */
    private function path(string $key, Facts $fact, array $given, array $allowed): string
    {
        return (string) preg_replace_callback('/\{([^{}]+)\}/', function (array $match) use ($key, $fact, $given, $allowed): string {
            $name = $match[1];
            $parameter = $fact->parameter($name, 'path');
            $value = $given[$name] ?? $this->addressed($key, $fact, 'path', $name, $allowed)
                ?? $this->value($key, $parameter !== null ? Field::ofParameter($parameter) : new Field($name, $name, [], true, 0), $allowed);

            return self::text($value ?? $this->fill('path', $name));
        }, $fact->operation->path);
    }

    /**
     * The query's and the headers' rows of request `$key`: what is given, what names the user, what is required.
     *
     * @param array<string, mixed> $given
     * @param list<string> $allowed
     * @return array{list<array{string, string}>, list<array{string, string}>}
     */
    private function parameters(string $key, Facts $fact, array $given, array $allowed): array
    {
        $rows = ['query' => [], 'header' => []];
        foreach ($fact->operation->parameters as $parameter) {
            [$in, $name] = [$parameter->in, $parameter->name];
            if ($in === 'path' || ($in === 'header' && in_array(strtolower($name), self::OWN_HEADERS, true))) {
                continue;
            }
            $value = $given[$name] ?? $this->addressed($key, $fact, $in, $name, $allowed);
            if ($value === null && !$parameter->required) {
                continue;
            }
            // A recipe sends no cookie: one the panel needs is only said.
            if ($in === 'cookie') {
                $this->fill($in, $name);

                continue;
            }
            $value ??= $in === 'header' && Lexicon::any(Lexicon::words($name), ['idempotency', 'request', 'nonce'])
                ? $this->place($key, in_array('uuid', $allowed, true) ? 'uuid' : 'random')
                : $this->value($key, Field::ofParameter($parameter), $allowed);
            $rows[$in][] = [$name, self::text($value ?? $this->fill($in, $name))];
        }

        return [$rows['query'], $rows['header']];
    }

    /**
     * The values of request `$key`'s body, by field: what is given (null leaves its field out), what names the user, a
     * write's terms, what is required — and, of a required length of time left blank, what it is, so the owner knows what
     * to write.
     *
     * @param array<string, mixed> $given
     * @param list<string> $allowed
     * @return array{array<string, mixed>, list<string>}
     */
    private function values(string $key, Facts $fact, Body $body, array $given, array $allowed): array
    {
        $fields = SchemaFields::body($body->schema);
        $this->ends = array_filter($fields, static fn(Field $field): bool => Mapping::is($field, Mapping::EXPIRE)) !== [];
        $this->json = str_contains(strtolower($body->mediaType), 'json');
        $this->pick($key, $fields, $given, $fact);
        $this->inBody = true;
        $values = [];
        $durations = [];
        foreach ($fields as $field) {
            if (array_key_exists($field->name, $given)) {
                $value = $given[$field->name];
            } else {
                $value = $this->addressed($key, $fact, 'body', $field->name, $allowed)
                    ?? ($field->required || in_array($key, self::WRITES, true) ? $this->value($key, $field, $allowed) : null);
                if ($value === null && $field->required) {
                    $value = $this->fill('body', $field->name);
                    $duration = Mapping::duration($field);
                    if ($duration !== null) {
                        $durations[] = sprintf(
                            '%s به گفته %s مدت اعتبار است%s، نه لحظه پایان، و دستورها مدت را فقط به روز (%s) می‌فرستند؛ اگر پنل مدت را به روز نمی‌گیرد، این پنل با دستورها درست کار نمی‌کند.',
                            Problems::latin($field->name),
                            Findings::API,
                            $duration === 'seconds' ? ' (به ثانیه)' : '',
                            Problems::latin('{{expire_days}}'),
                        );
                    }
                }
            }
            if ($value !== null) {
                $values[$field->name] = $value;
            }
        }
        $this->inBody = false;

        return [$values, $durations];
    }

    /** FILL, `$name` in `$in` noted as one the owner must give. */
    private function fill(string $in, string $name): string
    {
        $this->missing[$in][] = $name;

        return self::FILL;
    }

    /** Whether any request made holds `{{$placeholder}}`. */
    public function sends(string $placeholder): bool
    {
        return in_array($placeholder, array_merge(...array_values($this->placed)), true);
    }

    /**
     * Each field a request sends a traffic or an end by: [the request's key, the field, Units' kind].
     *
     * @return list<array{string, Field, string}>
     */
    public function measured(): array
    {
        return $this->measured;
    }

    /**
     * The placeholders request `$key` was given.
     *
     * @return list<string>
     */
    public function placed(string $key): array
    {
        return $this->placed[$key] ?? [];
    }

    /**
     * Pick the field of each kind among a body's `$fields` (those `$given` aside), and note a kind two of them could be.
     *
     * @param list<Field> $fields
     * @param array<string, mixed> $given
     */
    private function pick(string $key, array $fields, array $given, Facts $fact): void
    {
        $open = array_values(array_filter($fields, static fn(Field $field): bool => !array_key_exists($field->name, $given)));
        foreach (self::KINDS as $kind) {
            $all = Mapping::all($open, $kind);
            if ($all === []) {
                continue;
            }
            $this->picked[$kind] = $all[0];
            if (count($all) > 1 && in_array($key, [...self::WRITES, 'renew', 'add_days', 'rotate'], true)) {
                $this->findings->add(
                    "requests.{$key}.{$kind}",
                    Findings::request($key, $this->packages) . ' › ' . self::PLACES['body'],
                    Finding::GUESSED,
                    sprintf(
                        'برای %s %s گذاشته شد؛ %s هم شبیه آن است و فرستاده نمی‌شود. اگر پنل آن را می‌خواهد، جای‌نما را در ویرایشگر جابه‌جا کنید.',
                        self::KIND_WORDS[$kind],
                        Problems::latin($all[0]->name),
                        implode('، ', array_map(static fn(Field $rival): string => Problems::latin($rival->name), array_slice($all, 1))),
                    ),
                    $fact->label(),
                );
            }
        }
    }

    /**
     * What a parameter or property `$name` in `$in` is when it is the one the operation names its user by: the user's name,
     * or its id as get read it; null for another.
     *
     * @param list<string> $allowed
     */
    private function addressed(string $key, Facts $fact, string $in, string $name, array $allowed): ?string
    {
        $address = $fact->address;
        if ($address === null || $address->in !== $in || $address->name !== $name || $key === 'create') {
            return null;
        }
        $placeholder = $address->kind === Address::NAME ? 'username' : 'id';

        return in_array($placeholder, $allowed, true) ? $this->place($key, $placeholder) : null;
    }

    /** Whether `$field` stands for `$kind`: a parameter whenever it is one; a body's field only the one picked. */
    private function stands(Field $field, string $kind): bool
    {
        return Mapping::is($field, $kind) && (!$this->inBody || ($this->picked[$kind] ?? null) === $field);
    }

    /**
     * Whether `$field` is the status the switch words were read from, by its name elsewhere: of no values of its own, or
     * of values both words are among.
     */
    private function sameStatus(Field $field): bool
    {
        $values = array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', $field->enum());

        return $this->statusField !== null && $this->onOff !== null && $field->name === $this->statusField && !$field->is('boolean')
            && ($values === [] || array_diff($this->onOff, $values) === []);
    }

    /**
     * What `$field` of request `$key` stands for: a placeholder the request may hold, as Mapping reads the field — a
     * create's and an update's terms, switch, note and contact among their optional fields; else, for a required one,
     * the value the description gives it. Null for nothing.
     *
     * @param list<string> $allowed
     */
    private function value(string $key, Field $field, array $allowed): mixed
    {
        $writes = in_array($key, self::WRITES, true);
        $creates = in_array($key, ['create', 'create_on_hold'], true);
        $switchByWords = $this->onOff === ['1', '0'];
        $placeholder = match (true) {
            $field->name === $this->nameField || Mapping::is($field, Mapping::USERNAME) => $creates || $field->required ? 'username' : null,
            $this->stands($field, Mapping::SECOND) => 'second_id',
            $this->stands($field, Mapping::PACKAGE) => 'package',
            $this->stands($field, Mapping::SECRET) => $field->required || $key === 'rotate' ? 'secret' : null,
            $this->stands($field, Mapping::DAYS) => $key === 'add_days' ? 'add_days' : ($writes && !$this->ends ? 'expire_days' : null),
            $this->stands($field, Mapping::TRAFFIC) => $writes ? 'traffic_' . $this->units->of($field, Units::TRAFFIC)->value : null,
            $this->stands($field, Mapping::EXPIRE) => $writes ? self::moment($this->units->of($field, Units::MOMENT)->value) : null,
            $this->stands($field, Mapping::IP_LIMIT) => $writes ? 'ip_limit' : null,
            // A customer without one is a JSON body's null, but a form's blank: there only where it is required.
            $this->stands($field, Mapping::TELEGRAM) => $writes && ($this->json || $field->required) ? 'telegram_id' : null,
            $this->stands($field, Mapping::COMMENT) => $writes ? 'comment' : null,
            // A switch of 1 and 0 goes as the status words 1 and 0; one of true and false as itself.
            $this->stands($field, Mapping::ENABLED) => $writes ? ($field->is('boolean') ? 'enabled' : ($switchByWords ? 'status' : null)) : null,
            $this->stands($field, Mapping::STATUS), $this->sameStatus($field) => $writes && $this->onOff !== null ? 'status' : null,
            Mapping::is($field, Mapping::ID) => $creates && $field->required && $field->format() === 'uuid' ? 'uuid' : null,
            default => null,
        };
        if ($placeholder !== null && in_array($placeholder, $allowed, true)) {
            // Days are days: only a traffic and a moment are sent in a unit decided.
            if (str_starts_with($placeholder, 'traffic_')) {
                $this->measured[] = [$key, $field, Units::TRAFFIC];
            } elseif (str_starts_with($placeholder, 'expire_') && $placeholder !== 'expire_days') {
                $this->measured[] = [$key, $field, Units::MOMENT];
            }

            return $this->place($key, $placeholder);
        }
        // A create's status whose values cannot say "off": its on word — the shop switches the user off after, when it
        // must be.
        if ($key === 'create' && $this->fact !== null && Lexicon::any($field->words(), ['status', 'state']) && !Mapping::is($field, Mapping::STATUS)) {
            $on = Mapping::onWord($field->enum());
            if ($on !== null) {
                $this->findings->add("requests.{$key}.status", Findings::request($key) . ' › ' . self::PLACES['body'], Finding::GUESSED, sprintf(
                    'مقدارهای %s در ساخت «خاموش» ندارند؛ کاربر با %s ساخته می‌شود و فروشگاه اگر باید خاموش باشد، بعد از ساختن خاموشش می‌کند.',
                    Problems::latin($field->name),
                    Problems::latin($on),
                ), $this->fact->label());

                return $on;
            }
        }
        if (!$field->required) {
            return null;
        }
        if (array_key_exists('default', $field->schema)) {
            $default = $field->schema['default'];

            return $default === [] && $field->is('object') ? new \stdClass() : $default;
        }
        $enum = $field->enum();

        return count($enum) === 1 ? $enum[0] : null;
    }

    /** `{{$placeholder}}`, noted as one request `$key` holds. */
    private function place(string $key, string $placeholder): string
    {
        $this->placed[$key][] = $placeholder;

        return '{{' . $placeholder . '}}';
    }

    /**
     * The body of `$values` by name, as the operation takes it: JSON text, form rows or multipart rows; none for an
     * optional body nothing goes in.
     *
     * @param array<string, mixed> $values
     * @return array{type: string, json: string, form: list<array{string, string}>}
     */
    private function body(string $key, Body $body, array $values, Facts $fact): array
    {
        $media = strtolower($body->mediaType);
        $type = match (true) {
            str_contains($media, 'json') => 'json',
            str_contains($media, 'x-www-form-urlencoded') => 'form',
            str_contains($media, 'multipart/form-data') => 'multipart',
            default => null,
        };
        if ($type === null) {
            $this->findings->add(
                "requests.{$key}.type",
                Findings::request($key, $this->packages) . ' › ' . self::PLACES['body'],
                Finding::MISSING,
                sprintf('بدنه این درخواست %s است که دستورها نمی‌فرستند؛ فقط %s، فرم و فرم چندبخشی.', Problems::latin($body->mediaType), Problems::latin('JSON')),
                $fact->label(),
            );
            $type = 'json';
        }
        if ($values === [] && !$body->required) {
            return self::NO_BODY;
        }
        // Fields in a wrapper go back in it: a JSON object under its key, a form's names as `wrapper[name]`.
        $wrapper = SchemaFields::wrapper($body->schema);
        if ($type === 'json') {
            $object = $values === [] ? new \stdClass() : $values;

            return ['type' => 'json', 'json' => (string) json_encode($wrapper === null ? $object : [$wrapper => $object], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), 'form' => []];
        }
        $rows = [];
        foreach ($values as $name => $value) {
            $rows[] = [$wrapper === null ? (string) $name : "{$wrapper}[{$name}]", self::text($value)];
        }

        return ['type' => $type, 'json' => '', 'form' => $rows];
    }

    /** The end's placeholder in time format `$unit`. */
    private static function moment(string $unit): string
    {
        return match ($unit) {
            'unix_ms' => 'expire_unix_ms',
            'iso' => 'expire_iso',
            'date' => 'expire_date',
            'days_left' => 'expire_days',
            default => 'expire_unix',
        };
    }

    /** A value as a path's, a query's, a header's or a form's text: true/false spelled, an object as JSON. */
    private static function text(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            $value === null => '',
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }
}
