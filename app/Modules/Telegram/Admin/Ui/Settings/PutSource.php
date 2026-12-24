<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui\Settings;

use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Json;

/**
 * A record the panel saves whole (the agency's settings): read from GET `$path`, its values under `$key`, and saved by
 * PUT `$path` with every value and the one changed.
 */
final class PutSource implements SettingsSource
{
    public function __construct(
        private readonly string $path,
        private readonly string $key,
    ) {}

    public function load(Admin $admin): array
    {
        return Json::part($admin->api->get($this->path), $this->key);
    }

    public function save(Admin $admin, array $values, string $field, mixed $value): array
    {
        return Json::part($admin->api->put($this->path, array_replace($values, [$field => $value])), $this->key);
    }
}
