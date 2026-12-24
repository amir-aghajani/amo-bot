<?php

declare(strict_types=1);

namespace Tests\Unit\Imports\MirzaBot;

use App\Modules\Imports\Migrators\MirzaBot\Tickets;
use App\Modules\Imports\Migrators\MirzaBot\Tutorials;
use App\Modules\Imports\Records\ImportedTicket;
use App\Modules\Imports\Records\ImportedTutorial;
use App\Modules\Imports\Staging\Staged;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\ArrayStaged;

/**
 * What every bot of MirzaBot's line keeps alike beside its shop, read: its guides (by category, or in one list; Faoxima's
 * install link of a guide; MirzaBot's app links), the files they leave behind, and its support conversations in both
 * shapes — MirzaBot's row a message with its answer beside it, Faoxima's row a message with whose it is —, a thread
 * never cut in two when the import resumes.
 */
final class TutorialsAndTicketsTest extends TestCase
{
    public function testGuidesGoUnderTheirCategoriesWhileTheBotListedThemSoAndAppsUnderTheirOwnDevice(): void
    {
        $staged = new ArrayStaged([
            'config' => [['scope' => 'setting', 'name' => 'categoryhelp', 'value' => '1']],
            'app' => [['id' => 1, 'name' => 'v2rayNG', 'link' => 'https://play.google.com/store/apps/details?id=com.v2ray.ang']],
            'help' => [
                ['id' => 7, 'name_os' => 'v2rayNG', 'Media_os' => 'AgACAgQAAxk', 'type_Media_os' => 'photo', 'category' => 'اندروید', 'Description_os' => '<b>نصب</b> و اتصال'],
                ['id' => 8, 'name_os' => '<tg-emoji emoji-id="5368324170671202286">🍏</tg-emoji> Streisand', 'Media_os' => '', 'type_Media_os' => '', 'category' => '0', 'Description_os' => ''],
                ['id' => 9, 'name_os' => 'none', 'Media_os' => '', 'type_Media_os' => '', 'category' => 'اندروید', 'Description_os' => 'بی‌نام'],
            ],
        ]);

        $tutorials = iterator_to_array(Tutorials::tutorials($staged));

        self::assertSame([2, 3, 4], array_keys($tutorials), 'each under its row, the two tables in the copy\'s order; a guide without a name passed over');
        self::assertEquals(new ImportedTutorial('app:1', 'apps', Tutorials::APPS, 'v2rayNG', null, [['label' => 'v2rayNG', 'url' => 'https://play.google.com/store/apps/details?id=com.v2ray.ang']]), $tutorials[2]);
        self::assertEquals(new ImportedTutorial('help:7', 'category:اندروید', 'اندروید', 'v2rayNG', '<b>نصب</b> و اتصال'), $tutorials[3]);
        self::assertEquals(new ImportedTutorial('help:8', 'list', Tutorials::ONE_LIST, '🍏 Streisand'), $tutorials[4], 'a guide added while categories were off («0») goes in the one list; its name\'s premium emoji tag dropped');
        self::assertSame([4], array_keys(iterator_to_array(Tutorials::tutorials($staged, 3))), 'resumed after a row');
        self::assertSame(1, Tutorials::withFiles($staged));
        self::assertSame([
            '۳ آموزش خاموش می‌آید تا اول در «ربات › آموزش‌ها» بررسی‌شان کنید و بعد روشنشان کنید؛ آموزشی که هم‌نامش در همان دستگاه فروشگاه هست، همان‌طور که هست می‌ماند.',
            '۱ آموزش در ربات قبلی عکس، ویدیو یا فایل داشت که فقط خود آن ربات می‌توانست بفرستد (هر ربات فایل‌های تلگرام خودش را دارد)؛ متن و لینک‌هایشان می‌آید، فایلشان را بعد از انتقال در «ربات › آموزش‌ها» دوباره بگذارید.',
        ], Tutorials::warnings($staged, 3));
    }

