<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedEmoji;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Emoji\EmojiMap;
use App\Modules\Telegram\Models\CustomEmoji;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;

/**
 * The premium emoji stage: each plain emoji's premium one added to the shop's «ایموجی پرمیوم متن‌ها» map through the
 * map's own form (EmojiMap::save(): one emoji drawn as one, a premium emoji once, its most), its switch left as the owner
 * keeps it. A plain emoji the shop gives a premium one already is the owner's: left as it is. The map is read afresh for
 * each one — the settings a process read once are not what the owner may have saved since in the panel. The premium
 * emoji joins the editors' picker too (custom_emojis), as the map wants of one new to it — how Telegram draws it is
 * learnt when the panel first shows it, never asked during the import.
 */
final class EmojiWriter
{
    private const KIND = 'emojis';

    public function __construct(
        private readonly EmojiMap $map,
        private readonly Settings $settings,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    public function write(Run $run, ImportedEmoji $emoji): void
    {
        // Found before the transaction, whose first plain read fixes what its later ones see: the map is read after the lock.
        $row = Setting::query()->where('bot_id', CurrentBot::id())->where('key', EmojiMap::KEY)->value('id');
        try {
            $placed = $this->db->transaction(function () use ($run, $emoji, $row): ProblemReason|bool {
                if ($row !== null) {
                    Setting::query()->whereKey($row)->lockForUpdate()->first();
                }

                return $this->place($run, $emoji);
            });
        } catch (ValidationException $e) {
            $run->skipped(self::KIND, $emoji->key, ProblemReason::Refused, Text::isolated($emoji->emoji) . ': ' . Run::words($e));

            return;
        }
        if ($placed === true) {
            $run->created(self::KIND);
        } elseif ($placed === false) {
            $run->linked(self::KIND);
        } else {
            $run->skipped(self::KIND, $emoji->key, $placed);
        }
    }

    /**
     * The emoji placed in the map as it is now (the settings read again, the map's row held for the write, so an owner's
     * change meanwhile is kept): true when added — its picker's entry, its link and the map's entry together, the map's
     * last —, false when the map has it so already, else why it is left out. Brought once: an entry is no row of its own,
     * so it is known by its link alone, and the map says what became of it.
     */
    private function place(Run $run, ImportedEmoji $emoji): ProblemReason|bool
    {
        $this->settings->refresh();
        $items = $this->map->stored()['items'];
        $mapped = self::mapped($items, $emoji->key);
        if ($this->links->brought($run->import, Links::EMOJI, $emoji->key)) {
            return $mapped === $emoji->emojiId ? false : ($mapped === null ? ProblemReason::Removed : ProblemReason::SetAlready);
        }
        if ($mapped !== null) {
            if ($mapped !== $emoji->emojiId) {
                return ProblemReason::SetAlready;
            }
            $this->links->add($run->import, Links::EMOJI, $emoji->key, null);

            return false;
        }
        CustomEmoji::query()->firstOrCreate(['emoji_id' => $emoji->emojiId], ['emoji' => mb_substr($emoji->emoji, 0, 32)]);
        $this->links->add($run->import, Links::EMOJI, $emoji->key, null);
        $this->map->save(['items' => [...$items, ['emoji' => $emoji->emoji, 'emoji_id' => $emoji->emojiId]]]);

        return true;
    }

    /**
     * The premium emoji the map gives the plain one (by EmojiMap::key()); null for none.
     *
     * @param list<array{emoji: string, emoji_id: string}> $items
     */
    private static function mapped(array $items, string $key): ?string
    {
        foreach ($items as $item) {
            if (EmojiMap::key($item['emoji']) === $key) {
                return $item['emoji_id'];
            }
        }

        return null;
    }
}
