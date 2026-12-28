<?php

declare(strict_types=1);

namespace Tests\Unit\Imports\MirzaBot;

use App\Modules\Imports\Migrators\Faoxima\Panels as FaoximaPanels;
use App\Modules\Imports\Migrators\MirzaBot\Panels as MirzaBotPanels;
use App\Modules\Providers\ProviderRegistry;
use Tests\Fakes\ArrayStaged;
use Tests\TestCase;

/**
 * What an owner is told of a panel of the other bot's that does not come: that the shop has no connector for it only
 * while it has none.
 */
final class PanelKindsTest extends TestCase
{
    /** Kinds that share a connector's key, and are another panel. */
    private const OTHERS = ['guard' => 'the older GuardCore, whose API the Guard connector does not speak'];

    public function testAPanelTheShopHasAConnectorForIsNeverSaidToHaveNone(): void
    {
        $connectors = $this->service(ProviderRegistry::class);
        $told = [];
        foreach ([MirzaBotPanels::class, FaoximaPanels::class] as $panels) {
            $kinds = array_keys((array) (new \ReflectionClassConstant($panels, 'DRIVERS'))->getValue());
            $rows = array_map(static fn(string $kind): array => ['name_panel' => $kind, 'type' => $kind, 'url_panel' => 'https://p.example.com'], $kinds);
            foreach ($panels::of(new ArrayStaged(['marzban_panel' => $rows]))->imported([]) as $panel) {
                if ($panel->driver !== null) {
                    self::assertTrue($connectors->has($panel->driver), $panel->type);
                    self::assertNull($panel->unsupported, $panel->type);

                    continue;
                }
                $has = $connectors->has(strtolower($panel->type)) && !isset(self::OTHERS[$panel->type]);
                self::assertSame(
                    $has ? 'انتقال هنوز این نوع پنل را نمی‌آورد؛ برای فروش روی آن، خودتان سرورش را در «سرورها» اضافه کنید.' : 'این فروشگاه هنوز کانکتوری برای این نوع پنل ندارد.',
                    $panel->unsupported,
                    $panel->type,
                );
                $told[$panel->type] = $has;
            }
        }

        self::assertSame(['WGDashboard', 'ibsng', 'marzneshin'], collect($told)->filter()->keys()->sort()->values()->all());
        self::assertFalse($told['mikrotik']);
        self::assertFalse($told['guard']);
        self::assertFalse($told['jovadpanel']);
    }
}