    public function testWithoutCategoriesEveryGuideGoesInOneListAndFaoximasInstallLinkComesWithIt(): void
    {
        $staged = new ArrayStaged([
            'setting' => [['id' => 1, 'categoryhelp' => '0']],
            'help' => [
                ['id' => 1, 'name_os' => 'اندروید', 'Media_os' => '', 'type_Media_os' => '', 'category' => 'اندروید', 'Description_os' => 'متن', 'app_title' => 'Google Play', 'app_link' => 'https://play.google.com/x'],
                ['id' => 2, 'name_os' => 'آیفون', 'Media_os' => 'BAACAgQ', 'type_Media_os' => 'gif', 'category' => null, 'Description_os' => 'متن', 'app_title' => null, 'app_link' => 'https://apps.apple.com/x'],
            ],
            'app' => [['id' => 1, 'name' => 'قدیمی', 'link' => 'https://example.com/old']],
        ]);

        $tutorials = array_values(iterator_to_array(Tutorials::tutorials($staged, 0, apps: false)));

        self::assertSame([['list', Tutorials::ONE_LIST], ['list', Tutorials::ONE_LIST]], array_map(static fn(ImportedTutorial $tutorial): array => [$tutorial->deviceKey, $tutorial->device], $tutorials), 'its categories set aside while the bot did not list by them');
        self::assertSame([[['label' => 'Google Play', 'url' => 'https://play.google.com/x']], [['label' => 'دانلود برنامه', 'url' => 'https://apps.apple.com/x']]], array_map(static fn(ImportedTutorial $tutorial): array => $tutorial->links, $tutorials), 'Faoxima\'s label for a link without a title');
        self::assertSame(0, Tutorials::withFiles($staged), 'a file of a kind the bot never sent is none');
        self::assertSame([], Tutorials::warnings(new ArrayStaged([]), 0));
    }

    public function testMirzaBotsRowIsTheCustomersMessageWithItsAnswerBesideIt(): void
    {
        $staged = new ArrayStaged([
            'user' => [['id' => '5012345671']],
            'support_message' => [
                ['id' => 1, 'Tracking' => 'a1b2c3d4', 'idsupport' => '1000000001', 'iduser' => '5012345671', 'name_departman' => '☎️ بخش عمومی', 'text' => "سلام\r\nسرویس وصل نمیشه", 'result' => 'لطفا دوباره امتحان کنید', 'time' => '2025/11/04 10:00:00', 'status' => 'Answered'],
                ['id' => 2, 'Tracking' => 'e5f6a7b8', 'idsupport' => '1000000001', 'iduser' => '5012345673', 'name_departman' => '💰 مالی', 'text' => 'نه', 'result' => '0', 'time' => '1730601000', 'status' => 'Customerresponse'],
                ['id' => 3, 'Tracking' => 'c9d0e1f2', 'idsupport' => '1000000001', 'iduser' => '5012345675', 'name_departman' => '☎️ بخش عمومی', 'text' => 'ok', 'result' => '', 'time' => '1403/08/13 10:00:00', 'status' => 'Answered'],
                ['id' => 4, 'Tracking' => 'f3a4b5c6', 'idsupport' => '1000000001', 'iduser' => '5012345675', 'name_departman' => 'x', 'text' => '  ', 'result' => '0', 'time' => '', 'status' => 'close'],
            ],
        ]);

        $tickets = iterator_to_array(Tickets::tickets($staged));

        self::assertSame([2, 3, 4], array_keys($tickets), 'each under its last row; one with no words passed over');
        self::assertEquals(new ImportedTicket('a1b2c3d4|5012345671', '5012345671', 'سلام سرویس وصل نمیشه', [
            ['staff' => false, 'text' => "سلام\nسرویس وصل نمیشه", 'at' => new \DateTimeImmutable('2025-11-04 06:30:00 UTC')],
            ['staff' => true, 'text' => 'لطفا دوباره امتحان کنید', 'at' => new \DateTimeImmutable('2025-11-04 06:30:00 UTC')],
        ], closed: false), $tickets[2], 'answered: support wrote, and the bot said so; Tehran\'s time');
        self::assertSame(['💰 مالی', true], [$tickets[3]->subject, $tickets[3]->closed], 'a line too short to be a subject: its department; still waiting on support, so closed');
        self::assertEquals(new \DateTimeImmutable('@1730601000'), $tickets[3]->messages[0]['at'], 'unix seconds too');
        self::assertSame(['☎️ بخش عمومی', true, null], [$tickets[4]->subject, $tickets[4]->closed, $tickets[4]->messages[0]['at']], '«Answered» with no answer in it is closed; a Jalali date is no time the bot writes');
        self::assertStringStartsWith('۲ تیکت ', Tickets::warnings($staged)[0], '«Answered» while the customer wrote last waits on support too');
        self::assertSame(['۲ تیکت در ربات قبلی هنوز منتظر جواب پشتیبانی بود؛ اینجا بسته می‌آید تا در صف پشتیبانی ننشیند، و به کسی خبری داده نمی‌شود. اگر هنوز جوابی لازم است، در «پشتیبانی» با «باز کردن دوباره» بازش کنید.'], Tickets::warnings($staged));
    }

