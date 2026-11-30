<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Modules\Imports\Records\ImportedCard;
use App\Modules\Imports\Records\ImportedCustomer;
use App\Modules\Payments\Models\PaymentCard;

/**
 * An import never shows a card limited to customer groups to everyone: a card it adds to the shop's card-to-card method
 * is for everyone (switched off, for the owner to look over), and the method's other cards keep their groups — a group
 * of the other bot's found by the name of one a card is limited to changes nothing of it.
 */
final class CardsKeepTheirGroupsTest extends ImportTestCase
{
    public function testACardAnImportAddsLeavesTheOtherCardsGroupsAsTheyAre(): void
    {
        $method = $this->cardMethod();
        $vip = $this->customerGroup('VIP');
        $method->cards()->firstOrFail()->groups()->attach($vip->id);
        $this->migrator->customers = [new ImportedCustomer('9', 9009, group: 'VIP')];
        $this->migrator->cards = [new ImportedCard('k1', '6273530011220004', 'رضا', 'ملی')];

        $this->importAll();

        $cards = $method->cards()->with('groups')->get()->mapWithKeys(static fn(PaymentCard $card): array => [$card->number => [$card->groups->modelKeys(), $card->enabled]])->all();
        self::assertSame(['6037997700001119' => [[$vip->id], true], '6273530011220004' => [[], false]], $cards, 'the shop\'s card still for VIP alone; the one brought for everyone, switched off');
    }
}
