<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Telegram\Admin\Ui\Nav;
use Tests\BotTestCase;

/**
 * A payment method switched off while customers on its allow list still use it says so wherever its switch shows in the
 * bot's management — its screen's «وضعیت» and a line over the list: «⏸ خاموش · برای ۲ مشتری لیست سفید روشن» (the panel's
 * words); off with nobody allowed, «⏸ خاموش» alone.
 */
final class OwnerPaymentSwitchLineTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testOffButAllowedIsSaidOnTheMethodAndOverTheList(): void
    {
        $card = $this->cardMethod(overrides: ['enabled' => false]);

        $this->send($this->tap(Nav::to('pmv', 'show', $card->id), chat: self::OWNER));
        self::assertStringContainsString('وضعیت: <b>⏸ خاموش</b>', $this->said()[0], 'nobody allowed: off');

        foreach ([5301, 5302] as $telegramId) {
            PaymentMethodUser::query()->create(['payment_method_id' => $card->id, 'user_id' => $this->customer(['telegram_id' => $telegramId])->id, 'rule' => MethodRule::Allow]);
        }
        PaymentMethodUser::query()->create(['payment_method_id' => $card->id, 'user_id' => $this->customer(['telegram_id' => 5303])->id, 'rule' => MethodRule::Block]);

        $this->send($this->tap(Nav::to('pmv', 'show', $card->id), chat: self::OWNER));
        self::assertStringContainsString('وضعیت: <b>⏸ خاموش · برای ۲ مشتری لیست سفید روشن</b>', $this->said()[0]);

        $this->send($this->tap(Nav::to('pm'), chat: self::OWNER));
        self::assertStringContainsString('کارت به کارت (ملت): ⏸ خاموش · برای ۲ مشتری لیست سفید روشن', $this->said()[0]);
        self::assertContains('⏸ کارت به کارت (ملت) · ۱ کارت', $this->buttonLabels(0), 'its chip: off');
    }
}