    public function testFaoximasRowsSayWhoseTheyAreAndAThreadIsNeverCutInTwo(): void
    {
        $staged = new ArrayStaged([
            'support_message' => [
                ['id' => 1, 'Tracking' => '483920', 'idsupport' => '1', 'iduser' => '5012345671', 'name_departman' => 'فنی', 'text' => 'سرویس قطع است', 'result' => 'لطفا برنامه را به‌روز کنید.', 'time' => '2025/11/04 10:00:00', 'status' => 'Answered'],
                ['id' => 2, 'Tracking' => 'aa11bb22', 'idsupport' => '1', 'iduser' => '5012345673', 'name_departman' => 'فنی', 'text' => "[[subj:کندی سرعت]]\nسرعت کم است\n[[photo:AgACAgQAAxkBAAI]]", 'result' => 'user', 'time' => '2025/11/05 09:00:00', 'status' => 'Answered'],
                ['id' => 3, 'Tracking' => '483920', 'idsupport' => '1', 'iduser' => '5012345671', 'name_departman' => 'فنی', 'text' => 'درست شد', 'result' => '0', 'time' => '2025/11/04 11:30:00', 'status' => 'close'],
                ['id' => 4, 'Tracking' => 'aa11bb22', 'idsupport' => '1', 'iduser' => '5012345673', 'name_departman' => 'فنی', 'text' => '[[video:BAACAgQAAxkBAAI]]', 'result' => 'admin', 'time' => '2025/11/05 10:00:00', 'status' => 'Answered'],
            ],
        ]);

        $tickets = iterator_to_array(Tickets::tickets($staged, 0, marked: true));

        self::assertSame([3, 4], array_keys($tickets), 'each under its last row');
        self::assertSame([[false, 'سرویس قطع است'], [true, 'لطفا برنامه را به‌روز کنید.'], [false, 'درست شد']], array_map(static fn(array $message): array => [$message['staff'], $message['text']], $tickets[3]->messages), 'a row of MirzaBot\'s shape among Faoxima\'s');
        self::assertTrue($tickets[3]->closed);
        self::assertSame(['کندی سرعت', false], [$tickets[4]->subject, $tickets[4]->closed]);
        self::assertSame([[false, "سرعت کم است\n[تصویر]"], [true, '[ویدیو]']], array_map(static fn(array $message): array => [$message['staff'], $message['text']], $tickets[4]->messages), 'its subject mark taken out, a picture or video a word in its place');
        self::assertSame([3, 4], array_keys(iterator_to_array(Tickets::tickets($staged, 2, marked: true))), 'resumed inside both threads: neither cut in two');
        self::assertSame([4], array_keys(iterator_to_array(Tickets::tickets($staged, 3, marked: true))), 'resumed after the first thread: the second whole');
        self::assertSame('admin', array_values(iterator_to_array(Tickets::tickets(new ArrayStaged(['support_message' => [['Tracking' => 't', 'iduser' => '1', 'text' => 'سوال من', 'result' => 'admin', 'status' => 'Answered']]]))))[0]->messages[1]['text'], 'MirzaBot\'s result is always its answer');
    }

