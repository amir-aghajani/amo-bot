<?php

declare(strict_types=1);

namespace App\Modules\Settings\Services;

use App\Core\Database\Ledger;
use App\Core\Exceptions\SettingsChangedException;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Form;
use App\Core\Forms\OpenedSettings;
use App\Modules\Bots\CurrentBot;
use App\Modules\Settings\Models\Setting;

/**
 * Runtime settings kept as JSON in the `settings` table, each bot its own (the current bot unless `$bot` says). A key
 * nobody wrote reads as the caller's default. A process reads a bot's rows once; a long-lived one (bot:poll) calls
 * refresh() to see a panel's changes. Forms are read (read(), present()) and saved whole or not at all (save()).
 */
final class Settings
{
    /** @var array<int, array<string, mixed>> Each bot's rows, read once */
    private array $cache = [];

    public function get(string $key, mixed $default = null, ?int $bot = null): mixed
    {
        $rows = $this->load($bot ?? CurrentBot::id());

        return array_key_exists($key, $rows) ? $rows[$key] : $default;
    }

    /**
     * A field's value, its default while nothing is kept.
     *
     * @template T
     * @param Field<T> $field
     * @return T
     */
    public function read(Field $field, ?int $bot = null): mixed
    {
        return $field->cast($this->get($field->key, null, $bot));
    }

    /** @return array<string, mixed> The group's fields as its screen shows them, by name */
    public function present(Form $group, ?int $bot = null): array
    {
        return $group->present(fn(Field $field): mixed => $this->get($field->key, null, $bot));
    }

    /**
     * Check the group's form and keep every field of it, or nothing; refused when one was changed since the form was
     * opened (OpenedSettings).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException|SettingsChangedException
     */
    public function save(Form $group, array $input, ?int $bot = null): void
    {
        $this->inTurn(function () use ($group, $input, $bot): void {
            $kept = fn(Field $field): mixed => $this->get($field->key, null, $bot);
            OpenedSettings::askForm($group, $input, $kept);
            foreach ($group->check($input, $kept) as $key => $value) {
                $this->set($key, $value, bot: $bot);
            }
        }, $bot);
    }

    /**
     * Run `$save` in a transaction, the bot's settings read anew and no other form of them saved meanwhile: of two saves
     * at once, the second sees what the first kept. The bot's own row is what they wait on — a setting nobody wrote yet
     * has none to lock.
     *
     * @param \Closure(): void $save
     * @param-immediately-invoked-callable $save
     */
    public function inTurn(\Closure $save, ?int $bot = null): void
    {
        $bot ??= CurrentBot::id();
        $db = (new Setting())->getConnection();
        try {
            $db->transaction(function () use ($db, $save, $bot): void {
                $db->table('bots')->where('id', $bot)->lockForUpdate()->value('id');
                unset($this->cache[$bot]);
                $save();
            });
        } catch (\Throwable $e) {
            // What the cache took from the rolled-back writes is not what the table has.
            unset($this->cache[$bot]);

            throw $e;
        }
    }

    public function set(string $key, mixed $value, ?int $bot = null): void
    {
        $bot ??= CurrentBot::id();
        // Populate first: writing one key into an empty cache would make that key the whole cache.
        $this->load($bot);

        $row = ['bot_id' => $bot, 'key' => $key];
        $kept = ['value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
        $setting = Setting::query()->where($row)->first();
        if ($setting !== null) {
            $setting->fill($kept)->save();
        } else {
            // One statement that makes the row or finds another process's: on MySQL two plain inserts of one key can
            // deadlock where forget() has just deleted it. One lost to a deadlock all the same is written again.
            $settings = Setting::query();
            $settings->getConnection()->transaction(static fn(): int => $settings->upsert([$row + $kept], array_keys($row), array_keys($kept)), Ledger::ATTEMPTS);
        }

        $this->cache[$bot][$key] = $value;
    }

    public function forget(string $key, ?int $bot = null): void
    {
        $bot ??= CurrentBot::id();
        $this->load($bot);
        // Found plainly, deleted by its id: a delete that finds nothing would hold up another process's insert of the key.
        $row = Setting::query()->where('bot_id', $bot)->where('key', $key)->value('id');
        if ($row !== null) {
            Setting::query()->whereKey($row)->delete();
        }
        unset($this->cache[$bot][$key]);
    }

    public function refresh(): void
    {
        $this->cache = [];
    }

    /** @return array<string, mixed> The bot's rows, decoded */
    private function load(int $bot): array
    {
        if (!isset($this->cache[$bot])) {
            // Kept once whole: rows the database failed to give must not read as none kept from then on.
            $rows = [];
            foreach (Setting::query()->where('bot_id', $bot)->get() as $row) {
                $rows[$row->key] = $row->value === null ? null : json_decode($row->value, true);
            }
            $this->cache[$bot] = $rows;
        }

        return $this->cache[$bot];
    }
}
