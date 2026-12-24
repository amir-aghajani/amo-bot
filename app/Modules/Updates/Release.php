<?php

declare(strict_types=1);

namespace App\Modules\Updates;

use App\Core\Application;
use App\Support\Markdown;

/**
 * A release as GitHub lists it: version (from the tag), publish date, notes and attached files. Only informational —
 * what is installed is what the release key signed (Manifest).
 */
final class Release
{
    /** The manifest and signature file names; the zip is zip(). */
    public const MANIFEST = 'release.json';
    public const SIGNATURE = 'release.json.sig';

    /**
     * The most of its notes kept, and shown in the panel (the bot shows fewer: UpdateScreen): all GitHub takes in a
     * release's notes.
     */
    public const NOTES_MAX = 125_000;

    /**
     * @param list<string> $files The files attached to it, by name
     * @param bool $notesCut Whether `$notes` are only the start of its notes: the rest is on its page (url())
     */
    public function __construct(
        public readonly string $version,
        public readonly ?string $publishedAt,
        public readonly string $notes,
        public readonly array $files,
        public readonly bool $notesCut = false,
    ) {}

    /**
     * The release the API describes; null for a draft, a pre-release, or a tag that names no version.
     *
     * @param array<string, mixed> $answer
     */
    public static function fromApi(array $answer): ?self
    {
        $tag = is_string($answer['tag_name'] ?? null) ? $answer['tag_name'] : '';
        if (($answer['draft'] ?? false) !== false || ($answer['prerelease'] ?? false) !== false || preg_match('/^v?(\d+\.\d+\.\d+)$/D', $tag, $version) !== 1) {
            return null;
        }

        $files = [];
        foreach (is_array($answer['assets'] ?? null) ? $answer['assets'] : [] as $asset) {
            if (is_array($asset) && is_string($asset['name'] ?? null)) {
                $files[] = $asset['name'];
            }
        }
        $notes = is_string($answer['body'] ?? null) ? trim(str_replace("\r\n", "\n", $answer['body'])) : '';
        $shown = Markdown::start($notes, self::NOTES_MAX);

        return new self($version[1], self::moment($answer['published_at'] ?? null), $shown, $files, $shown !== $notes);
    }

    /**
     * The release as kept between reads.
     *
     * @return array{version: string, published_at: string|null, notes: string, notes_cut: bool, files: list<string>}
     */
    public function kept(): array
    {
        return ['version' => $this->version, 'published_at' => $this->publishedAt, 'notes' => $this->notes, 'notes_cut' => $this->notesCut, 'files' => $this->files];
    }

    /** The release kept() made; null for anything else. */
    public static function fromKept(mixed $kept): ?self
    {
        if (!is_array($kept) || !is_string($kept['version'] ?? null) || !is_string($kept['notes'] ?? null) || !is_array($kept['files'] ?? null)) {
            return null;
        }

        return new self($kept['version'], self::moment($kept['published_at'] ?? null), $kept['notes'], array_values(array_filter($kept['files'], is_string(...))), ($kept['notes_cut'] ?? false) === true);
    }

    /** Whether it is newer than the version the shop runs. */
    public function isNewer(): bool
    {
        return version_compare($this->version, Application::VERSION, '>');
    }

    /** Whether it carries the zip, the manifest and its signature. */
    public function isInstallable(): bool
    {
        return array_diff([$this->zip(), self::MANIFEST, self::SIGNATURE], $this->files) === [];
    }

    /** Its zip's name. */
    public function zip(): string
    {
        return "amobot-{$this->version}.zip";
    }

    /** Its page on GitHub. */
    public function url(): string
    {
        return 'https://github.com/' . Releases::REPOSITORY . "/releases/tag/v{$this->version}";
    }

    /** @return array{version: string, published_at: string|null, notes: string, notes_cut: bool, url: string} As the update screen shows it */
    public function present(): array
    {
        return ['version' => $this->version, 'published_at' => $this->publishedAt, 'notes' => $this->notes, 'notes_cut' => $this->notesCut, 'url' => $this->url()];
    }

    /** A moment as the API says one (ISO 8601, UTC); null for anything that is none. */
    private static function moment(mixed $value): ?string
    {
        try {
            return is_string($value) ? (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM) : null;
        } catch (\Exception) {
            return null;
        }
    }
}
