<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Agency\Enums\AgencyRequestStatus;
use App\Modules\Agency\Models\AgencyLevel;
use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Agency\Services\AgencyActions;
use App\Modules\Agency\Services\AgencySettings;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\AgencyReview;
use App\Modules\Telegram\Reports\UserManagement;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * A request to become an agent in the report group: its report with «تایید» / «رد» for the bot's admins only, «تایید»
 * asking which level — a button each, named with its price per GB (the program's default credit comes with it) —, the
 * customer told as from the agents page, and the verdict reported under the request, whose buttons go — here at once,
 * or when it was decided elsewhere. An agent's renewal request is approved at once, by the program's term. (Presses in
 * an agent's group: Security\GroupButtonsAcrossShopsTest.)
 */
final class AgencyReviewTest extends BotTestCase
{
    /** The request's report in the group, as the buttons' message. */
    private const REQUEST_POST = 3131;

    /** @var array<string, int> */
    private array $threads;

    private User $customer;
    private AgencyLevel $level;

    protected function setUp(): void
    {
        parent::setUp();

        $this->threads = $this->reportGroup();
        $this->agencyProgram(credit: '200000');
        $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        $this->customer = $this->customer(['username' => 'ali']);
        $this->level = $this->agencyLevel();
    }

    public function testARequestIsReportedWithItsButtons(): void
    {
        $this->send($this->tap('agency:apply'));
        $this->send($this->message('کانال فروش دارم'));

        $request = AgencyRequest::query()->sole();
        $report = ReportMessage::query()->where('topic', 'agency')->sole();
        self::assertSame("agency:{$request->id}", $report->ref);
        self::assertStringContainsString("🤝 <b>درخواست نمایندگی</b> · \u{200E}#{$request->id}", $report->text);
        self::assertStringContainsString('<code>' . self::CHAT . '</code>', $report->text, 'who asked');
        self::assertStringContainsString('📝 توضیح مشتری: کانال فروش دارم', $report->text);
        self::assertSame([...AgencyReview::buttons($request->id), ...UserManagement::buttons($this->customer->id)], (array) $report->keyboard);
        self::assertSame([["ag:no:{$request->id}", "ag:ok:{$request->id}"], ["um:n:{$this->customer->id}"]], array_map(static fn(array $row): array => array_column($row, 'callback_data'), (array) $report->keyboard), 'the wire format: «رد» and «تایید», then «⚙️ مدیریت کاربر»');
    }

    public function testABotAdminApprovesOnALevelAndTheCustomerIsTold(): void
    {
        $other = $this->agencyLevel(['name' => 'برنزی', 'price_per_gb' => '4000']);
        $request = $this->agencyRequest($this->customer);

        $this->send($this->press("ag:ok:{$request->id}"));
        self::assertSame(['editMessageReplyMarkup', 'answerCallbackQuery'], $this->calls());
        self::assertSame([self::picking($request, $other), self::picking($request, $this->level), "ag:bk:{$request->id}"], $this->callbacks(0), 'a level a button, in their order — the first on the right —, then back');
        $labels = array_column(array_merge(...$this->inlineKeyboard(0)), 'text');
        foreach ([[$this->level, $labels[1]], [$other, $labels[0]]] as [$level, $label]) {
            self::assertStringContainsString($level->name, $label);
            self::assertStringContainsString(Money::format($level->price_per_gb), $label, 'named with its price per GB');
        }
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status, 'a level is still to pick');

        // Its price changed while the levels stood there: not the price the button said, so they are shown again.
        $other->forceFill(['price_per_gb' => '9000'])->save();
        $this->send($this->press($this->callbacks(0)[0]));
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status);
        self::assertSame('نام یا قیمت این سطح عوض شده است؛ سطح‌ها را دوباره ببینید و انتخاب کنید.', $this->popup());
        self::assertContains(self::picking($request, $other), $this->callbacks(0), 'at its price now');
        $other->forceFill(['price_per_gb' => '4000'])->save();

        $this->send($this->press(self::picking($request, $other)));
        $request->refresh();
        self::assertSame([AgencyRequestStatus::Approved, $other->id, '@boss'], [$request->status, $request->level_id, $request->reviewer]);
        $agent = $this->customer->refresh();
        self::assertSame([$other->id, '200000.00'], [$agent->agency_level_id, $agent->credit_limit], "the program's default credit");

        self::assertSame([self::text(BotText::AgencyApproved, ['level' => 'برنزی', 'price' => '۴٬۰۰۰ تومان', 'credit' => '۲۰۰٬۰۰۰ تومان'])], $this->telegram()->sentTo(self::CHAT));
        self::assertSame(['sendMessage', 'editMessageReplyMarkup', 'answerCallbackQuery'], $this->calls());
        self::assertSame(['inline_keyboard' => []], $this->markup(1), 'nothing left to press');
        self::assertSame(1, ReportMessage::query()->where('reply_ref', "agency:{$request->id}")->where('clears_buttons', true)->count(), 'the verdict goes under the request');
    }

    public function testABotAdminRejectsAndBackLeavesItOpen(): void
    {
        $request = $this->agencyRequest($this->customer);

        $this->send($this->press("ag:ok:{$request->id}"));
        $this->send($this->press("ag:bk:{$request->id}"));
        self::assertSame(["ag:no:{$request->id}", "ag:ok:{$request->id}"], $this->callbacks(0));
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status);

        $this->send($this->press("ag:no:{$request->id}"));
        self::assertSame([AgencyRequestStatus::Rejected, null, '@boss'], [$request->refresh()->status, $request->reason, $request->reviewer]);
        self::assertSame([self::text(BotText::AgencyRejected, ['note' => ''])], $this->telegram()->sentTo(self::CHAT), 'with no note');
        self::assertFalse($this->customer->refresh()->isAgent());
    }

    /** A bot admin is the shop's customer too: their own request is another admin's to approve — its buttons stay for them. */
    public function testAnAdminsOwnRequestIsAnotherAdminsToApprove(): void
    {
        $boss = User::query()->where('telegram_id', self::GROUP_ADMIN)->sole();
        $request = $this->agencyRequest($boss);

        $this->send($this->press(self::picking($request, $this->level)));

        self::assertSame(['answerCallbackQuery'], $this->calls(), 'its buttons stay');
        self::assertSame(ActorRefusedException::OWN_REQUEST, $this->popup());
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status);
        self::assertFalse($boss->refresh()->isAgent());

        $this->admin(['telegram_id' => 7070, 'username' => 'reza']);
        $this->send($this->press(self::picking($request, $this->level), 7070));
        self::assertSame([AgencyRequestStatus::Approved, '@reza'], [$request->refresh()->status, $request->reviewer]);
    }

    public function testOnlyTheBotsAdminsMayDecide(): void
    {
        $request = $this->agencyRequest($this->customer);

        foreach ([self::CHAT, self::GROUP_MEMBER] as $who) {
            $this->send($this->press("ag:lv:{$request->id}:{$this->level->id}", $who));
            self::assertSame(['answerCallbackQuery'], $this->calls());
            self::assertSame('true', $this->params(0)['show_alert']);
        }
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status);
    }

    public function testARequestDecidedElsewhereLosesItsButtons(): void
    {
        $request = $this->agencyRequest($this->customer);
        $this->service(AgencyActions::class)->reject($request, $this->panelActor(), null);

        $this->send($this->press("ag:lv:{$request->id}:{$this->level->id}"));

        self::assertSame(['editMessageReplyMarkup', 'answerCallbackQuery'], $this->calls());
        self::assertSame('این درخواست رد شده است.', $this->popup(), 'what it came to');
        self::assertSame(AgencyRequestStatus::Rejected, $request->refresh()->status);
        self::assertFalse($this->customer->refresh()->isAgent());
    }

    public function testTermsRefusedAsTheyStandKeepTheRequestsButtonsForAnotherTry(): void
    {
        $request = $this->agencyRequest($this->customer);
        // The program's term would end the agency past the last day the shop keeps (LocalTime::LAST_DAY).
        Carbon::setTestNow('2030-01-01 12:00:00');
        $settings = $this->service(AgencySettings::class);
        $settings->save(['term_days' => AgencySettings::TERM_MAX_DAYS] + $settings->present());

        $this->send($this->press(self::picking($request, $this->level)));

        self::assertSame(['editMessageReplyMarkup', 'answerCallbackQuery'], $this->calls());
        self::assertSame(AgencyReview::buttons($request->id), $this->buttonsUnder(self::REQUEST_POST), "the request's buttons back, never taken off");
        self::assertSame('true', $this->params(1)['show_alert']);
        self::assertStringContainsString('تاریخ پایان نمایندگی نمی‌تواند بعد از', (string) $this->popup(), 'why, in a popup');
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status);
        self::assertFalse($this->customer->refresh()->isAgent());
    }

    public function testWithoutLevelsThereIsNothingToApproveOn(): void
    {
        $request = $this->agencyRequest($this->customer);
        $this->level->delete();

        $this->send($this->press("ag:ok:{$request->id}"));

        self::assertSame(['answerCallbackQuery'], $this->calls(), 'the buttons stay');
        self::assertStringContainsString('هنوز سطح نمایندگی تعریف نشده است', (string) $this->popup());
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status);
    }

    public function testARenewalsApprovalMovesTheAgentsEndOnByTheProgramsTermAtOnce(): void
    {
        $this->term(30);
        $agent = $this->agent($this->level, overrides: ['telegram_id' => self::AGENT_TELEGRAM_ID]);
        $bot = $this->sellingTerms($agent->ownBot ?? self::fail('no shop'), Carbon::now()->addDays(2)->startOfHour());
        $end = $bot->agency_expires_at?->copy()->addDays(30) ?? self::fail('no end');
        $request = $this->renewalRequest($agent);

        // A level is no renewal's: the press decides nothing.
        $this->send($this->press("ag:lv:{$request->id}:{$this->level->id}"));
        self::assertSame(['answerCallbackQuery'], $this->calls());
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status);

        $this->send($this->press("ag:ok:{$request->id}"));
        $request->refresh();
        self::assertSame([AgencyRequestStatus::Approved, '@boss', $end->toDateTimeString()], [$request->status, $request->reviewer, $request->extended_to?->toDateTimeString()], 'no level to pick: approved at once');
        self::assertSame($end->toDateTimeString(), $bot->refresh()->agency_expires_at?->toDateTimeString());
        self::assertSame(['inline_keyboard' => []], $this->markup(1), 'nothing left to press');
        self::assertSame('✅ نمایندگی تمدید شد تا ' . Persian::date($end, withTime: true) . '.', $this->popup());
        self::assertSame([self::text(BotText::AgencyRenewed, ['date' => Persian::date($end, withTime: true)])], $this->telegram()->sentTo(self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString("✅ درخواست تمدید نمایندگی \u{200E}#{$request->id} تایید شد", (string) ReportMessage::query()->where('reply_ref', "agency:{$request->id}")->sole()->text);
    }

    public function testARenewalTheProgramGivesNoTermForKeepsItsButtonsForThePanel(): void
    {
        $this->term(0);
        $agent = $this->agent($this->level, overrides: ['telegram_id' => self::AGENT_TELEGRAM_ID]);
        $this->sellingTerms($agent->ownBot ?? self::fail('no shop'), Carbon::now()->addDays(2));
        $request = $this->renewalRequest($agent);

        $this->send($this->press("ag:ok:{$request->id}"));

        self::assertSame(['answerCallbackQuery'], $this->calls(), 'its buttons stay');
        self::assertSame(AgencyActions::RENEWAL_NO_TERM, $this->popup());
        self::assertSame('true', $this->params(0)['show_alert']);
        self::assertSame(AgencyRequestStatus::Pending, $request->refresh()->status);

        $this->send($this->press("ag:no:{$request->id}"));
        self::assertSame(AgencyRequestStatus::Rejected, $request->refresh()->status, '«رد» still goes');
        self::assertSame([self::text(BotText::AgencyRenewalRejected, ['note' => ''])], $this->telegram()->sentTo(self::AGENT_TELEGRAM_ID));
    }

    /** The program's «مدت نمایندگی», in days; 0 for none. */
    private function term(int $days): void
    {
        $settings = $this->service(AgencySettings::class);
        $settings->save(['term_days' => $days] + $settings->present());
    }

    /** A press on a button under the request's report in the agency topic — by a bot admin unless told otherwise. */
    /** A level's button under the request, holding the name and price it says. */
    private static function picking(AgencyRequest $request, AgencyLevel $level): string
    {
        return "ag:lv:{$request->id}:{$level->id}:" . self::mark($level->name, Money::format($level->price_per_gb));
    }

    private function press(string $data, int $from = self::GROUP_ADMIN): Update
    {
        return $this->groupTap($data, self::REQUEST_POST, $this->threads['agency'], $from);
    }
}
