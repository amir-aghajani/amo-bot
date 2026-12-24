<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Agency\Enums\AgencyRequestStatus;
use App\Modules\Agency\Enums\TrafficTransactionType;
use App\Modules\Bots\Enums\SellingSuspension;
use App\Modules\Catalog\Enums\PlanBadge;
use App\Modules\Discounts\Enums\CodeState;
use App\Modules\Discounts\Enums\DiscountType;
use App\Modules\Imports\Enums\ImportPhase;
use App\Modules\Imports\Enums\ImportStage;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Orders\Enums\ManualPayment;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Enums\DepositStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Reviews\Enums\ReviewStatus;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Enums\GiftCodeStatus;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Enums\PrizeState;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Subscriptions\Enums\GrantStatus;
use App\Modules\Subscriptions\Enums\MigrationMode;
use App\Modules\Subscriptions\Enums\MigrationStatus;
use App\Modules\Subscriptions\Enums\RefundBasis;
use App\Modules\Subscriptions\Enums\RefundReason;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Enums\TestState;
use App\Modules\Support\Enums\TicketChannel;
use App\Modules\Support\Enums\TicketStatus;
use App\Modules\Telegram\Broadcasts\BroadcastStatus;
use App\Modules\Users\Enums\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the states and kinds of the shop's rows are called: tests/Fixtures/labels.json holds the words of every enum the
 * panels keep a copy of (lib/statuses.ts) as they are — the contract that copy is held to by its own test. A label
 * changed here fails until its line in the fixture is the one the failure prints; then the panels' test names what to
 * change there.
 */
final class EnumLabelsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../Fixtures/labels.json';

    /** Each enum by its name in the panels' lib/statuses.ts (an import's stages: components/imports/words.ts; a meter's states: lib/subscriptions.ts). */
    private const ENUMS = [
        'ORDER_STATUS' => OrderStatus::class,
        'ORDER_TYPE' => OrderType::class,
        'ORDER_PRICING' => OrderPricing::class,
        'MANUAL_PAYMENT' => ManualPayment::class,
        'PAYMENT_STATUS' => PaymentStatus::class,
        'DEPOSIT_STATUS' => DepositStatus::class,
        'SUBSCRIPTION_STATUS' => SubscriptionStatus::class,
        'TEST_STATE' => TestState::class,
        'RENEWAL_METHOD' => RenewalMethod::class,
        'REFUND_BASIS' => RefundBasis::class,
        'REFUND_REASON' => RefundReason::class,
        'GRANT_STATUS' => GrantStatus::class,
        'MIGRATION_STATUS' => MigrationStatus::class,
        'MIGRATION_MODE' => MigrationMode::class,
        'BROADCAST_STATUS' => BroadcastStatus::class,
        'TICKET_STATUS' => TicketStatus::class,
        'TICKET_CHANNEL' => TicketChannel::class,
        'REVIEW_STATUS' => ReviewStatus::class,
        'GIFT_CODE_STATUS' => GiftCodeStatus::class,
        'GIFT_CODE_KIND' => GiftCodeKind::class,
        'DISCOUNT_STATE' => CodeState::class,
        'DISCOUNT_TYPE' => DiscountType::class,
        'GIFT_KIND' => GiftKind::class,
        'GIFT_MODE' => GiftMode::class,
        'ORDER_GIFT_STATUS' => OrderGiftStatus::class,
        'WHEEL_PRIZE_KIND' => RewardKind::class,
        'PRIZE_STATE' => PrizeState::class,
        'AGENCY_REQUEST_STATUS' => AgencyRequestStatus::class,
        'TRAFFIC_TYPE' => TrafficTransactionType::class,
        'SELLING_SUSPENSION' => SellingSuspension::class,
        'USER_STATUS' => UserStatus::class,
        'IMPORT_PHASE' => ImportPhase::class,
        'IMPORT_STAGE' => ImportStage::class,
        'CORE_STATE' => CoreState::class,
        'METER_STATE' => MeterState::class,
        'PLAN_BADGE' => PlanBadge::class,
    ];

    /** @return array<string, array{string, class-string<\BackedEnum>}> */
    public static function enums(): array
    {
        $enums = [];
        foreach (self::ENUMS as $name => $enum) {
            $enums[$name] = [$name, $enum];
        }

        return $enums;
    }

    /** @param class-string<\BackedEnum> $enum */
    #[DataProvider('enums')]
    public function testTheFixtureHoldsTheEnumsWords(string $name, string $enum): void
    {
        $words = [];
        foreach ($enum::cases() as $case) {
            $words[(string) $case->value] = $case instanceof SellingSuspension ? $case->words() : [$case, 'label']();
        }

        self::assertSame($words, self::fixture()[$name] ?? null, sprintf(
            'Its line in tests/Fixtures/labels.json is to be: "%s": %s',
            $name,
            json_encode($words, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ));
    }

    public function testTheFixtureHoldsNoOtherEnum(): void
    {
        self::assertSame(array_keys(self::ENUMS), array_keys(self::fixture()));
    }

    /** One spelling of a state: the half-space before «شده» and «نشده», none after a letter that joins to nothing («لغوشده»). */
    public function testAStateIsSpelledOneWay(): void
    {
        foreach (self::fixture() as $name => $words) {
            if (str_ends_with($name, '_STATUS') || str_ends_with($name, '_STATE') || $name === 'IMPORT_PHASE') {
                foreach (array_filter($words) as $value => $word) {
                    self::assertDoesNotMatchRegularExpression('/ ن?شده$/uD', $word, "{$name}.{$value}");
                }
            }
        }
    }

    /** @return array<string, array<string, string|null>> */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
    }
}
