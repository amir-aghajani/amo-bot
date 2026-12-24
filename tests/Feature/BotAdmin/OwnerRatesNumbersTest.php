<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use Tests\BotTestCase;

/**
 * «نرخ ارز» from the bot's management saves through the panel's own route (PanelBridge), so its typed numbers are read
 * as the panel's are: a comma only between groups of three digits, never as the decimal point — a manual rate typed
 * «95000,5» is refused in words, not saved as 950,005 and used at once.
 */
final class OwnerRatesNumbersTest extends BotTestCase
{
    public function testTheBotsSaveReadsACommaOnlyBetweenGroupsOfThree(): void
    {
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $seat = $this->service(AdminSeats::class)->of($this->owner());
        self::assertNotNull($seat);
        $bridge = $this->service(PanelBridge::class)->for($seat);

        try {
            $bridge->patch('/rates/settings', ['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '95000,5', 'markup' => '1,5']]]);
            self::fail('a decimal comma was read');
        } catch (ApiRefusal $refusal) {
            self::assertSame(422, $refusal->status);
            self::assertEqualsCanonicalizing(['currencies.USD.manual_rate', 'currencies.USD.markup'], array_keys($refusal->errors));
            self::assertStringContainsString('برای جدا کردن اعشار از «.» یا «٫» استفاده کنید', $refusal->errors['currencies.USD.manual_rate'][0]);
        }
        self::assertNull($this->service(RateSettings::class)->read()->currency(Currency::USD)->manualRate, 'nothing kept');

        $bridge->patch('/rates/settings', ['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '95,000.5']]]);
        self::assertSame('95000.5', $this->service(RateSettings::class)->read()->currency(Currency::USD)->manualRate);
    }
}
