<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Scheduling\Scheduler;
use App\Core\Support\Files;
use App\Modules\Admin\Services\ScheduleScreen;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Backups\BackupScope;
use App\Modules\Backups\Exceptions\BackupRefusals;
use App\Modules\Backups\Tasks\SendBackupsTask;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Tests\BotTestCase;
use Tests\Support\BackupFiles;
use Tests\Support\FakeTelegram;

/**
 * The panel's own running in the bot (Telegram\Admin\Sections\Panel): the scheduled tasks' timings saved whole (PUT
 * /schedule) a field at a time or every default at once on a yes; a backup made and sent here as a file, its sending to
 * the report group switched, and the installation restored from a file sent back — described first, then on a yes —,
 * the state before kept to send; and how the bots get their messages.
 */
final class PanelOperationsTest extends BotTestCase
{
    use BackupFiles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testATasksTimingIsTypedOrPutBackAndEveryDefaultOnAYes(): void
    {
        $this->tapAs(Nav::to('ppj'));
        self::assertStringContainsString('زمان‌بندی کارها', $this->said()[0]);
        self::assertStringContainsString('هنوز اجرا نشده', $this->said()[0], 'no Cron yet: said');
        self::assertContains(Nav::to('ppjt', 'show', 0), $this->callbacks(0));
        self::assertNotContains(Nav::to('ppj', 'reset'), $this->callbacks(0), 'every timing at its default');

        $this->tapAs(Nav::to('ppjt', 'show', 0));
        $field = $this->field(0, 0);
        self::assertStringContainsString((string) $field['label'], $this->said()[0]);
        $this->tapAs(Nav::to('ppjt', 'e', 0, 0));
        $this->send($this->message('۷۷', chat: self::OWNER));
        self::assertSame(77, $this->field(0, 0)['value'], 'the schedule saved whole with the one changed');

        $this->tapAs(Nav::to('ppjt', 'e', 0, 0));
        self::assertContains(Nav::to('ppjt', 'df', 0, 0), $this->callbacks(0), 'its default a tap away');
        $this->tapAs(Nav::to('ppjt', 'df', 0, 0));
        self::assertSame($field['default'], $this->field(0, 0)['value']);

        $this->tapAs(Nav::to('ppjt', 'e', 0, 0));
        $this->send($this->message('55', chat: self::OWNER));
        $this->tapAs(Nav::to('ppj'));
        $this->tapAs(Nav::to('ppj', 'reset'));
        $this->tapAs($this->marked(Nav::to('ppj', 'defaults')));
        self::assertSame($field['default'], $this->field(0, 0)['value']);
    }

    public function testATasksStartIsTypedAsATimeOfDayOrPutBack(): void
    {
        $backups = array_search(SendBackupsTask::class, array_keys($this->service(Scheduler::class)->tasks()), true);
        self::assertIsInt($backups);

        $this->tapAs(Nav::to('ppjt', 'show', $backups));
        self::assertStringContainsString('ساعت شروع', $this->said()[0]);
        self::assertStringContainsString('۰۰:۰۰', $this->said()[0], 'the backup at midnight by default');
        $this->tapAs(Nav::to('ppjt', 'es', $backups));
        $this->send($this->message('۲:۳۰', chat: self::OWNER));
        self::assertSame(150, $this->service(Scheduler::class)->start(SendBackupsTask::class), 'Persian digits, one for the hour');
        self::assertStringContainsString('۰۲:۳۰ ✏️', $this->said()[0], 'its default said beside it');

        $this->tapAs(Nav::to('ppjt', 'es', $backups));
        $this->send($this->message('25:00', chat: self::OWNER));
        self::assertStringContainsString('ساعت شروع را به شکل', (string) $this->popup() . implode("\n", $this->said()), 'no time of day: refused, in the server\'s words');
        self::assertSame(150, $this->service(Scheduler::class)->start(SendBackupsTask::class));

        $this->tapAs(Nav::to('ppjt', 'es', $backups));
        self::assertContains(Nav::to('ppjt', 'ds', $backups), $this->callbacks(0), 'its default a tap away');
        $this->tapAs(Nav::to('ppjt', 'ds', $backups));
        self::assertSame(0, $this->service(Scheduler::class)->start(SendBackupsTask::class));

        $this->tapAs(Nav::to('ppj'));
        $list = array_column(array_merge(...$this->inlineKeyboard($this->buttonsCall())), 'text');
        self::assertContains('⚙️ پاک‌سازی انتقال‌ها · هر ۱٬۴۴۰ دقیقه از ۰۳:۰۰', $list, 'the list says when each runs');
        self::assertContains('🏪 ارسال گزارش‌ها · هر ۱ دقیقه', $list, 'every minute: its start makes no difference, so it is left out');
    }

