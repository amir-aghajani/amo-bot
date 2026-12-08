<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\ErrorHandler;
use App\Core\Security\Encrypter;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServiceCredentials;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * «نام کاربری و رمز»: a service's username and password are kept on its row encrypted, as its panel was last read — a part
 * a read does not know keeps the one kept, a read of none leaves them, and an unchanged read writes nothing; what no
 * longer decrypts reads as none. Support sees what is kept on the subscriptions screen; the customer sees their own on
 * the website while its server hands them over, never another's; neither the report group nor a row turned into an
 * array carries them.
 */
final class ServiceCredentialsTest extends HttpTestCase
{
    private const USERNAME = 'vpn_user_77';
    private const PASSWORD = 'Pw7x9Kq2';

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->fakePanel();
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true, configs: true, credentials: true);
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->server = $this->sellingServer('آلمان', ['meta' => ['delivery' => Delivery::Credentials->value]]);
        $this->plan = $this->plan([], $this->server);
    }

    public function testTheyAreKeptEncryptedAsLastReadAndQuietly(): void
    {
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1');
        $stamp = $service->updated_at?->toIso8601String();
        Carbon::setTestNow(now()->addMinute());

        ServiceCredentials::keep($service, new Credentials(self::USERNAME, self::PASSWORD));

        $raw = $this->raw($service);
        self::assertIsString($raw);
        self::assertStringNotContainsString(self::PASSWORD, $raw, 'never at rest as it is');
        self::assertStringNotContainsString(self::USERNAME, $raw);
        self::assertNull(json_decode($raw, true), 'no plain JSON');
        self::assertSame('{"username":"' . self::USERNAME . '","password":"' . self::PASSWORD . '"}', $this->service(Encrypter::class)->decrypt($raw), "the app's own encryption");
        self::assertEquals(new Credentials(self::USERNAME, self::PASSWORD), $service->credentials);
        self::assertEquals(new Credentials(self::USERNAME, self::PASSWORD), $service->fresh()?->credentials, 'written at once, by the row');
        self::assertSame($stamp, $service->fresh()?->updated_at?->toIso8601String(), 'quietly: a later write still tells');

        ServiceCredentials::keep($service, new Credentials(self::USERNAME, null));
        self::assertSame($raw, $this->raw($service), 'a read without the password keeps the one kept, and writes nothing');
        ServiceCredentials::keep($service, new Credentials(self::USERNAME, self::PASSWORD));
        self::assertSame($raw, $this->raw($service), 'nor does a read of the same: each encryption is a new ciphertext');
        ServiceCredentials::keep($service, null);
        ServiceCredentials::keep($service, new Credentials('', ''));
        self::assertSame($raw, $this->raw($service), 'a read of none leaves what is kept');

        ServiceCredentials::keep($service, new Credentials(null, 'n3wPass9'));
        self::assertEquals(new Credentials(self::USERNAME, 'n3wPass9'), $service->fresh()?->credentials, 'a new password, the username kept');
        ServiceCredentials::keep($service, new Credentials('vpn_user_78', ''));
        self::assertEquals(new Credentials('vpn_user_78', 'n3wPass9'), $service->fresh()?->credentials, 'a blank part says nothing');
    }

    /** A part longer than any login — a recipe reading another field as one — is left out: the row always fits its column. */
    public function testAPartLongerThanAnyLoginIsLeftOut(): void
    {
        $service = $this->kept($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $blob = str_repeat('a', ServiceCredentials::PART_MOST + 1);

        ServiceCredentials::keep($service, new Credentials(self::USERNAME, $blob));
        self::assertEquals(new Credentials(self::USERNAME, self::PASSWORD), $service->fresh()?->credentials, 'the password kept as it was');
        ServiceCredentials::keep($service, new Credentials($blob, str_repeat('p', ServiceCredentials::PART_MOST)));
        self::assertEquals(new Credentials(self::USERNAME, str_repeat('p', ServiceCredentials::PART_MOST)), $service->fresh()?->credentials, 'the longest login kept; a longer username left out');
    }

    public function testARowNotMadeYetGetsThemWithItsOwnSave(): void
    {
        $made = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1');
        $new = $made->replicate()->fill(['remote_name' => 'ali_2']);

        ServiceCredentials::keep($new, new Credentials(self::USERNAME, self::PASSWORD));

        self::assertFalse($new->exists, 'nothing written for it…');
        self::assertSame(1, Subscription::query()->count());
        $new->save();
        self::assertEquals(new Credentials(self::USERNAME, self::PASSWORD), $new->fresh()?->credentials, '…until it is saved');
        self::assertNull($made->fresh()?->credentials);
    }

    public function testReadingThemLeavesTheRowAsItIs(): void
    {
        $service = $this->kept($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $raw = $this->raw($service);
        $read = $service->fresh() ?? self::fail('The service is gone.');

        self::assertSame(self::PASSWORD, $read->credentials?->password);
        self::assertFalse($read->isDirty('credentials'), 'a read encrypts nothing again');
        $read->label = 'گوشی من';
        $read->save();
        self::assertSame($raw, $this->raw($service));
    }

    public function testWhatNoLongerDecryptsReadsAsNone(): void
    {
        $this->loginAsAdmin();
        $garbled = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1');
        $garbled->newModelQuery()->whereKey($garbled->id)->toBase()->update(['credentials' => 'not-a-ciphertext']);
        $noJson = $this->subscription($this->ali, $this->plan, $this->server, 'ali_2');
        $noJson->newModelQuery()->whereKey($noJson->id)->toBase()->update(['credentials' => $this->service(Encrypter::class)->encrypt('plain words')]);

        self::assertNull($garbled->fresh()?->credentials, 'APP_KEY changed: none, never an error');
        self::assertNull($noJson->fresh()?->credentials);
        self::assertNull($this->decode($this->get("/api/admin/subscriptions/{$garbled->id}"))['subscription']['credentials'], 'the screen still opens');
    }

    public function testTheSubscriptionsScreenShowsWhatIsKept(): void
    {
        $this->loginAsAdmin();
        $kept = $this->kept($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $none = $this->subscription($this->ali, $this->plan, $this->server, 'ali_2');
        $gone = $this->kept($this->subscription($this->ali, $this->plan, $this->server, 'ali_3', ['status' => SubscriptionStatus::Deleted]));
        $elsewhere = $this->kept($this->subscription($this->ali, $this->plan, $this->sellingServer('پاریس'), 'ali_4'));
        $pair = ['username' => self::USERNAME, 'password' => self::PASSWORD];

        $rows = array_column($this->decode($this->get('/api/admin/subscriptions'))['subscriptions'], null, 'id');

        self::assertSame([$pair, 'credentials'], [$rows[$kept->id]['credentials'], $rows[$kept->id]['delivery']]);
        self::assertNull($rows[$none->id]['credentials'], 'none read');
        self::assertSame($pair, $rows[$gone->id]['credentials'], "a gone service's too, as its link is");
        self::assertSame([$pair, 'subscription'], [$rows[$elsewhere->id]['credentials'], $rows[$elsewhere->id]['delivery']], 'kept, whatever its server hands over now');
        self::assertSame($pair, $this->decode($this->get("/api/admin/subscriptions/{$kept->id}"))['subscription']['credentials']);
    }

    public function testTheCustomerSeesTheirOwnWhileTheServerHandsThemOver(): void
    {
        $this->telegram();
        $website = $this->website();
        $this->bearer($this->customerSession($this->ali));
        $theirs = $this->kept($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $gone = $this->kept($this->subscription($this->ali, $this->plan, $this->server, 'ali_2', ['status' => SubscriptionStatus::Deleted]));
        $linkOnly = $this->kept($this->subscription($this->ali, $this->plan, $this->sellingServer('پاریس'), 'ali_3'));
        $reza = $this->kept($this->subscription($this->customer(['telegram_id' => 7272]), $this->plan, $this->server, 'reza_1'));

        $one = $this->decode($this->get($this->storeApi($website, "/subscriptions/{$theirs->id}")))['subscription'];
        self::assertSame([['username' => self::USERNAME, 'password' => self::PASSWORD], 'credentials', null], [$one['credentials'], $one['delivery'], $one['link']]);

        $page = array_column($this->decode($this->get($this->storeApi($website, '/subscriptions')))['subscriptions'], 'credentials', 'id');
        self::assertSame([$linkOnly->id, $gone->id, $theirs->id], array_keys($page), 'their own alone');
        self::assertNull($page[$gone->id], 'none once its panel no longer has it');
        self::assertNull($page[$linkOnly->id], 'none on a server that hands over the link alone');

        $response = $this->get($this->storeApi($website, "/subscriptions/{$reza->id}"));
        self::assertSame([404, ErrorHandler::NOT_FOUND], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertStringNotContainsString(self::PASSWORD, (string) $response->getBody());
    }

    public function testTheyAreNeverInTheReportGroupNorInARowTurnedIntoAnArray(): void
    {
        $this->telegram();
        $this->reportGroup();
        $service = $this->mirrored($this->kept($this->subscription($this->ali, $this->plan, $this->server, 'ali_1')));

        self::assertArrayNotHasKey('credentials', $service->toArray());
        self::assertStringNotContainsString(self::PASSWORD, $service->toJson());

        $this->renew($service);

        $reports = ReportMessage::query()->get();
        self::assertContains(Topic::Renewals, $reports->pluck('topic')->all(), 'the renewal was reported');
        foreach ($reports as $report) {
            self::assertStringNotContainsString(self::PASSWORD, $report->text, "the {$report->topic->value} report");
            self::assertStringNotContainsString(self::USERNAME, $report->text, "the {$report->topic->value} report");
        }
        self::assertSame(self::PASSWORD, $service->credentials?->password, 'still kept for the customer');
    }

    /** The service with the username and password kept, as a read of its panel keeps them. */
    private function kept(Subscription $service): Subscription
    {
        ServiceCredentials::keep($service, new Credentials(self::USERNAME, self::PASSWORD));

        return $service;
    }

    /** The service's `credentials` column as the database holds it. */
    private function raw(Subscription $service): mixed
    {
        return $service->newModelQuery()->whereKey($service->id)->toBase()->value('credentials');
    }
}
