<?php

declare(strict_types=1);

namespace App\Modules\Updates;

use App\Modules\Updates\Exceptions\UpdateRefusedException;

/**
 * A release's signed manifest (release.json, written by scripts/release.php): version, zip name, size and sha256, the
 * PHP and extensions it needs — since 0.7.1 the releases of each PHP branch it runs on too —, and the top-level paths it
 * replaces. Nothing in it is believed before the release key's signature verifies, and it must be the release asked
 * for — one signed for another version is no update.
 */
final class Manifest
{
    /** The largest zip a release is taken as: one is a few tens of MB. */
    public const MAX_BYTES = 150 * 1024 * 1024;

    public const UNSIGNED = 'امضای فایل‌های این نسخه با کلید AmoBot جور نیست؛ این فایل‌ها نصب نمی‌شوند.';

    public const NOT_THIS_RELEASE = 'فایل مشخصات این نسخه (release.json) با خود نسخه جور نیست؛ نصب نمی‌شود.';

    /** Paths every release replaces and every version has. */
    public const ESSENTIAL = ['app', 'bootstrap', 'public', 'vendor'];

    /** Paths no release replaces: the shop's configuration and its files. */
    private const KEPT = ['config.php', 'storage'];

    /** A top-level path: a plain name, or the root's .htaccess. */
    private const PATH = '/^(?:\.htaccess|[A-Za-z0-9][A-Za-z0-9._-]*)$/D';

    /**
     * @param list<string> $extensions
     * @param list<string> $paths
     */
    private function __construct(
        public readonly string $version,
        /** The zip's name: amobot-<version>.zip. */
        public readonly string $file,
        public readonly int $size,
        public readonly string $sha256,
        /** The oldest PHP it runs on ("8.3.36"). */
        public readonly string $php,
        /** The PHP extensions it needs (composer.json's ext-*), by name. */
        public readonly array $extensions,
        /** The app's top-level folders and files it replaces — never config.php nor storage/. */
        public readonly array $paths,
        /**
         * By PHP branch, its oldest release the release runs on (Support\PhpVersion::MINIMUMS as it shipped): none in a
         * release made before 0.7.1, which named only the oldest PHP.
         *
         * @var array<string, string>
         */
        public readonly array $phpMinimums,
    ) {}

    /**
     * `$paths` in the order every updater swaps them, 0.12.1's too, which take the manifest's: public/ first, so the
     * release's own index.php answers from then on and finishes a swap that is cut short (CutInstall); the root's
     * .htaccess last, since what the host wrote into it (the PHP version) is carried over once all are swapped.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public static function inSwapOrder(array $paths): array
    {
        $place = static fn(string $path): int => ['public' => 0, '.htaccess' => 2][$path] ?? 1;
        usort($paths, static fn(string $a, string $b): int => [$place($a), $a] <=> [$place($b), $b]);

        return $paths;
    }

    /**
     * The manifest of release `$version`, once `$key`'s signature over its bytes verifies and it is that release's.
     *
     * @throws UpdateRefusedException when it is not signed by the key, or not that release's manifest
     */
    public static function verified(string $json, string $signature, ReleaseKey $key, string $version): self
    {
        if (!$key->signed($json, $signature)) {
            throw UpdateRefusedException::refused(self::UNSIGNED);
        }

        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];
        $text = static fn(string $field): string => is_string($data[$field] ?? null) ? $data[$field] : '';
        $size = is_int($data['size'] ?? null) ? $data['size'] : 0;
        $extensions = self::names($data['extensions'] ?? null, '/^[a-z0-9_]+$/D');
        $paths = self::names($data['paths'] ?? null, self::PATH);
        $minimums = self::minimums($data['php_minimums'] ?? []);

        $isThisRelease = $text('version') === $version
            && $text('file') === "amobot-{$version}.zip"
            && $size > 0 && $size <= self::MAX_BYTES
            && preg_match('/^[0-9a-f]{64}$/D', $text('sha256')) === 1
            && preg_match('/^\d+\.\d+(\.\d+)?$/D', $text('php')) === 1
            && $extensions !== null
            && $minimums !== null
            && $paths !== null && count(array_unique($paths)) === count($paths)
            && array_diff(self::ESSENTIAL, $paths) === [] && array_intersect(self::KEPT, $paths) === [];
        if (!$isThisRelease) {
            throw UpdateRefusedException::refused(self::NOT_THIS_RELEASE);
        }

        return new self($version, $text('file'), $size, $text('sha256'), $text('php'), $extensions, $paths, $minimums);
    }

    /** @return array<string, string>|null By branch ("8.3"), a release of it ("8.3.36"); null when it is anything else */
    private static function minimums(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $minimums = [];
        foreach ($value as $branch => $minimum) {
            if (!is_string($minimum) || preg_match('/^(\d+\.\d+)\.\d+$/D', $minimum, $match) !== 1 || $match[1] !== (string) $branch) {
                return null;
            }
            $minimums[$match[1]] = $minimum;
        }

        return $minimums;
    }

    /** @return list<string>|null The value when it is a list of names each `$pattern` takes; null otherwise */
    private static function names(mixed $value, string $pattern): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        foreach ($value as $name) {
            if (!is_string($name) || preg_match($pattern, $name) !== 1) {
                return null;
            }
        }

        /** @var list<string> $value */
        return $value;
    }
}
