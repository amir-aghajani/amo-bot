<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Hiddify;

use App\Core\Security\Encrypter;
use App\Core\Support\Files;

/**
 * The user path one server's Hiddify panel told the shop (HiddifyProvider::clientPath(): its users page, or all-configs
 * before 14 — answers that carry every user), kept across requests for KEEP_SECONDS, so a panel is not asked for it by
 * every PHP request: a file under the container's `panel.tokens` (storage/cache/panel-tokens), beside what other panels
 * gave the shop. An answer that did not come in time is kept too, for NONE_SECONDS (keepNone()): a big panel's page of
 * every user is not waited for by every sale; meanwhile the path told before is served, if one was within STALE_SECONDS
 * (a slow page does not stop the server's sales), else none. The file is named by a keyed hash (Encrypter::mac()) of what the
 * path was told to — the server, the panel's address and the admin's key —, so a changed one asks again and the name
 * gives none of it away; the path itself is in every customer's link, and kept as it is. A connection test asks afresh
 * (forget()). An unwritable folder, an unreadable file or no APP_KEY keeps nothing, never an error: the panel is then
 * asked as it would be without.
 */
final class HiddifyPaths
{
    /** How long a path is kept: a panel's user path changes only when its admin changes it. */
    public const KEEP_SECONDS = 86_400;

    /** How long an answer that did not come in time is kept: a few minutes. */
    public const NONE_SECONDS = 300;

    /** How long past its day a path told is still served while the panel's answers are late. */
    public const STALE_SECONDS = 7 * 86_400;

    /** The keyed hash's purpose: a key derived for these file names alone. */
    private const PURPOSE = 'hiddify-path';

    private const SUFFIX = '.path';

    public function __construct(
        private readonly Encrypter $encrypter,
        /** Where the paths are kept (the container's `panel.tokens`); '' keeps none. */
        private readonly string $directory,
        /** What the path is told to: the server, the panel's address and the admin's key. */
        #[\SensitiveParameter]
        private readonly string $toldTo,
    ) {}

    /**
     * The path kept while it has time left; false while an answer that did not come in time is (keepNone()); null
     * otherwise (one past its time is deleted).
     */
    public function find(): string|false|null
    {
        $file = $this->file();
        if ($file === null) {
            return null;
        }

        $kept = $this->read($file);
        if ($kept === null || $kept['until'] <= now()->getTimestamp()) {
            if (!self::lasts($kept)) {
                Files::delete($file);
            }

            return null;
        }

        return $kept['path'] === '' ? false : $kept['path'];
    }

    /** Keep `$path`, told now, and delete the kept ones past their time. */
    public function keep(string $path): void
    {
        $this->write($path, self::KEEP_SECONDS, now()->getTimestamp());
    }

    /**
     * Keep that the panel's answer did not come in time: it is not asked again for NONE_SECONDS, and the path told before
     * (within STALE_SECONDS of its telling) is served till then — none if there is no such path.
     */
    public function keepNone(): void
    {
        $file = $this->file();
        $kept = $file === null ? null : $this->read($file);
        if ($kept !== null && $kept['path'] !== '' && self::lasts($kept)) {
            $this->write($kept['path'], self::NONE_SECONDS, $kept['told']);
        } else {
            $this->write('', self::NONE_SECONDS, now()->getTimestamp());
        }
    }

    /** Drop the path kept (or the none): the next one is asked of the panel. */
    public function forget(): void
    {
        $file = $this->file();
        if ($file !== null) {
            Files::delete($file);
        }
    }

    /** Keep `$path` ('' for none), told at `$told`, for `$seconds`, and delete the kept ones past their time. */
    private function write(string $path, int $seconds, int $told): void
    {
        $file = $this->file();
        if ($file === null) {
            return;
        }

        try {
            Files::writeAtomically($file, (string) json_encode(['path' => $path, 'until' => now()->getTimestamp() + $seconds, 'told' => $told]));
        } catch (\RuntimeException) {
            return;
        }

        foreach (glob($this->directory . '/*' . self::SUFFIX) ?: [] as $other) {
            $kept = $this->read($other);
            if (($kept === null || $kept['until'] <= now()->getTimestamp()) && !self::lasts($kept)) {
                Files::delete($other);
            }
        }
    }

    /** The file of this server's path; null without a folder or APP_KEY. */
    private function file(): ?string
    {
        if ($this->directory === '') {
            return null;
        }

        try {
            return $this->directory . '/' . $this->encrypter->mac($this->toldTo, self::PURPOSE) . self::SUFFIX;
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * What the file keeps: its path ('' for none), till when, and when the path was told; null for a file unreadable.
     *
     * @return array{path: string, until: int, told: int}|null
     */
    private function read(string $file): ?array
    {
        $kept = json_decode((string) Files::read($file), true);
        if (!is_array($kept) || !is_string($kept['path'] ?? null) || !is_int($kept['until'] ?? null)) {
            return null;
        }

        return ['path' => $kept['path'], 'until' => $kept['until'], 'told' => is_int($kept['told'] ?? null) ? $kept['told'] : $kept['until'] - self::KEEP_SECONDS];
    }

    /**
     * Whether a path kept may still be served while the panel's answers are late: one told within its day and
     * STALE_SECONDS.
     *
     * @param array{path: string, until: int, told: int}|null $kept
     */
    private static function lasts(?array $kept): bool
    {
        return $kept !== null && $kept['path'] !== '' && $kept['told'] + self::KEEP_SECONDS + self::STALE_SECONDS > now()->getTimestamp();
    }
}
