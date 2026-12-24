<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Core\Security\Encrypter;
use App\Modules\Bots\CurrentBot;
use App\Modules\Imports\Choices;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedEmoji;
use App\Modules\Imports\Records\ImportedTicket;
use App\Modules\Imports\Records\ImportedTutorial;
use App\Modules\Imports\Writers\EmojiWriter;
use App\Modules\Imports\Writers\Run;
use App\Modules\Imports\Writers\TicketWriter;
use App\Modules\Imports\Writers\TutorialWriter;
use App\Modules\Settings\Models\Setting;
use App\Modules\Support\Enums\TicketStatus;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Services\Tickets;
use App\Modules\Telegram\Emoji\EmojiMap;
use App\Modules\Telegram\Models\CustomEmoji;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Users\Models\User;

/**
 * The stages of what the other bot showed beside its shop: its guides made «آموزش» switched off, under the shop's
 * device of their name or one made for them; its support conversations made its customers' tickets as history —
 * answered or closed, nobody told —; its premium emoji added to «ایموجی پرمیوم متن‌ها», the owner's own left as they
 * are. Each through a step's run, as the import writes it, and once only: a second import brings nothing again.
 */
final class ContentStagesTest extends ImportTestCase
{
    public function testGuidesComeSwitchedOffUnderTheShopsDeviceOfTheirNameOrOneMadeForThem(): void
    {
        $shops = $this->service(Tutorials::class)->createPlatform(['name' => 'دستگاه فروشگاه', 'kind' => 'android']);
        $own = $this->service(Tutorials::class)->createGuide(['platform_id' => $shops->id, 'title' => 'v2rayNG', 'body' => 'متن فروشگاه']);
        $records = [
            new ImportedTutorial('help:1', 'category:دستگاه فروشگاه', 'دستگاه فروشگاه', 'v2rayNG', 'متن ربات قبلی'),
            new ImportedTutorial('help:2', 'category:دستگاه فروشگاه', 'دستگاه فروشگاه', 'Hiddify', '<b>نصب</b> کنید', [['label' => 'Google Play', 'url' => 'https://play.google.com/x']]),
            new ImportedTutorial('help:3', 'list', '📚 آموزش‌ها', 'آیفون'),
        ];

        $run = $this->write($records);

        self::assertSame(['created' => 2, 'linked' => 1, 'skipped' => 0], Run::tally($run->counts())['tutorials']);
        self::assertSame(['متن فروشگاه', true], [$own->refresh()->body, $own->is_active], 'the shop\'s guide of that title, as it was');
        $hiddify = TutorialGuide::query()->where('platform_id', $shops->id)->where('title', 'Hiddify')->sole();
        self::assertSame([$shops->id, '<b>نصب</b> کنید', [['label' => 'Google Play', 'url' => 'https://play.google.com/x']], false], [$hiddify->platform_id, $hiddify->body, $hiddify->links, $hiddify->is_active], 'switched off, for the owner to check first');
        $made = TutorialPlatform::query()->where('name', '📚 آموزش‌ها')->sole();
        self::assertSame([true, false], [$made->is_active, TutorialGuide::query()->where('platform_id', $made->id)->sole()->is_active], 'a device made for them on: it shows once one of its guides is');
        self::assertSame([], $this->telegram()->calls());

        $again = $this->write($records);
        self::assertSame(['created' => 0, 'linked' => 3, 'skipped' => 0], Run::tally($again->counts())['tutorials'], 'brought once');
        self::assertSame(1, TutorialPlatform::query()->where('name', '📚 آموزش‌ها')->count());
    }

