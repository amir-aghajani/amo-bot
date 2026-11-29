<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Support;

use App\Modules\Tutorials\Enums\MediaKind;

/**
 * A guide's file as the tutorials' folder keeps it (Services\TutorialFiles): what its media row records, and where it
 * waits, written whole, until its row is saved (TutorialFiles::place()) — or is let go of (TutorialFiles::drop()).
 */
final readonly class KeptFile
{
    /**
     * @param string $path Its name in the folder once in place, the shop's sub-folder included (`tutorial_media.path`)
     * @param string $mime Its type as it is served (FileKinds::DOWNLOAD for a document)
     * @param string|null $fileName The name it came with, cleaned (FileKinds::cleanName())
     * @param string $temporary Where it waits, on the host (a `.part` file of the shop's sub-folder)
     */
    public function __construct(
        public string $path,
        public MediaKind $kind,
        public string $mime,
        public int $size,
        public ?string $fileName,
        public string $temporary,
    ) {}

    /** @return array{path: string, mime: string, size: int} The media row's columns for it. */
    public function columns(): array
    {
        return ['path' => $this->path, 'mime' => $this->mime, 'size' => $this->size];
    }
}