    public function testTwoCustomersWhoseCodesMatchAreTwoThreadsEachWithItsOwnAnswers(): void
    {
        $staged = new ArrayStaged(['support_message' => [
            ['id' => 1, 'Tracking' => '483920', 'iduser' => '111', 'name_departman' => 'فنی', 'text' => 'سرویس من قطع است', 'result' => 'user', 'time' => '2025/11/04 10:00:00', 'status' => 'Unseen'],
            ['id' => 2, 'Tracking' => '483920', 'iduser' => '222', 'name_departman' => 'مالی', 'text' => 'شماره کارت من ۶۰۳۷ است، پول برنگشت', 'result' => 'user', 'time' => '2025/12/01 10:00:00', 'status' => 'Unseen'],
            ['id' => 3, 'Tracking' => '483920', 'iduser' => '111', 'name_departman' => 'فنی', 'text' => 'لطفا دوباره امتحان کنید', 'result' => 'admin', 'time' => '2025/12/01 11:00:00', 'status' => 'Answered'],
        ]]);

        $tickets = iterator_to_array(Tickets::tickets($staged, 0, marked: true));

        self::assertSame(
            [2 => ['483920|222', '222', ['شماره کارت من ۶۰۳۷ است، پول برنگشت'], true], 3 => ['483920|111', '111', ['سرویس من قطع است', 'لطفا دوباره امتحان کنید'], false]],
            array_map(static fn(ImportedTicket $ticket): array => [$ticket->key, $ticket->customerKey, array_column($ticket->messages, 'text'), $ticket->closed], $tickets),
            'each customer\'s words in their own ticket; support\'s answer, which names its thread\'s customer, with them',
        );
    }

    /** A row without a code is a thread of its own, known by its id — the same key whatever place a newer backup stages it at. */
    public function testAThreadWithoutACodeIsKnownByItsRowsIdInEveryStaging(): void
    {
        $row = ['id' => 7, 'Tracking' => '', 'iduser' => '111', 'text' => 'سرویس من قطع است', 'status' => 'Unseen'];
        $first = new ArrayStaged(['support_message' => [$row]]);
        $later = new ArrayStaged(['user' => [['id' => '111'], ['id' => '112']], 'support_message' => [$row]]);

        $keys = array_map(static fn(Staged $staged): array => array_map(static fn(ImportedTicket $ticket): string => $ticket->key, array_values(iterator_to_array(Tickets::tickets($staged)))), [$first, $later]);

        self::assertSame([['#7|111'], ['#7|111']], $keys);
    }

    public function testAThreadComesOnceItsLastRowIsReadAndNoMoreOfTheTableIsHeld(): void
    {
        $staged = new class (new ArrayStaged([
            'support_message' => [
                ['Tracking' => 't1', 'iduser' => '111', 'text' => 'سلام', 'result' => 'جواب', 'status' => 'Answered'],
                ['Tracking' => 't2', 'iduser' => '112', 'text' => 'سرویس قطع است', 'status' => 'Unseen'],
                ['Tracking' => 't1', 'iduser' => '111', 'text' => 'ممنون', 'status' => 'close'],
                ['Tracking' => 't3', 'iduser' => '113', 'text' => ' ', 'result' => '0', 'status' => 'Unseen'],
                ['Tracking' => 't4', 'iduser' => '114', 'text' => 'کندی سرعت', 'result' => 'بررسی شد', 'status' => 'Answered'],
            ],
            'user' => [['id' => '111', 'Balance' => '0', 'agent' => 'f']],
            'invoice' => [['id_user' => '111', 'bottype' => '0']],
        ])) implements Staged {
            /** @var list<array{string, int}> Each read begun: its table, after which row */
            public array $reads = [];

            /** @var array<string, int> The last row read of each table */
            public array $last = [];

            public function __construct(private readonly Staged $staged) {}

            public function rows(string $table, int $after = 0): iterable
            {
                $this->reads[] = [$table, $after];
                foreach ($this->staged->rows($table, $after) as $seq => $row) {
                    $this->last[$table] = $seq;
                    yield $seq => $row;
                }
            }

            public function count(string $table): int
            {
                return $this->staged->count($table);
            }

            public function all(string $table): array
            {
                return $this->staged->all($table);
            }
        };

        $reached = [];
        foreach (Tickets::tickets($staged) as $seq => $ticket) {
            $reached[$seq] = $staged->last['support_message'];
        }

        self::assertSame([2 => 2, 3 => 3, 5 => 5], $reached, 'each under its last row, yielded the moment that row is read; one with no words passed over');
        self::assertNotContains(['invoice', 0], $staged->reads, 'no customer came by a reseller bot: the invoices never read');
        self::assertSame([3, 3], [Tickets::count($staged), iterator_count(Tickets::tickets($staged))], 'counted as they come, without holding them');
        $begun = count($staged->reads);
        self::assertSame([5], array_keys(iterator_to_array(Tickets::tickets($staged, 3))));
        self::assertSame(['support_message', 3], array_slice($staged->reads, $begun)[1] ?? null, 'resumed: read again from the first thread still to come');
        self::assertSame([3, 5], array_keys(iterator_to_array(Tickets::tickets($staged, 2))), 'resumed inside a thread: it comes whole');
    }