    public function testStepsTelegramWouldRefuseComePlainAndALinkTheEditorRefusesIsNamed(): void
    {
        $run = $this->write([new ImportedTutorial('help:1', 'list', '📚 آموزش‌ها', str_repeat('ا', 70), 'a < b <i>', [
            ['label' => 'کانال', 'url' => 'tg://resolve?domain=x'],
            ['label' => str_repeat('ب', 40), 'url' => 'https://example.com/app.apk'],
        ])]);

        $guide = TutorialGuide::query()->where('platform_id', TutorialPlatform::query()->where('name', '📚 آموزش‌ها')->value('id'))->sole();
        self::assertSame([str_repeat('ا', 63) . '…', 'a &lt; b &lt;i&gt;'], [$guide->title, $guide->body], 'a title cut to the editor\'s length; its words, plain');
        self::assertSame([['label' => str_repeat('ب', 31) . '…', 'url' => 'https://example.com/app.apk']], $guide->links);
        $problems = $run->problems();
        self::assertCount(1, $problems);
        self::assertSame(['tutorials', 'help:1', 'refused'], [$problems[0]['kind'], $problems[0]['source_key'], $problems[0]['reason']]);
        self::assertStringContainsString("«کانال» \u{2068}tg://resolve?domain=x\u{2069}: آدرس لینک باید یک آدرس کامل باشد", (string) $problems[0]['detail']);
    }

