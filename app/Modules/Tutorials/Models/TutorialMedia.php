<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Models;

use App\Core\Database\StampsEachSave;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Tutorials\Enums\MediaKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A picture, video, GIF, file or link of a tutorial guide. A file is held by any of: a file on the host (`path`, under the
 * tutorials' folder, the shop's own sub-folder), uploaded in a panel or downloaded from Telegram; and a Telegram file id
 * (`telegram_file_id`) — one bot's alone (`telegram_bot`, that bot's Telegram id: after a token change it is stale). A
 * link is its `url` and its button's `label`. An item with neither file nor a file id of the bot as it is now is skipped
 * quietly where it is shown.
 *
 * @property int $id
 * @property int $guide_id
 * @property MediaKind $kind
 * @property string|null $path The file's name in the tutorials' folder, the shop's sub-folder included
 * @property string|null $file_name The name it was uploaded or sent with, cleaned
 * @property string|null $mime
 * @property int|null $size Bytes
 * @property string|null $telegram_file_id
 * @property string|null $telegram_bot The Telegram id of the bot `telegram_file_id` belongs to
 * @property string|null $url A link's address (http/https)
 * @property string|null $label A link's button text
 * @property string|null $caption Telegram HTML; null for none
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TutorialGuide $guide
 */
class TutorialMedia extends Model
{
    use BelongsToBot;
    use StampsEachSave;

    protected $table = 'tutorial_media';

    protected $fillable = ['guide_id', 'kind', 'path', 'file_name', 'mime', 'size', 'telegram_file_id', 'telegram_bot', 'url', 'label', 'caption', 'sort'];

    /** @var array<string, string> */
    protected $casts = [
        'guide_id' => 'integer',
        'kind' => MediaKind::class,
        'size' => 'integer',
        'sort' => 'integer',
    ];

    /**
     * Its kind, read as stored; null for one this version does not know (a row restored from a newer one), for which the
     * cast throws.
     */
    public function storedKind(): ?MediaKind
    {
        $kind = $this->getAttributes()['kind'] ?? null;

        return is_string($kind) ? MediaKind::tryFrom($kind) : null;
    }

    /** Whether the bot of that Telegram id (null: none known) holds the item: a file id is one bot's alone. */
    public function heldBy(?int $bot): bool
    {
        return $bot !== null && $this->telegram_file_id !== null && $this->telegram_bot === (string) $bot;
    }

    /** @return BelongsTo<TutorialGuide, $this> */
    public function guide(): BelongsTo
    {
        return $this->belongsTo(TutorialGuide::class, 'guide_id');
    }
}
