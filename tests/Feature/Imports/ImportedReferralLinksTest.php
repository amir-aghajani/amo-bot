<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Modules\Imports\Enums\ImportPhase;
use App\Modules\Imports\Enums\ImportSource;
use App\Modules\Imports\ImportedReferrers;
use App\Modules\Imports\Links;
use App\Modules\Imports\Models\Import;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use Tests\BotTestCase;

/**
 * The referral links of the bot a shop was imported from (`/start <Telegram id>`, MirzaBot's and Faoxima's) still bring
 * referrals, once the same bot's token runs this shop: a newcomer becomes the referral of the customer the import brought
 * under that id, as through their own invite code — but never of a customer the shop had of its own, and never a
 * customer it has already.
 */
final class ImportedReferralLinksTest extends BotTestCase
{
    /** A newcomer's chat: someone other than the fixtures' customer. */
    private const NEWCOMER = 777_000_222;

    /** The Telegram id MirzaBot named the imported customer by, and so linked them as a referrer. */
    private const BROUGHT = 5_012_345_671;

    private User $brought;

    protected function setUp(): void
    {
        parent::setUp();

        $this->referralProgram();
        $this->brought = $this->customer(['telegram_id' => self::BROUGHT]);
        $import = Import::query()->create(['bot_id' => 1, 'migrator' => 'mirzabot', 'source' => ImportSource::Backup, 'phase' => ImportPhase::Done, 'file_name' => 'backup.sql']);
        $this->service(Links::class)->add($import, Links::CUSTOMER, (string) self::BROUGHT, $this->brought->id);
    }

    public function testANewcomerThroughTheOldBotsLinkBelongsToTheCustomerItBroughtWhoIsTold(): void
    {
        $this->send($this->message('/start ' . self::BROUGHT, [], self::NEWCOMER));

        self::assertSame($this->brought->id, User::query()->where('telegram_id', self::NEWCOMER)->firstOrFail()->referred_by);
        self::assertSame([self::text(BotText::ReferralJoined)], $this->telegram()->sentTo(self::BROUGHT), 'told as through their own code');
    }

    public function testWhileTheReferralProgramIsOffTheOldBotsLinkBringsNobody(): void
    {
        $this->referralProgram(enabled: false);

        $this->send($this->message('/start ' . self::BROUGHT, [], self::NEWCOMER));

        self::assertNull(User::query()->where('telegram_id', self::NEWCOMER)->firstOrFail()->referred_by, 'a customer all the same, of nobody');
        self::assertSame([], $this->telegram()->sentTo(self::BROUGHT));
    }

    public function testOnlyACustomerAnImportBroughtIsOneSuchALinkNames(): void
    {
        $own = $this->customer(['telegram_id' => 5_099_999_999]);
        $this->send($this->message('/start ' . $own->telegram_id, [], self::NEWCOMER));
        self::assertNull(User::query()->where('telegram_id', self::NEWCOMER)->firstOrFail()->referred_by, 'the shop\'s own customer: no link of the shop names them by a bare id');

        $this->send($this->message('/start ' . self::BROUGHT, [], self::NEWCOMER));
        self::assertNull(User::query()->where('telegram_id', self::NEWCOMER)->firstOrFail()->referred_by, 'a customer already: registered a moment earlier');

        $this->brought->forceFill(['telegram_id' => 5_012_345_000])->save();
        $this->send($this->message('/start ' . self::BROUGHT, [], self::NEWCOMER + 1));
        self::assertNull(User::query()->where('telegram_id', self::NEWCOMER + 1)->firstOrFail()->referred_by, 'the account brought under that id is someone else\'s now');
        self::assertSame([], $this->telegram()->sentTo(5_012_345_000));
    }

    public function testWhatTheLinkCarriesIsATelegramIdOfSomeoneElse(): void
    {
        $referrers = $this->service(ImportedReferrers::class);

        self::assertNotNull($referrers->codeOf((string) self::BROUGHT, self::NEWCOMER));
        foreach (['', 'ref_' . self::BROUGHT, self::BROUGHT . 'x', '0' . self::BROUGHT, '1234', 'usertest'] as $payload) {
            self::assertNull($referrers->codeOf($payload, self::NEWCOMER), "«{$payload}»");
        }
        self::assertNull($referrers->codeOf(null, self::NEWCOMER));
        self::assertNull($referrers->codeOf((string) self::BROUGHT, self::BROUGHT), 'their own link');
    }
}