    public function testABackupIsSentHereAndTheInstallationRestoredFromItOnAYes(): void
    {
        $this->tapAs(Nav::to('ppb'));
        self::assertStringContainsString('کل نصب: همه فروشگاه‌ها', $this->said()[0], 'a backup of the whole installation');
        self::assertStringContainsString(Words::ON, $this->said()[0], 'its sending to the report group');

        $this->tapAs(Nav::to('ppb', 'dl'));
        $sent = array_search('sendDocument', $this->calls(), true);
        self::assertNotFalse($sent, 'the backup, as a file under the screen');
        $backup = (string) ($this->telegram()->files($sent)['document'] ?? '');
        $header = json_decode((string) strtok((string) gzdecode($backup), "\n"), true);
        self::assertSame('installation', is_array($header) ? $header['scope'] ?? null : null);

        $this->tapAs(Nav::to('ppb'));
        self::assertContains(Nav::to('ppb', 'auto', 0), $this->callbacks(0), 'the switch carries the value it sets');
        $this->tapAs(Nav::to('ppb', 'auto', 0));
        self::assertStringContainsString(Words::OFF, $this->said()[1] ?? $this->said()[0], 'switched through PUT /backups/auto');
        $this->tapAs(Nav::to('ppb', 'auto', 0));
        self::assertStringContainsString('از قبل خاموش است', (string) $this->popup(), 'tapped twice, it changes nothing');
        self::assertStringContainsString(Words::OFF, $this->said()[0]);

        // A file Telegram refuses is said, never called sent.
        $this->telegram()->on('sendDocument', static fn(): Response => FakeTelegram::error(413, 'Request Entity Too Large'));
        $this->tapAs(Nav::to('ppb', 'dl'));
        self::assertStringContainsString('را نفرستاد', (string) $this->popup());
        self::assertStringNotContainsString('فایل پشتیبان فرستاده شد', implode("\n", $this->said()));

        $this->customer(['telegram_id' => 9901]);
        $this->tapAs(Nav::to('ppbr', 'up'));
        $this->telegram()->reply(['file_path' => 'documents/backup.json.gz']);
        $this->telegram()->raw(new Response(200, [], $backup));
        $this->send($this->message(null, ['document' => ['file_id' => 'bk-1', 'file_name' => 'backup.json.gz', 'mime_type' => 'application/gzip']], self::OWNER));
        self::assertStringContainsString('فایل انتخاب‌شده', implode("\n", $this->said()), 'described first');
        self::assertNotNull(User::query()->where('telegram_id', 9901)->first(), 'nothing restored yet');

        $this->tapAs(Nav::to('ppbr', 'ask'));
        self::assertStringContainsString('از دست می‌رود', $this->said()[0], 'the panel\'s warning');
        $yes = $this->marked(Nav::to('ppbr', 'go'));
        foreach ([Nav::to('ppbr', 'go'), Nav::to('ppbr', 'go', '00000000')] as $other) {
            $this->tapAs($other);
            self::assertSame(Words::CHANGED_SINCE, $this->popup(), 'a yes asked of another file');
            self::assertNotNull(User::query()->where('telegram_id', 9901)->first(), 'restores nothing');
        }
        $this->send($this->tap($yes, chat: self::OWNER, message: ['message_id' => 41]));
        self::assertStringContainsString(Words::OLD_WINDOW, $this->lastSaid());
        self::assertNotNull(User::query()->where('telegram_id', 9901)->first(), 'its own yes, from a message left from before, restores nothing');
        $this->tapAs($yes);
        $before = $this->marked(Nav::to('ppbr', 'before'));
        self::assertNull(User::query()->where('telegram_id', 9901)->first(), 'the installation as it was');
        self::assertStringContainsString('به حالت پشتیبان برگشت', implode("\n", $this->said()));

        // The chats start over with a restore, but this one still knows its window: its buttons go on working.
        $fact = TelegramSession::query()->where('chat_id', self::OWNER)->sole()->data[Admin::FACT] ?? [];
        self::assertSame(self::WINDOW, is_array($fact) ? $fact['msg'] ?? null : null);

        $this->customer(['telegram_id' => 9902]);
        $this->tapAs($yes);
        self::assertSame(Words::CHANGED_SINCE, $this->popup(), 'tapped twice, it restores once');
        self::assertNotNull(User::query()->where('telegram_id', 9902)->first(), 'who came since the first tap stays');

        $this->tapAs($before);
        self::assertContains('sendDocument', $this->calls(), 'the state before, as a file');
        $this->tapAs(Nav::to('ppb'));
        $kept = $this->marked(Nav::to('ppb', 'kept'));
        $this->tapAs($kept);
        self::assertContains('sendDocument', $this->calls(), 'from the backups too');
        $this->tapAs(Nav::to('ppb', 'kept', 0));
        self::assertNotContains('sendDocument', $this->calls(), 'by its name, never by its place in the list');
        self::assertSame('حالت قبل دیگر موجود نیست.', $this->popup());

        // A file past what Telegram takes from a bot is refused before it is read, with the way to get it.
        $kept = Files::in($this->app()->container()->get('backups.path') . '/kept/installation')[0] ?? self::fail('no state kept');
        $file = fopen($kept, 'r+') ?: self::fail('the state kept cannot be opened');
        ftruncate($file, Limits::FILE_BYTES + 1);
        fclose($file);
        $this->tapAs($before);
        self::assertSame(PanelBridge::TOO_BIG, $this->popup());
        self::assertNotContains('sendDocument', $this->calls());
    }