    public function testAThreadIsAnsweredOnlyWhenSupportWroteLastAndTheBotSaidSo(): void
    {
        $staged = new ArrayStaged(['support_message' => [
            ['Tracking' => 't1', 'iduser' => '1', 'text' => 'وصل نمیشه', 'result' => 'user', 'status' => 'Answered'],
            ['Tracking' => 't1', 'iduser' => '1', 'text' => 'دوباره امتحان کنید', 'result' => 'admin', 'status' => 'Answered'],
            ['Tracking' => 't1', 'iduser' => '1', 'text' => 'باز هم وصل نشد', 'result' => 'user', 'status' => 'Answered'],
            ['Tracking' => 't2', 'iduser' => '1', 'text' => 'سرعت کم است', 'result' => 'user', 'status' => 'Customerresponse'],
            ['Tracking' => 't2', 'iduser' => '1', 'text' => 'بررسی شد', 'result' => 'admin', 'status' => 'Answered'],
            ['Tracking' => 't3', 'iduser' => '1', 'text' => 'قطع است', 'result' => 'وصل شد', 'status' => 'close'],
        ]]);

        self::assertSame(
            ['t1|1' => true, 't2|1' => false, 't3|1' => true],
            array_column(array_map(static fn(ImportedTicket $ticket): array => [$ticket->key, $ticket->closed], array_values(iterator_to_array(Tickets::tickets($staged, 0, marked: true)))), 1, 0),
            'the customer wrote last: closed, whatever its row says; support last and answered: answered; closed by the bot: closed',
        );
    }

    public function testAMessageOfNoTimeItCouldHaveIsOfNone(): void
    {
        $times = ['2024/02/30 10:00:00', '9999/01/01 10:00:00', '99999999999', '1', '1403/01/01 10:00:00', '2024/02/29 10:00:00', '1700000000'];
        $staged = new ArrayStaged(['support_message' => array_map(static fn(string $time): array => ['Tracking' => 't1', 'iduser' => '1', 'text' => 'سلام', 'time' => $time], $times)]);

        [$ticket] = array_values(iterator_to_array(Tickets::tickets($staged)));
        self::assertSame(
            [null, null, null, null, null, '2024-02-29T06:30:00+00:00', '2023-11-14T22:13:20+00:00'],
            array_map(static fn(array $message): ?string => $message['at']?->setTimezone(new \DateTimeZone('UTC'))->format('c'), $ticket->messages),
            'no such day, days still to come, the first second of 1970, a Jalali date; Tehran\'s time and unix seconds read',
        );
    }

    public function testAResellerBotsCustomersThreadSaysWhoseBotTheyAre(): void
    {
        $staged = new ArrayStaged([
            'botsaz' => [['id' => '1', 'id_user' => '9', 'username' => 'reseller_bot', 'bot_token' => 'T1']],
            'user' => [['id' => '1001', 'Balance' => '0', 'agent' => 'f'], ['id' => '1002', 'Balance' => '0', 'agent' => 'f', 'bottype' => 'T1']],
            'support_message' => [
                ['Tracking' => 't1', 'iduser' => '1001', 'text' => 'سرویسم وصل نمی‌شود'],
                ['Tracking' => 't2', 'iduser' => '1002', 'text' => 'ربات نماینده جواب نمی‌دهد'],
            ],
        ]);

        self::assertSame(
            [['1001', null], ['1002', '@reseller_bot']],
            array_map(static fn(ImportedTicket $ticket): array => [$ticket->customerKey, $ticket->reseller], array_values(iterator_to_array(Tickets::tickets($staged)))),
            'theirs comes only with the reseller bots\' customers, as their services do',
        );
    }
}
