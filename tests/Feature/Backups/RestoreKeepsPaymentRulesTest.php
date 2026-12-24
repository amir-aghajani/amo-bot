<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Modules\Backups\BackupScope;
use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Users\Models\User;
use Tests\DatabaseTestCase;
use Tests\Support\BackupFiles;

/**
 * A backup made before 0.11.1 holds no allow or block list of the payment methods, nor their least account age: its
 * restore keeps those of each customer and method it brings back as they are now — a fraudster blocked since stays
 * blocked —, drops those of a customer or a method made since (gone with the restore), and says so before restoring.
 * A file made since holds them, and its restore replaces them.
 */
final class RestoreKeepsPaymentRulesTest extends DatabaseTestCase
{
    use BackupFiles;

    private const NEW_TABLES = ['tutorial_platforms', 'tutorial_guides', 'tutorial_media', 'payment_method_users'];

    /** What 0.11.1 added to the tables a 0.11.0 file holds. */
    private const NEW_COLUMNS = ['min_account_days', 'refunded_amount', 'delivered_bytes', 'delivered_hours', 'used_before_bytes', 'prior_used_bytes', 'owner_since', 'counted_from', 'counted_used_bytes'];

    public function testAShopsRestoreOfAFileMadeBeforeTheRulesKeepsThoseOfWhatItBringsBack(): void
    {
        $bot = $this->agentBot();
        [$ali, $card, $wallet] = CurrentBot::run($bot, fn(): array => [$this->customer(['telegram_id' => 1001]), $this->cardMethod(), $this->cardMethod('کارت به کارت (ملی)')]);
        $path = $this->beforeRules($this->backup(BackupScope::shop($bot->id)));

        // Built since the backup: an age rule, a block, an allow — and a customer the file does not hold, blocked too.
        $reza = CurrentBot::run($bot, function () use ($ali, $card, $wallet): User {
            $card->forceFill(['min_account_days' => 30])->save();
            $wallet->forceFill(['min_account_days' => 7])->save();
            PaymentMethodUser::query()->create(['payment_method_id' => $card->id, 'user_id' => $ali->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی', 'created_by' => 'admin']);
            PaymentMethodUser::query()->create(['payment_method_id' => $wallet->id, 'user_id' => $ali->id, 'rule' => MethodRule::Allow, 'note' => null, 'created_by' => 'admin']);
            $reza = $this->customer(['telegram_id' => 1002]);
            PaymentMethodUser::query()->create(['payment_method_id' => $card->id, 'user_id' => $reza->id, 'rule' => MethodRule::Block, 'created_by' => 'admin']);

            return $reza;
        });
        // Another shop's rule is never touched.
        $mainCard = $this->cardMethod();
        $main = PaymentMethodUser::query()->create(['payment_method_id' => $mainCard->id, 'user_id' => $this->customer(['telegram_id' => 2001])->id, 'rule' => MethodRule::Block, 'created_by' => 'admin']);

        [$restored, $warnings] = $this->restore($path);

        self::assertSame(0, $restored['payment_method_users'] ?? 0);
        self::assertContains('لیست سفید و سیاه روش‌های پرداخت و حداقل عمر حساب در این پشتیبان نیست (پیش از نسخه 0.11.1 ساخته شده): آنچه الان برای مشتری‌ها و روش‌هایی که پشتیبان برمی‌گرداند تنظیم شده، می‌ماند.', $warnings, 'said before restoring');
        self::assertFalse(User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($reza->id)->exists(), 'the customer made since is not in the file');
        $rules = PaymentMethodUser::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('bot_id', $bot->id)->orderBy('id')->get(['payment_method_id', 'user_id', 'rule', 'note', 'created_by'])->map(static fn(PaymentMethodUser $rule): array => [$rule->payment_method_id, $rule->user_id, $rule->rule, $rule->note, $rule->created_by])->all();
        self::assertSame([[$card->id, $ali->id, MethodRule::Block, 'رسید جعلی', 'admin'], [$wallet->id, $ali->id, MethodRule::Allow, null, 'admin']], $rules, 'Ali\'s rules as they were; the one of a customer made since gone');
        self::assertSame([30, 7], [PaymentMethod::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($card->id)->min_account_days, PaymentMethod::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($wallet->id)->min_account_days], 'each method\'s least account age too');
        self::assertTrue(PaymentMethodUser::query()->whereKey($main->id)->exists(), 'the main shop\'s rule untouched');
    }

    public function testTheWholeInstallationsRestoreOfAFileMadeBeforeTheRulesKeepsThemAndAFileMadeSinceReplacesThem(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);
        $card = $this->cardMethod();
        $since = $this->backup(BackupScope::installation());
        $before = $this->beforeRules($since);
        $card->forceFill(['min_account_days' => 30])->save();
        PaymentMethodUser::query()->create(['payment_method_id' => $card->id, 'user_id' => $ali->id, 'rule' => MethodRule::Block, 'created_by' => 'admin']);

        [, $warnings] = $this->restore($before);
        self::assertCount(2, $warnings, '«آموزش» and the rules, each a line');
        self::assertSame([1, 30], [PaymentMethodUser::query()->count(), PaymentMethod::query()->findOrFail($card->id)->min_account_days]);

        [, $warnings] = $this->restore($since);
        self::assertSame([], $warnings);
        self::assertSame([0, null], [PaymentMethodUser::query()->count(), PaymentMethod::query()->findOrFail($card->id)->min_account_days], 'the file\'s own: none');
    }

    /** The file as 0.11.0 wrote it: none of 0.11.1's tables, none of its columns. */
    private function beforeRules(string $path): string
    {
        return $this->olderFile($path, '0.11.0', self::NEW_TABLES, self::NEW_COLUMNS);
    }
}
