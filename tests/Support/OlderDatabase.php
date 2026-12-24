<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Drivers\SqliteDriver;
use App\Core\Database\Schema;
use App\Core\Database\Upgrades;
use App\Core\Installation;
use App\Modules\Bots\Models\Bot;

/** The test's database as an older version of the shop left it (a DatabaseTestCase's). */
trait OlderDatabase
{
    /** Made again as `$version` left it — the first release's tables, brought along by the upgrades since —, with the main bot alone. */
    protected function playDatabaseOf(string $version): void
    {
        foreach (array_reverse($this->service(Schema::class)->tables()) as $table) {
            $this->db()->getSchemaBuilder()->dropIfExists($table);
        }
        $root = $this->app()->basePath();
        (new Schema($this->db(), new SqliteDriver($root), require "{$root}/tests/Fixtures/schema-0.1.0.php"))->create();
        (new Upgrades($this->db()))->run("{$root}/database/upgrades", Installation::FIRST_RELEASE, $version, static function (): void {});
        self::assertSame([Bot::MAIN], $this->db()->table('bots')->pluck('id')->map(intval(...))->all());
    }
}
