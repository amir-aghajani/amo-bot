<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Core\Security\Encrypter;
use App\Modules\Backups\BackupReader;
use App\Modules\Backups\BackupScope;
use App\Modules\Backups\BackupWriter;
use App\Modules\Backups\Restorer;
use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Users\Models\User;
use Tests\DatabaseTestCase;

/**
 * A backup made before 0.11.1 holds no allow or block list of the payment methods, nor their least account age: its
 * restore keeps those of each customer and method it brings back as they are now — a fraudster blocked since stays
 * blocked —, drops those of a customer or a method made since (gone with the restore), and says so before restoring.
 * A file made since holds them, and its restore replaces them.
 */
final class RestoreKeepsPaymentRulesTest extends DatabaseTestCase
{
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
        self::assertSame([], $this->db()->select('PRAGMA foreign_key_check(' . self::sqlTable('payment_method_users') . ')'));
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

    private function backup(BackupScope $scope): string
    {
        $path = $this->scratchDir() . '/' . bin2hex(random_bytes(4)) . '.json.gz';
        $this->service(BackupWriter::class)->write($scope, $path);

        return $path;
    }

    /**
     * The file restored as it is: the rows put back, and what the admin is told first.
     *
     * @return array{array<string, int>, list<string>}
     */
    private function restore(string $path): array
    {
        $contents = $this->service(BackupReader::class)->read($path);
        $restorer = $this->service(Restorer::class);
        $analysis = $restorer->analyse($path, $contents);

        return [$restorer->restore($path, $contents, $analysis), $analysis->warnings()];
    }

    /** The file as 0.11.0 wrote it: none of 0.11.1's tables, none of its columns, signed again. */
    private function beforeRules(string $path): string
    {
        $lines = gzfile($path) ?: [];
        array_pop($lines);
        $signature = hash_init('sha256', HASH_HMAC, $this->service(Encrypter::class)->macKey(BackupWriter::PURPOSE));
        $gone = static fn(string $table): bool => str_starts_with($table, 'tutorial_') || $table === 'payment_method_users';
        $out = '';
        $skipping = false;
        $drop = [];
        foreach ($lines as $i => $line) {
            $document = json_decode($line, true);
            if ($i === 0 && is_array($document)) {
                $line = json_encode(['app_version' => '0.11.0'] + $document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            } elseif (is_array($document) && isset($document['table'])) {
                $skipping = $gone((string) $document['table']);
                $drop = array_keys(array_intersect($document['columns'], self::NEW_COLUMNS));
                if ($drop !== []) {
                    $document['columns'] = array_values(array_diff_key($document['columns'], array_flip($drop)));
                    $line = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                }
            } elseif (is_array($document) && isset($document['end']['rows'])) {
                $skipping = false;
                $document['end']['rows'] = array_filter($document['end']['rows'], static fn(string $table): bool => !$gone($table), ARRAY_FILTER_USE_KEY);
                $line = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            } elseif (is_array($document) && array_is_list($document) && $drop !== [] && !$skipping) {
                $line = json_encode(array_values(array_diff_key($document, array_flip($drop))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
            if ($skipping) {
                continue;
            }
            hash_update($signature, $line);
            $out .= $line;
        }
        $out .= json_encode(['signature' => hash_final($signature)]) . "\n";
        $copy = $this->scratchDir() . '/' . bin2hex(random_bytes(4)) . '.json.gz';
        file_put_contents($copy, (string) gzencode($out));
        self::assertSame('0.11.0', $this->service(BackupReader::class)->read($copy)->appVersion);

        return $copy;
    }
}