    public function testAGuideTheShopsDevicesCannotTakeIsNamedAndOneDeletedSinceStaysDeleted(): void
    {
        for ($n = TutorialPlatform::query()->count(); $n < Limits::PLATFORMS; $n++) {
            $this->service(Tutorials::class)->createPlatform(['name' => "دستگاه {$n}"]);
        }
        $problem = $this->write([new ImportedTutorial('help:1', 'list', '📚 آموزش‌ها', 'آیفون')])->problems()[0];
        self::assertSame(['tutorials', 'refused'], [$problem['kind'], $problem['reason']]);
        self::assertStringContainsString('«آیفون»: این فروشگاه به سقف ۲۰ دستگاه رسیده است', (string) $problem['detail']);

        TutorialPlatform::query()->latest('id')->firstOrFail()->delete();
        $this->write([new ImportedTutorial('help:1', 'list', '📚 آموزش‌ها', 'آیفون')]);
        TutorialGuide::query()->where('title', 'آیفون')->delete();
        $later = $this->write([new ImportedTutorial('help:1', 'list', '📚 آموزش‌ها', 'آیفون')]);
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 1], Run::tally($later->counts())['tutorials'], 'deleted by the owner since: never brought back');
        self::assertSame(0, TutorialGuide::query()->where('title', 'آیفون')->count());
    }

    public function testASecondGuideOfOneTitleComesNumberedAndARefusedGuideTakesItsDeviceBack(): void
    {
        $long = str_repeat('ا', 70);
        $records = [
            new ImportedTutorial('help:1', 'list', '📚 آموزش‌ها', 'v2rayNG', 'متن اول'),
            new ImportedTutorial('help:2', 'list', '📚 آموزش‌ها', 'v2rayNG', 'متن دوم', [['label' => 'دانلود', 'url' => 'https://example.com/a.apk']]),
            new ImportedTutorial('help:3', 'list', '📚 آموزش‌ها', $long, 'متن سوم'),
            new ImportedTutorial('help:4', 'list', '📚 آموزش‌ها', $long . 'ب', 'متن چهارم'),
            new ImportedTutorial('help:5', 'category:نو', 'نو', 'Streisand', str_repeat('م', Tutorials::BODY_MAX + 1)),
        ];

        $run = $this->write($records);

        self::assertSame(['created' => 4, 'linked' => 0, 'skipped' => 1], Run::tally($run->counts())['tutorials']);
        self::assertSame(
            [['v2rayNG', 'متن اول'], ['v2rayNG (۲)', 'متن دوم'], [str_repeat('ا', 63) . '…', 'متن سوم'], [str_repeat('ا', 59) . '… (۲)', 'متن چهارم']],
            TutorialGuide::query()->where('platform_id', TutorialPlatform::query()->where('name', '📚 آموزش‌ها')->value('id'))->orderBy('id')->get()->map(static fn(TutorialGuide $guide): array => [$guide->title, $guide->body])->all(),
            'another of the other bot\'s guides of the same title (or the same once cut) a guide of its own, numbered, its words kept',
        );
        self::assertSame([0, null], [TutorialPlatform::query()->where('name', 'نو')->count(), $this->service(Links::class)->target($this->reviewed(), Links::TUTORIAL_DEVICE, 'category:نو')], 'a device made for a guide the editor refused taken back with it');
        self::assertSame([['tutorials', 'help:5', 'refused']], array_map(static fn(array $problem): array => [$problem['kind'], $problem['source_key'], $problem['reason']], $run->problems()));

        $again = $this->write($records);
        self::assertSame(['created' => 0, 'linked' => 4, 'skipped' => 1], Run::tally($again->counts())['tutorials'], 'brought once, numbered as it came');
        self::assertSame(0, TutorialPlatform::query()->where('name', 'نو')->count());
    }

    public function testConversationsComeAsHistoryAnsweredOrClosedAndNobodyIsTold(): void
    {
        $ali = $this->brought('5012345671');
        $records = [
            new ImportedTicket('a1b2', '5012345671', 'سرویس وصل نمیشه', [
                ['staff' => false, 'text' => 'سلام، سرویس وصل نمیشه', 'at' => new \DateTimeImmutable('2025-11-04 06:30:00 UTC')],
                ['staff' => true, 'text' => 'لطفا دوباره امتحان کنید', 'at' => new \DateTimeImmutable('2025-11-04 07:00:00 UTC')],
            ], closed: false),
            new ImportedTicket('c3d4', '5012345671', str_repeat('موضوع ', 30), [['staff' => false, 'text' => str_repeat('م', 4100), 'at' => null]], closed: false),
        ];

        $run = $this->write($records);

        self::assertSame(['created' => 2, 'linked' => 0, 'skipped' => 0], Run::tally($run->counts())['tickets']);
        $answered = Ticket::query()->where('subject', 'سرویس وصل نمیشه')->sole();
        self::assertSame(
            [$ali->id, TicketStatus::Answered, false, '2025-11-04 07:00:00', '2025-11-04 07:00:00', '2025-11-04 06:30:00', null],
            [$answered->user_id, $answered->status, $answered->customer_unread, $answered->last_message_at?->format('Y-m-d H:i:s'), $answered->support_read_at?->format('Y-m-d H:i:s'), $answered->created_at?->format('Y-m-d H:i:s'), $answered->closed_at],
            'answered, read on both sides, at the times the other bot kept',
        );
        self::assertSame(
            [['customer', 'bot', null, '2025-11-04 06:30:00'], ['support', 'manage', null, '2025-11-04 07:00:00']],
            $answered->messages->map(static fn(TicketMessage $message): array => [$message->author->value, $message->channel->value, $message->reviewer, $message->created_at?->format('Y-m-d H:i:s')])->all(),
        );
        $closed = Ticket::query()->whereKeyNot($answered->id)->sole();
        self::assertSame([TicketStatus::Closed, true, true, 4000], [$closed->status, mb_strlen($closed->subject) <= 120, str_ends_with($closed->subject, 'موضوع…'), mb_strlen($closed->messages[0]->body)], 'no answer in it: closed, never waiting on support; held to a ticket\'s lengths, the subject cut at a word');
        self::assertNotNull($closed->closed_at);
        self::assertSame(0, Ticket::query()->where('status', TicketStatus::Open->value)->count());
        self::assertSame([], $this->telegram()->calls(), 'nobody told: no notice, no report to the group');

        $again = $this->write($records);
        self::assertSame(['created' => 0, 'linked' => 2, 'skipped' => 0], Run::tally($again->counts())['tickets']);
        self::assertSame(2, Ticket::query()->count());
    }

    public function testAConversationWhoseCustomerDidNotComeIsNamed(): void
    {
        $gone = $this->brought('5012345673');
        $gone->delete();
        $ticket = static fn(string $key, string $customer, ?string $reseller = null): ImportedTicket => new ImportedTicket($key, $customer, 'کد تخفیف', [['staff' => false, 'text' => 'کد تخفیف عمل نمی‌کند', 'at' => null]], reseller: $reseller);

        $run = $this->write([$ticket('t1', '5012345675'), $ticket('t2', '5012345673'), $ticket('t3', '5012345677', '@shop_reseller_bot')]);

        self::assertSame(0, Ticket::query()->count());
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 3], Run::tally($run->counts())['tickets']);
        self::assertSame([['t1', 'no_customer', "\u{2068}5012345675\u{2069}: «کد تخفیف»"]], array_map(static fn(array $problem): array => [$problem['source_key'], $problem['reason'], $problem['detail']], $run->problems()));
        self::assertSame(['removed' => 1, 'reseller' => 1], Run::reasons($run->counts()), 'a customer the owner deleted takes their history with them; a reseller bot\'s, left out, theirs — only counted, as their services are');
    }

    public function testALongConversationKeepsItsLatestMessagesAndTheCutIsNamed(): void
    {
        $ali = $this->brought('5012345671');
        $messages = [];
        for ($n = 0; $n < Tickets::MESSAGES_MAX; $n++) {
            $messages[] = ['staff' => false, 'text' => "پیام {$n}", 'at' => new \DateTimeImmutable("2025-01-01 00:00:00 UTC +{$n} minutes")];
        }
        $messages[] = ['staff' => true, 'text' => 'جواب آخر', 'at' => new \DateTimeImmutable('2025-02-01 00:00:00 UTC')];

        $run = $this->write([new ImportedTicket('long|5012345671', '5012345671', 'موضوع بلند', $messages, closed: false)]);

        $ticket = Ticket::query()->where('user_id', $ali->id)->sole();
        self::assertSame(
            [TicketStatus::Answered, Tickets::MESSAGES_MAX, 'پیام 1', 'جواب آخر', '2025-02-01 00:00:00', '2025-01-01 00:00:00'],
            [$ticket->status, $ticket->messages->count(), $ticket->messages->first()?->body, $ticket->messages->last()?->body, $ticket->last_message_at?->format('Y-m-d H:i:s'), $ticket->created_at?->format('Y-m-d H:i:s')],
            'its latest messages, support\'s answer last; begun when its first message was written',
        );
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 0], Run::tally($run->counts())['tickets']);
        self::assertSame(
            [['long|5012345671', 'refused', '«موضوع بلند»: از ۲۰۱ پیامش ۲۰۰ پیام آخر آمد؛ هر تیکت حداکثر همین تعداد پیام نگه می‌دارد.']],
            array_map(static fn(array $problem): array => [$problem['source_key'], $problem['reason'], $problem['detail']], $run->problems()),
            'the cut named',
        );
    }

    public function testAConversationIsAnsweredOnlyWhenSupportWroteLastAndItsLastTimeIsItsLatest(): void
    {
        $ali = $this->brought('5012345671');

        $run = $this->write([new ImportedTicket('t1|5012345671', '5012345671', 'وصل نمیشه', [
            ['staff' => false, 'text' => 'وصل نمیشه', 'at' => new \DateTimeImmutable('2025-11-04 10:20:00 UTC')],
            ['staff' => true, 'text' => 'دوباره امتحان کنید', 'at' => new \DateTimeImmutable('2025-11-04 10:10:00 UTC')],
            ['staff' => false, 'text' => 'باز هم وصل نشد', 'at' => null],
        ], closed: false)]);

        $ticket = Ticket::query()->where('user_id', $ali->id)->sole();
        self::assertSame(
            [TicketStatus::Closed, '2025-11-04 10:20:00', '2025-11-04 10:10:00'],
            [$ticket->status, $ticket->last_message_at?->format('Y-m-d H:i:s'), $ticket->messages->last()?->created_at?->format('Y-m-d H:i:s')],
            'the customer wrote last: closed, never answered; its last time the latest kept, a message without one at the one before it\'s',
        );
        self::assertSame([], $run->problems());
    }

    public function testPremiumEmojiJoinTheMapItsSwitchAsTheOwnerKeepsIt(): void
    {
        $records = [new ImportedEmoji('🔥', '🔥', '5368324170671202301'), new ImportedEmoji('★', '★', '5368324170671202302')];

        $run = $this->write($records);

        self::assertSame(['enabled' => false, 'items' => [['emoji' => '🔥', 'emoji_id' => '5368324170671202301']]], $this->service(EmojiMap::class)->stored());
        self::assertSame(['🔥', null], [CustomEmoji::query()->where('emoji_id', '5368324170671202301')->value('emoji'), CustomEmoji::query()->where('emoji_id', '5368324170671202301')->value('format')], 'in the picker too, how Telegram draws it learnt later');
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 1], Run::tally($run->counts())['emojis']);
        $problem = $run->problems()[0];
        self::assertSame(['emojis', '★', 'refused'], [$problem['kind'], $problem['source_key'], $problem['reason']], 'a sign the map does not take as an emoji');
        self::assertSame(0, CustomEmoji::query()->where('emoji_id', '5368324170671202302')->count(), 'nothing of a refused one kept');
        self::assertSame([], $this->telegram()->calls());

        $again = $this->write($records);
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 1], Run::tally($again->counts())['emojis']);
        self::assertCount(1, $this->service(EmojiMap::class)->stored()['items']);
    }

    public function testAnEmojiTheOwnerMappedStaysTheirs(): void
    {
        CustomEmoji::query()->create(['emoji_id' => '111', 'emoji' => '❤️']);
        $this->service(EmojiMap::class)->save(['items' => [['emoji' => '❤️', 'emoji_id' => '111']]]);

        $run = $this->write([new ImportedEmoji('❤', '❤', '222'), new ImportedEmoji('❤', '❤', '111')]);

        self::assertSame([['emoji' => '❤️', 'emoji_id' => '111']], $this->service(EmojiMap::class)->stored()['items']);
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 1], Run::tally($run->counts())['emojis']);
        self::assertSame(['set_already' => 1], Run::reasons($run->counts()));
    }

    public function testTheMapIsReadAfreshSoWhatTheOwnerSavedMeanwhileStays(): void
    {
        self::assertSame(['enabled' => false, 'items' => []], $this->service(EmojiMap::class)->stored(), 'read once by the process, as an earlier stage would');
        CustomEmoji::query()->create(['emoji_id' => '111', 'emoji' => '❤️']);
        Setting::query()->create(['bot_id' => CurrentBot::id(), 'key' => 'bot.premium_texts', 'value' => json_encode(['enabled' => true, 'items' => [['emoji' => '❤️', 'emoji_id' => '111']]], JSON_UNESCAPED_UNICODE)]);

        $run = $this->write([new ImportedEmoji('🔥', '🔥', '222'), new ImportedEmoji('❤', '❤', '333')]);

        self::assertSame(
            ['enabled' => true, 'items' => [['emoji' => '❤️', 'emoji_id' => '111'], ['emoji' => '🔥', 'emoji_id' => '222']]],
            json_decode((string) Setting::query()->where('bot_id', CurrentBot::id())->where('key', 'bot.premium_texts')->value('value'), true),
            'the owner\'s switch and their ❤️, saved in the panel meanwhile, kept',
        );
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 1], Run::tally($run->counts())['emojis']);
        self::assertSame(['set_already' => 1], Run::reasons($run->counts()));
    }

    /**
     * One step's run of an import of the fake bot (a new import each time, as a later run of it is), each record written
     * by its stage's writer.
     *
     * @param list<ImportedTutorial|ImportedTicket|ImportedEmoji> $records
     */
    private function write(array $records): Run
    {
        $this->telegram();
        $run = new Run($this->reviewed(), Choices::of([]), 'ربات آزمایشی', $this->service(Links::class), $this->service(Encrypter::class));
        foreach ($records as $record) {
            match (true) {
                $record instanceof ImportedTutorial => $this->service(TutorialWriter::class)->write($run, $record),
                $record instanceof ImportedTicket => $this->service(TicketWriter::class)->write($run, $record),
                $record instanceof ImportedEmoji => $this->service(EmojiWriter::class)->write($run, $record),
            };
        }

        return $run;
    }

    /** A customer of the shop the fake bot's import brought, by their key there. */
    private function brought(string $key): User
    {
        $user = $this->customer(['telegram_id' => (int) $key]);
        $this->service(Links::class)->add($this->reviewed(), Links::CUSTOMER, $key, $user->id);

        return $user;
    }
}