    /** A row naming one the file does not hold: said by its table and number under what came back. */
    public function testWhatARestoreCouldNotBringBackWholeIsSaid(): void
    {
        $this->db()->table('broadcasts')->insert(['bot_id' => 1, 'source_id' => $this->db()->table('broadcasts')->insertGetId(['bot_id' => 1, 'status' => 'done']), 'status' => 'done']);
        $this->customer(['telegram_id' => 9901, 'referred_by' => $this->customer(['telegram_id' => 9902])->id]);
        $at = null;
        $file = $this->rewritten($this->backup(BackupScope::installation()), static function (string $line, int $i) use (&$at): string {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($i > 0 && !array_is_list($row)) {
                $at = in_array($row['table'] ?? null, ['broadcasts', 'users'], true) ? array_search($row['table'] === 'users' ? 'referred_by' : 'source_id', $row['columns'], true) : null;
            } elseif ($at !== null && $row[$at] !== null) {
                $row[$at] = 987654;
            }

            return self::backupLine($row);
        });

        $this->sentToRestore((string) file_get_contents($file));
        $this->tapAs(Nav::to('ppbr', 'ask'));
        $this->tapAs($this->marked(Nav::to('ppbr', 'go')));

        $said = implode("\n", $this->said());
        self::assertStringContainsString("این ردیف‌ها برنگشتند، چون به چیزی وابسته بودند که در پشتیبان نبود:\n• پیام‌های همگانی: ۱ ردیف", $said);
        self::assertStringContainsString("و جایش خالی ماند:\n• کاربران: ۱ ردیف", $said);
    }

