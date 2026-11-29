<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\HttpTestCase;

/**
 * The panel's settings search opens a few settings the server draws (resources/panel/src/lib/settings-search/
 * server-settings.ts, written by hand): each must name a field the schedule screen really draws — its DOM id
 * `schedule_<name>`, its label word for word, under its task's title —, so a field renamed or reworded here fails until
 * the panel's copy follows.
 */
final class PanelServerSettingsTest extends HttpTestCase
{
    private const SOURCE = 'resources/panel/src/lib/settings-search/server-settings.ts';

    public function testEveryScheduleSettingThePanelsSearchOpensIsOneTheScheduleDrawsInTheSameWords(): void
    {
        $this->loginAsAdmin();
        $drawn = [];
        foreach ($this->decode($this->get('/api/admin/schedule'))['schedule']['tasks'] as $task) {
            foreach ($task['fields'] as $field) {
                $drawn['schedule_' . $field['name']] = ['title' => $field['label'], 'card' => $task['title']];
            }
        }

        $settings = self::settingsOf('/settings/schedule');
        self::assertNotSame([], $settings, 'the schedule\'s settings read from ' . self::SOURCE);
        foreach ($settings as $setting) {
            $key = $setting['key'] ?? '';
            self::assertArrayHasKey($key, $drawn, "«{$key}» is no field the schedule draws.");
            self::assertSame($key, $setting['anchor'] ?? null, "«{$key}»: its DOM id is its key.");
            self::assertSame($drawn[$key], ['title' => $setting['title'] ?? null, 'card' => $setting['card'] ?? null], "«{$key}»: the label and the task as the schedule words them.");
        }
    }

    /**
     * The settings server-settings.ts lists under `$address`, each a map of its quoted fields.
     *
     * @return list<array<string, string>>
     */
    private static function settingsOf(string $address): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . self::SOURCE);
        $start = strpos($source, "'{$address}': [");
        self::assertNotFalse($start, "{$address} is not in " . self::SOURCE);
        $end = strpos($source, "\n  ],", $start);
        self::assertNotFalse($end);
        preg_match_all('/\{([^{}]*)\}/u', substr($source, $start, $end - $start), $objects);

        return array_map(static function (string $body): array {
            preg_match_all("/(\\w+): '([^']*)'/u", $body, $pairs);

            return array_combine($pairs[1], $pairs[2]);
        }, $objects[1]);
    }
}
