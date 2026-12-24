<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * One thing RecipeBuilder found, guessed or could not find of a recipe: its place in the recipe (`part`: `auth`,
 * `requests.create`, `user.used.unit`, `errors.not_found` …), that place in the editor's words, how sure it is —
 * `found` (the description says it plainly), `guessed` (by names and shapes), `confirm` (the owner must say it is so:
 * every unit and time format the description does not state, every guessed "no limit") or `missing` (the owner fills it
 * in the editor) —, why in plain Persian, and the part of the description it came from.
 */
final readonly class Finding
{
    public const FOUND = 'found';
    public const GUESSED = 'guessed';
    public const CONFIRM = 'confirm';
    public const MISSING = 'missing';

    public function __construct(
        public string $part,
        public string $label,
        public string $state,
        public string $note,
        /** `POST /users`, `components.securitySchemes.Bearer` …; null for none. */
        public ?string $source = null,
    ) {}

    /** @return array{part: string, label: string, state: string, note: string, source: string|null} */
    public function toArray(): array
    {
        return ['part' => $this->part, 'label' => $this->label, 'state' => $this->state, 'note' => $this->note, 'source' => $this->source];
    }
}