    /** A yes restores the file its question described: another sent since — its question open still — is not it. */
    public function testARestoresYesIsOfTheFileItNamedNotOfTheOneSentSince(): void
    {
        $first = $this->made();
        $this->customer(['telegram_id' => 9901]);
        $second = $this->made();
        $this->customer(['telegram_id' => 9902]);

        $this->sentToRestore($first);
        $this->tapAs(Nav::to('ppbr', 'ask'));
        $yes = $this->marked(Nav::to('ppbr', 'go'));
        $this->sentToRestore($second);
        $this->tapAs($yes);
        self::assertSame(Words::CHANGED_SINCE, $this->popup());
        self::assertSame(2, User::query()->whereIn('telegram_id', [9901, 9902])->count(), 'neither file restored');

        $this->tapAs(Nav::to('ppbr', 'ask'));
        $this->tapAs($this->marked(Nav::to('ppbr', 'go')));
        self::assertSame(['9901'], User::query()->whereIn('telegram_id', [9901, 9902])->pluck('telegram_id')->map(strval(...))->all(), 'the second, once its own question was answered');
    }

    /** A restore that fails half-way: said, never «برگشت», and every row where it was; the file still there to try again. */
    public function testARestoreThatFailsHalfWayIsSaidAndLeavesTheShopAsItWas(): void
    {
        $file = $this->made();
        $this->customer(['telegram_id' => 9901]);
        $this->sentToRestore($file);
        $this->tapAs(Nav::to('ppbr', 'ask'));
        $yes = $this->marked(Nav::to('ppbr', 'go'));
        $failed = false;
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$failed): void {
            if (!$failed && str_starts_with($query->sql, 'insert into ' . self::sqlTable('users'))) {
                $failed = true;
                throw new \RuntimeException('the disk is full');
            }
        }, fn() => $this->tapAs($yes));

        self::assertTrue($failed, 'it had begun');
        self::assertNotNull($this->popup(), 'said');
        self::assertStringNotContainsString('به حالت پشتیبان برگشت', implode("\n", [(string) $this->popup(), ...$this->said()]));
        self::assertStringNotContainsString('the disk is full', implode("\n", [(string) $this->popup(), ...$this->said()]), 'the server\'s own words are the log\'s');
        self::assertNotNull(User::query()->where('telegram_id', 9901)->first(), 'the shop as it was');
        self::assertNotNull(User::query()->where('telegram_id', self::OWNER)->first());
        $this->tapAs(Nav::to('ppbr'));
        self::assertStringContainsString('فایل انتخاب‌شده', $this->said()[0]);
    }

    /** What is no backup — a picture, words, a file of another kind or changed since it was made — is asked again. */
    public function testOnlyABackupOfThisInstallationIsTakenToRestore(): void
    {
        $this->tapAs(Nav::to('ppbr', 'up'));
        foreach ([[null, ['photo' => [['file_id' => 'photo-1']]]], ['فایل را از کجا بگیرم؟', []]] as [$text, $sent]) {
            $this->send($this->message($text, $sent, self::OWNER));
            self::assertStringContainsString('⚠️ فایلی نرسید', $this->lastSaid());
            self::assertStringContainsString('✍️ فایل پشتیبان', $this->lastSaid(), 'asked again');
        }
        $changed = substr_replace((string) gzdecode($this->made()), 'x', 200, 1);
        foreach (['no backup' => 'سلام', 'one changed since' => (string) gzencode($changed)] as $what => $bytes) {
            $this->sentToRestore($bytes);
            self::assertStringContainsString('⚠️', $this->lastSaid(), $what);
            self::assertStringContainsString('✍️ فایل پشتیبان', $this->lastSaid(), $what);
            $this->tapAs(Nav::to('ppbr', 'ask'));
            self::assertStringNotContainsString('برگردد؟', $this->lastSaid(), "{$what}: nothing to restore");
        }
    }

    /**
     * An admin with the owner's seat makes a backup and restores one — a file made before 0.11.0 never: the bots' webhook
     * secrets are in it —, neither from a file sent nor from a state kept, whose button they press all the same.
     */
    public function testAnAdminRestoresABackupButNoneMadeBeforeZeroEleven(): void
    {
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $made = $this->backup(BackupScope::installation());
        $old = (string) file_get_contents($this->olderFile($made, '0.10.4'));
        $this->customer(['telegram_id' => 9901]);
        $kept = 'amobot-backup-installation-before-restore-20261120-101010-abcd.json.gz';
        $folder = $this->app()->container()->get('backups.path') . '/kept/installation';
        is_dir($folder) || mkdir($folder, 0o777, true);
        file_put_contents("{$folder}/{$kept}", $old);

        $this->tapAs(Nav::to('ppb'));
        $button = Nav::to('ppb', 'kept', self::mark($kept));
        self::assertContains($button, $this->callbacks(0), 'the owner has it');
        $this->send($this->tap(Nav::to('ppb'), chat: 7100));
        self::assertNotContains($button, $this->callbacks(0));
        self::assertStringContainsString("پیش از نسخه \u{2068}0.11.0\u{2069} نگه داشته شده‌اند اینجا نشان داده نمی‌شوند", $this->said()[0], 'told of them');
        $this->send($this->tap($button, chat: 7100));
        self::assertNotContains('sendDocument', $this->calls(), 'pressed all the same: not sent');
        self::assertNotNull($this->popup());

        $this->sentToRestore($old, 7100);
        self::assertStringContainsString(ActorRefusedException::OWNERS_BACKUP, $this->lastSaid());
        $this->send($this->tap(Nav::to('ppbr', 'ask'), chat: 7100));
        self::assertStringNotContainsString('برگردد؟', $this->lastSaid());
        self::assertNotNull(User::query()->where('telegram_id', 9901)->first());

        $this->sentToRestore((string) file_get_contents($made), 7100);
        $this->send($this->tap(Nav::to('ppbr', 'ask'), chat: 7100));
        $this->send($this->tap($this->marked(Nav::to('ppbr', 'go')), chat: 7100));
        self::assertNull(User::query()->where('telegram_id', 9901)->first(), 'one made since is theirs to restore');
    }

    /** In an agent's bot the agent restores their shop alone: the file of the whole installation is refused there. */
    public function testAnAgentRestoresTheirOwnShopAlone(): void
    {
        $bot = $this->agentBot();
        $theirs = (string) file_get_contents($this->backup(BackupScope::shop($bot->id)));
        $whole = $this->made();
        $here = $this->customer(['telegram_id' => 9901]);
        $there = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 9902]));
        $press = fn(string $data) => $this->sendTo($bot, $this->tap($data, chat: self::AGENT_TELEGRAM_ID));

        CurrentBot::run($bot, fn() => $this->sentToRestore($whole, self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString(BackupRefusals::WHOLE_ONLY, $this->lastSaid());
        CurrentBot::run($bot, fn() => $this->sentToRestore($theirs, self::AGENT_TELEGRAM_ID));
        $press(Nav::to('ppbr', 'ask'));
        self::assertStringContainsString('فروشگاه‌های دیگر و سرورها دست نمی‌خورند', $this->lastSaid());
        $press($this->marked(Nav::to('ppbr', 'go')));
        self::assertFalse(User::query()->withoutGlobalScopes()->whereKey($there->id)->exists(), 'their shop as it was');
        self::assertTrue(User::query()->whereKey($here->id)->exists(), 'the main shop untouched');
    }

    public function testTheSystemSaysHowTheBotsGetTheirMessages(): void
    {
        $this->tapAs(Nav::to('ppw'));
        self::assertStringContainsString('دریافت پیام‌ها', $this->said()[0]);
        self::assertStringContainsString('کارهای زمان‌بندی‌شده', $this->said()[0]);
        self::assertContains(Nav::to('ppu'), $this->callbacks(0));
    }

    public function testTheWebhookIsSetFromAnHttpsAddressAndTheAddressFixedFirstElse(): void
    {
        $file = $this->configFile(['APP_NAME' => 'AmoBot', 'APP_URL' => 'https://shop.example', 'APP_KEY' => 'base64:x', 'LOG_LEVEL' => 'info']);
        $this->config(['app.url' => 'https://shop.example']);

        $this->tapAs(Nav::to('ppw'));
        self::assertStringNotContainsString('فقط روی آدرس https', $this->said()[0], 'the shop is on https: nothing to fix');
        self::assertStringNotContainsString('دریافت پیام‌های ربات اصلی', $this->said()[0], 'the shop\'s bot is the main one: how it gets its messages said once');
        self::assertContains(['text' => '🔗 ثبت Webhook', 'callback_data' => Nav::to('ppw', 'on'), 'style' => 'success'], array_merge(...$this->inlineKeyboard(0)));
        $this->tapAs(Nav::to('ppw', 'on'));
        self::assertContains(Nav::to('ppw', 'onn'), $this->callbacks(0), 'asked first');
        $this->tapAs(Nav::to('ppw', 'onn'));
        self::assertContains('setWebhook', $this->calls(), 'every bot put on its webhook');
        self::assertStringContainsString('نتیجه برای هر ربات', implode("\n", $this->said()));

        // The bot switched off in its settings: its line says so, and the way it still gets its messages is said apart.
        $this->botSettings('general', ['enabled' => false]);
        $this->tapAs(Nav::to('ppw'));
        self::assertStringContainsString('غیرفعال از تنظیمات', $this->said()[0]);
        self::assertStringContainsString("دریافت پیام‌های ربات اصلی: <b>\u{2068}Webhook\u{2069}</b>", $this->said()[0]);
        $this->botSettings('general', ['enabled' => true]);

        $file->setMany(['APP_URL' => 'http://shop.example']);
        $this->tapAs(Nav::to('ppw'));
        self::assertStringContainsString('فقط روی آدرس https', $this->said()[0], 'Telegram takes no http address: said');
        self::assertNotContains(Nav::to('ppw', 'on'), $this->callbacks(0));
        self::assertContains(Nav::to('ppa'), $this->callbacks(0), 'the address a tap away');
        // The address is the owner's themselves alone: an admin with the owner's seat is told whose it is.
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->send($this->tap(Nav::to('ppw'), chat: 7100));
        self::assertStringContainsString('آدرس سایت را فقط خود مالک عوض می‌کند.', $this->said()[0]);
        self::assertNotContains(Nav::to('ppa'), $this->callbacks(0), 'no card offered to change it on');

        // In an agent's shop: its own bot, and the main bot's way apart.
        $this->tapAs(Nav::to('shop', 'pick', $this->agentBot()->id));
        $this->tapAs(Nav::to('ppw'));
        self::assertStringContainsString('ربات این فروشگاه', $this->said()[0]);
        self::assertStringContainsString('دریافت پیام‌های ربات اصلی', $this->said()[0]);
    }

    /** The bytes of a backup of the whole installation as it is now. */
    private function made(): string
    {
        return (string) file_get_contents($this->backup(BackupScope::installation()));
    }

    /** `$bytes` sent at «📤 فرستادن فایل پشتیبان» as a file: described, or refused over the question. */
    private function sentToRestore(string $bytes, int $chat = self::OWNER): void
    {
        $this->send($this->tap(Nav::to('ppbr', 'up'), chat: $chat));
        $this->telegram()->reply(['file_path' => 'documents/backup.json.gz']);
        $this->telegram()->raw(new Response(200, [], $bytes));
        $this->send($this->message(null, ['document' => ['file_id' => 'bk-1', 'file_name' => 'backup.json.gz', 'mime_type' => 'application/gzip']], $chat));
    }

    /**
     * Field `$field` of task `$task`, as the schedule now has it.
     *
     * @return array<string, mixed>
     */
    private function field(int $task, int $field): array
    {
        $fields = $this->service(ScheduleScreen::class)->present()['tasks'][$task]['fields'] ?? [];

        return is_array($fields[$field] ?? null) ? $fields[$field] : [];
    }
}
