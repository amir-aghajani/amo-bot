<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * Where a client's config links are in the configs request's answer (`configs_answer`): `json` — the value at `path`, a
 * list of links or one text of lines —, or `text` — the whole body, its lines or base64 of them (path "").
 */
final readonly class ConfigsAnswer
{
    public const JSON = 'json';
    public const TEXT = 'text';

    /** Where the configs are, in the editor's words (the «خواندن جواب» tab, the configs request's answer). */
    public const WHERE = 'خواندن جواب › جای کانفیگ‌ها در جواب';

    public function __construct(
        public string $path,
        public string $format,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['path', 'format']);
        if ($raw === null) {
            return null;
        }
        $path = $problems->path($raw['path'] ?? '', self::WHERE);
        $format = $problems->choice($raw['format'] ?? null, 'خواندن جواب › نوع جواب', [self::JSON, self::TEXT]);
        if ($format === self::TEXT && $path !== null && $path !== '') {
            $problems->add(self::WHERE, 'جواب «متن خط‌به‌خط یا base64» همه بدنه است؛ جای کانفیگ‌ها را خالی بگذارید.');

            return null;
        }

        return $path === null || $format === null ? null : new self($path, $format);
    }

    /** @return array{path: string, format: string} */
    public function toArray(): array
    {
        return ['path' => $this->path, 'format' => $this->format];
    }
}
