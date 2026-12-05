<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Core\Exceptions\ValidationException;
use App\Modules\Imports\Budget;
use App\Modules\Imports\Enums\ImportPhase;
use App\Modules\Imports\Enums\ImportStage;
use App\Modules\Imports\Exceptions\ImportRefusedException;
use App\Modules\Imports\Models\Import;

/**
 * An import an earlier version read — its survey without a kind this version counts, its staged copy without what this
 * one reads — is never written on guesses: in review, its start is refused and the review counts the new kinds as none;
 * under way across the update, it stops in the owner's words, what came staying.
 */
final class ReadBeforeTest extends ImportTestCase
{
    public function testAnImportReadByAnEarlierVersionIsNotStartedAndItsReviewCountsTheNewKindsAsNone(): void
    {
        $import = $this->readBefore($this->reviewed());

        try {
            $this->imports()->start($import);
            self::fail('started an import read by an earlier version');
        } catch (ValidationException $e) {
            self::assertSame(['import' => [ImportRefusedException::READ_BEFORE]], $e->errors());
        }
        self::assertSame(ImportPhase::Review, $import->refresh()->phase);

        $counts = $this->imports()->present($import)['survey']['counts'];
        self::assertSame([0, 0, 0], [$counts['settings'], $counts['payment_methods'], $counts['emojis']], 'the review draws no «NaN» for a kind the survey never counted');
    }

    public function testAnImportUnderWayAcrossTheUpdateStopsInTheOwnersWords(): void
    {
        $import = $this->readBefore($this->reviewed());
        $import->forceFill(['phase' => ImportPhase::Importing, 'stage' => ImportStage::Cards, 'cursor' => 0, 'counts' => []])->save();

        $this->step($import, Budget::unlimited());

        $import->refresh();
        self::assertSame([ImportPhase::Failed, ImportRefusedException::READ_BEFORE], [$import->phase, $import->error]);
    }

    /** Still reading across the update — its staged rows an earlier version's, secrets as they were —: it stops so too. */
    public function testAnImportAnEarlierVersionWasReadingStopsInTheOwnersWords(): void
    {
        $import = $this->reviewed();
        $import->forceFill(['phase' => ImportPhase::Reading, 'survey' => null, 'reading' => ['kind' => 'sql', 'entry' => null, 'offset' => 0, 'skip' => 0, 'size' => 10]])->save();

        $this->step($import, Budget::unlimited());

        $import->refresh();
        self::assertSame([ImportPhase::Failed, ImportRefusedException::READ_BEFORE], [$import->phase, $import->error]);
    }

    /** The import as an earlier version left it: its survey's counts without the kinds this version added. */
    private function readBefore(Import $import): Import
    {
        $survey = $import->survey ?? [];
        $survey['counts'] = array_diff_key((array) ($survey['counts'] ?? []), array_flip(['test_usage', 'payment_methods', 'method_rules', 'cashback', 'settings', 'tutorials', 'tickets', 'emojis']));
        $import->forceFill(['survey' => $survey])->save();

        return $import;
    }
}
