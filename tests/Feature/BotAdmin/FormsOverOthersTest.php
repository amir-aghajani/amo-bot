<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Database\OpenedRow;
use App\Modules\Agency\Models\AgencyLevel;
use App\Modules\Agency\Services\AgencyActions;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\AgentRestrictions;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Models\LoyaltyTier;
use App\Modules\Discounts\Models\Sale;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;

/**
 * An admin's draft in the bot (a discount code, a plan, an agency level, a payment method, a card, a server …) on a row
 * someone else saved since it was opened: refused with the panels' words, theirs standing, «🔄 دیدن نسخه تازه» in the
 * save's place opening the form anew. A single answer is saved on the row as it is by then.
 */
final class FormsOverOthersTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    /** @return iterable<string, array{string, \Closure(self): Model, string, string, int|string, array<string, mixed>}> The form's screen, its row, the answer typed for its first field, that field, its value as kept, and someone else's change */
    public static function forms(): iterable
    {
        yield 'a discount code' => ['dcf', static fn(): Model => DiscountCode::query()->create(['code' => 'NOWRUZ', 'type' => 'percent', 'value' => '20', 'first_purchase_only' => false, 'enabled' => true]), 'yalda', 'code', 'YALDA', ['max_uses' => 5]];
        yield 'a sale' => ['slf', static fn(): Model => Sale::query()->create(['name' => 'نوروز', 'percent' => 20, 'enabled' => true]), 'یلدا', 'name', 'یلدا', ['enabled' => false]];
        yield 'a loyalty tier' => ['lyf', static fn(): Model => LoyaltyTier::query()->create(['name' => 'طلایی', 'min_spent' => '500000', 'discount_percent' => 5, 'cashback_percent' => 0]), 'نقره‌ای', 'name', 'نقره‌ای', ['discount_percent' => 7]];
        yield 'a cashback rule' => ['cbf', static fn(): Model => CashbackRule::query()->create(['percent' => 5, 'order_types' => ['purchase'], 'enabled' => true, 'sort' => 1]), '۹', 'percent', 9, ['order_types' => ['renewal']]];
        yield 'a slice of the wheel' => ['whf', static fn(): Model => WheelPrize::query()->create(['label' => 'پوچ', 'kind' => RewardKind::Nothing, 'weight' => 5, 'enabled' => true, 'sort' => 1]), 'خالی', 'label', 'خالی', ['weight' => 9]];
        yield 'a plan' => ['ple', static fn(self $test): Model => $test->plan(['name' => 'یک‌ماهه'], $test->sellingServer()), 'دوماهه', 'name', 'دوماهه', ['price' => '150000.00']];
        yield 'an agency level' => ['agkn', static fn(): Model => AgencyLevel::query()->create(['name' => 'طلایی', 'price_per_gb' => '3000', 'sort' => 1]), 'برنزی', 'name', 'برنزی', ['price_per_gb' => '4000.00']];
        yield 'a payment method' => ['pmf', static fn(self $test): Model => $test->cardMethod(), 'کارت ملی', 'label', 'کارت ملی', ['min_account_days' => 10]];
        yield 'a server' => ['svf', static fn(self $test): Model => $test->panelServer(), 'DE-2', 'name', 'DE-2', ['capacity' => 50]];
    }

    /**
     * @param \Closure(self): Model $make
     * @param array<string, mixed> $theirs
     */
    #[DataProvider('forms')]
    public function testADraftOpenedBeforeSomeoneElsesSaveChangesNothing(string $form, \Closure $make, string $typed, string $field, int|string $value, array $theirs): void
    {
        $row = $make($this);
        $before = $row->refresh()->getAttribute($field);
        $edit = function () use ($form, $row, $field, $typed): void {
            $this->tapAs(Nav::to($form, 'edit', $row->getKey()));
            $this->tapAs(match (true) {
                $row instanceof Plan => Nav::to($form, 'f', $field),
                $row instanceof AgencyLevel, $row instanceof PaymentMethod, $row instanceof Server => Nav::to($form, 'e', $field),
                default => Nav::to($form, 'ask', 0),
            });
            $this->sayAs($typed);
        };

        $edit();
        $row->newQuery()->findOrFail($row->getKey())->update($theirs);
        $this->tapAs(Nav::to($form, 'save'));
        self::assertSame(OpenedRow::CHANGED_SINCE, $this->popup());
        self::assertStringContainsString('⚠️ ' . OpenedRow::CHANGED_SINCE, $this->said()[0]);
        self::assertNotContains(Nav::to($form, 'save'), $this->callbacks($this->buttonsCall()));
        self::assertContains(Nav::to($form, 'edit', $row->getKey()), $this->callbacks($this->buttonsCall()), 'the form anew');
        $row->refresh();
        self::assertEquals([$before, $theirs], [$row->getAttribute($field), array_intersect_key($row->attributesToArray(), $theirs)], 'theirs stands');

        $edit();
        $this->tapAs(Nav::to($form, 'save'));
        $row->refresh();
        self::assertEquals([$value, $theirs], [$row->getAttribute($field), array_intersect_key($row->attributesToArray(), $theirs)], 'opened again: both kept');
    }

    /** A card is edited in the bot on a form of its own, and in the panels with its method: a save of either holds the other's back. */
    public function testACardsDraftIsRefusedOnceItsMethodWasSaved(): void
    {
        $method = $this->cardMethod();
        $card = $method->cards()->firstOrFail();
        $edit = function () use ($method, $card): void {
            $this->tapAs(Nav::to('pmc', 'show', $method->id));
            $this->tapAs(Nav::to('pmcn', 'edit', $card->id));
            $this->tapAs(Nav::to('pmcn', 'e', 'holder'));
            $this->sayAs('Reza');
        };

        $edit();
        $this->service(PaymentMethods::class)->update($method, ['cards' => [['id' => $card->id, 'number' => $card->number, 'holder' => 'Sara', 'enabled' => false]]]);
        $this->tapAs(Nav::to('pmcn', 'save'));
        self::assertSame(OpenedRow::CHANGED_SINCE, $this->popup());
        self::assertContains(Nav::to('pmcn', 'edit', $card->id), $this->callbacks($this->buttonsCall()), 'the form anew');
        self::assertSame(['Sara', false], [$card->refresh()->holder, $card->enabled]);

        $edit();
        $this->tapAs(Nav::to('pmcn', 'save'));
        self::assertSame(['Reza', false], [$card->refresh()->holder, $card->enabled]);
    }

    /** An agent's terms are a draft too, on the customer's row and their shop's: changed in the panel since, never saved over. */
    public function testAnAgentsTermsAreRefusedOnceSomeoneElseChangedThem(): void
    {
        $silver = $this->agencyLevel(['name' => 'نقره‌ای']);
        $gold = $this->agencyLevel();
        $bot = $this->agentBot($this->agent($silver), traffic: 0);
        $agent = $bot->agent ?? self::fail('no agent');
        $edit = function () use ($agent): void {
            $this->tapAs(Nav::to('age', 'edit', $agent->id));
            $this->tapAs(Nav::to('age', 'cr'));
            $this->sayAs('۵۰۰۰۰');
        };

        $edit();
        $this->service(AgencyActions::class)->change($agent->fresh() ?? self::fail('gone'), ['level_id' => $gold->id, 'credit_limit' => '0', 'monthly_minimum' => '900000']);
        $this->tapAs(Nav::to('age', 'save'));
        self::assertSame(OpenedRow::CHANGED_SINCE, $this->popup());
        self::assertStringContainsString('⚠️ ' . OpenedRow::CHANGED_SINCE, $this->said()[0]);
        self::assertNotContains(Nav::to('age', 'save'), $this->callbacks($this->buttonsCall()));
        self::assertContains(Nav::to('age', 'edit', $agent->id), $this->callbacks($this->buttonsCall()), 'the form anew');
        self::assertSame([$gold->id, '0.00', '900000.00'], [$agent->refresh()->agency_level_id, $agent->credit_limit, $bot->refresh()->monthly_minimum], 'theirs stands');

        $edit();
        $this->tapAs(Nav::to('age', 'save'));
        self::assertSame([$gold->id, '50000.00', '900000.00'], [$agent->refresh()->agency_level_id, $agent->credit_limit, $bot->refresh()->monthly_minimum], 'opened again: both kept');
    }

    /** One tap on «پنهان از فروشگاه نماینده» sends both lists: a save made between its read and its write refuses it. */
    public function testATapOnWhatIsKeptFromAnAgentsShopNeverUndoesASaveMadeMeanwhile(): void
    {
        [$first, $second] = [$this->sellingServer('آلمان'), $this->sellingServer('هلند')];
        $bot = $this->agentBot(traffic: 0);
        $this->tapAs(Nav::to('agh', 'show', $bot->user_id));

        [$read, $meanwhile] = [false, false];
        $this->db()->beforeExecuting(function (string $sql) use ($bot, $second, &$read, &$meanwhile): void {
            // The screen's read of the lists is behind it, the write's own of the shop still to come: someone else's save.
            if ($read && !$meanwhile) {
                $meanwhile = true;
                $this->service(AgentRestrictions::class)->save(Bot::query()->findOrFail($bot->id), ['server_ids' => [$second->id], 'plan_ids' => []]);
            }
            $read = $read || str_contains($sql, '"hidden_by_owner" from');
        });
        $this->tapAs(Nav::to('agh', 'srv', $first->id, 1));
        self::assertTrue($meanwhile);
        self::assertSame(OpenedRow::CHANGED_SINCE, $this->popup());
        self::assertSame([$second->id], Bot::query()->findOrFail($bot->id)->hiddenServerIds(), 'theirs stands');
    }

    /**
     * One answer typed in the bot sets one value, on the row as it is by then: what was saved since the question stays. A
     * save that slips between that read and the write refuses it — what goes back beside the answer (a guide's title, its
     * other links) would undo it.
     */
    public function testAnAnswerIsSavedOnTheRowAsItIsAndNeverOverASaveMadeMeanwhile(): void
    {
        $platform = TutorialPlatform::query()->create(['name' => 'تلویزیون', 'kind' => PlatformKind::Other, 'is_active' => true, 'sort' => 1]);
        $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'AmoTun', 'is_active' => true, 'sort' => 1]);

        $this->tapAs(Nav::to('tug', 'e', $guide->id));
        $guide->newQuery()->findOrFail($guide->id)->update(['title' => 'AmoTun 2']);
        $this->sayAs('نصب کنید');
        self::assertSame(['AmoTun 2', 'نصب کنید'], [$guide->refresh()->title, $guide->body]);

        $this->tapAs(Nav::to('tug', 'e', $guide->id));
        $meanwhile = false;
        $this->db()->beforeExecuting(static function (string $sql) use ($guide, &$meanwhile): void {
            // The write's own read of the row, the screen's read behind it: someone else's save comes first.
            if (!$meanwhile && str_contains($sql, 'tutorial_guides') && str_contains($sql, 'limit 1')) {
                $meanwhile = true;
                $guide->newQuery()->findOrFail($guide->id)->update(['title' => 'AmoTun 3']);
            }
        });
        $this->sayAs('باز کنید');
        self::assertTrue($meanwhile);
        self::assertStringContainsString(OpenedRow::CHANGED_SINCE, $this->said()[0]);
        self::assertSame(['AmoTun 3', 'نصب کنید'], [$guide->refresh()->title, $guide->body], 'theirs stands');
    }
}
