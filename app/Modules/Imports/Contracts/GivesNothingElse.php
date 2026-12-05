<?php

declare(strict_types=1);

namespace App\Modules\Imports\Contracts;

use App\Modules\Imports\Records\ImportedCashbackRule;
use App\Modules\Imports\Records\ImportedEmoji;
use App\Modules\Imports\Records\ImportedMethodRule;
use App\Modules\Imports\Records\ImportedPaymentMethod;
use App\Modules\Imports\Records\ImportedSettings;
use App\Modules\Imports\Records\ImportedTestUse;
use App\Modules\Imports\Records\ImportedTicket;
use App\Modules\Imports\Records\ImportedTutorial;
use App\Modules\Imports\Staging\Staged;

/**
 * The generators of the kinds a migrator may have nothing of — tests taken, payment methods and who may use them,
 * cashback, settings, tutorials, tickets, premium emoji —: none, until a migrator yields its own.
 */
trait GivesNothingElse
{
    /** @return iterable<int, ImportedTestUse> */
    public function testUsage(Staged $staged, int $after = 0): iterable
    {
        return [];
    }

    /** @return iterable<int, ImportedPaymentMethod> */
    public function paymentMethods(Staged $staged, int $after = 0): iterable
    {
        return [];
    }

    /** @return iterable<int, ImportedMethodRule> */
    public function methodRules(Staged $staged, int $after = 0): iterable
    {
        return [];
    }

    /** @return iterable<int, ImportedCashbackRule> */
    public function cashbackRules(Staged $staged, int $after = 0): iterable
    {
        return [];
    }

    /** @return iterable<int, ImportedSettings> */
    public function settings(Staged $staged, int $after = 0): iterable
    {
        return [];
    }

    /** @return iterable<int, ImportedTutorial> */
    public function tutorials(Staged $staged, int $after = 0): iterable
    {
        return [];
    }

    /** @return iterable<int, ImportedTicket> */
    public function tickets(Staged $staged, int $after = 0): iterable
    {
        return [];
    }

    /** @return iterable<int, ImportedEmoji> */
    public function emojis(Staged $staged, int $after = 0): iterable
    {
        return [];
    }
}
