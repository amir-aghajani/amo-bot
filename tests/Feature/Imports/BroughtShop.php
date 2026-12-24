<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Models\GiftCode;
use App\Modules\Settings\Models\Setting;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Support\Models\Ticket;
use App\Modules\Telegram\Emoji\EmojiMap;
use App\Modules\Telegram\Models\BotChannel;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;

/** What a bot's end-to-end test (an HttpTestCase) compares: the shop as an import leaves it, read back. */
trait BroughtShop
{
    /**
     * Customers, wallet lines, groups, categories, plans, services, codes, cards, channels, payment methods, their rules
     * and cashback, settings, devices and guides, tickets and the emoji map — each as the owner reads it, without ids or
     * times of the run.
     *
     * @return array<string, array<array-key, mixed>>
     */
    private function shop(): array
    {
        $servers = Server::query()->pluck('name', 'id')->all();
        $plans = Plan::query()->pluck('name', 'id')->all();
        $telegram = User::query()->pluck('telegram_id', 'id')->all();
        $methods = PaymentMethod::query()->pluck('label', 'id')->all();
        $groups = $this->db()->table('customer_groups')->pluck('name', 'id')->all();
        $planServers = [];
        foreach ($this->db()->table('plan_servers')->orderBy('sort')->get() as $row) {
            $planServers[$row->plan_id][] = $servers[$row->server_id];
        }

        return [
            // [username, phone, status, role, discount %, brought by, groups, balance, phone excused, bought before]
            'customers' => User::query()->with('groups')->orderBy('telegram_id')->get()->mapWithKeys(static fn(User $user): array => [$user->telegram_id => [$user->username, $user->phone, $user->status->value, $user->role->value, $user->discount_percent, $user->referred_by === null ? null : $telegram[$user->referred_by], $user->groups->pluck('name')->all(), $user->balance(), (bool) $user->phone_exempt, $user->bought_elsewhere_at !== null]])->all(),
            'wallet' => WalletTransaction::query()->orderBy('id')->get()->map(static fn(WalletTransaction $line): array => [$telegram[$line->user_id], $line->type->value, $line->amount, $line->balance_after])->all(),
            'groups' => array_map(boolval(...), $this->db()->table('customer_groups')->orderBy('sort')->pluck('agent_pricing', 'name')->all()),
            'categories' => array_map(boolval(...), PlanCategory::query()->orderBy('sort')->pluck('is_active', 'name')->all()),
            // [category, price, agent price, hours, GB, devices, note, on, servers]
            'plans' => Plan::query()->with('category')->orderBy('sort')->get()->mapWithKeys(static fn(Plan $plan): array => [$plan->name => [$plan->category?->name, $plan->price, $plan->agent_price, $plan->duration_hours, $plan->traffic_gb, $plan->ip_limit, $plan->checkout_note, $plan->is_active, $planServers[$plan->id] ?? []]])->all(),
            // [customer, server, plan, test, label, link, traffic limit, end, claimed]
            'services' => Subscription::query()->orderBy('id')->get()->mapWithKeys(static fn(Subscription $service): array => [$service->remote_name => [$telegram[$service->user_id], $servers[$service->server_id], $service->plan_id === null ? null : $plans[$service->plan_id], $service->is_test, $service->label, $service->subscription_url, $service->traffic_limit_bytes, $service->expires_at?->format('Y-m-d H:i:s'), $service->claimed_at !== null]])->all(),
            // [type, value, uses, per customer, orders, plans, servers, first purchase, ends, on, note]
            'discount_codes' => DiscountCode::query()->orderBy('id')->get()->mapWithKeys(static fn(DiscountCode $code): array => [$code->code => [
                $code->type->value,
                $code->value,
                $code->max_uses,
                $code->per_user,
                $code->order_types,
                $code->plan_ids === null ? null : array_map(static fn(int $id): string => $plans[$id], $code->plan_ids),
                $code->server_ids === null ? null : array_map(static fn(int $id): string => $servers[$id], $code->server_ids),
                $code->first_purchase_only,
                $code->ends_at?->format('Y-m-d H:i:s'),
                $code->enabled,
                $code->note,
            ]])->all(),
            'gift_codes' => GiftCode::query()->orderBy('id')->pluck('amount', 'code')->all(),
            'cards' => PaymentCard::query()->with('method')->orderBy('id')->get()->map(static fn(PaymentCard $card): array => [$card->method?->label, $card->method?->enabled, $card->number, $card->holder, $card->enabled])->all(),
            'channels' => BotChannel::query()->orderBy('id')->get()->map(static fn(BotChannel $channel): array => [$channel->chat_id, $channel->title, $channel->username, $channel->invite_link])->all(),
            // [label, driver, on, least, most]
            'payment_methods' => PaymentMethod::query()->orderBy('sort')->orderBy('id')->get()->map(static fn(PaymentMethod $method): array => [$method->label, $method->driver, $method->enabled, $method->min_amount, $method->max_amount])->all(),
            'method_rules' => PaymentMethodUser::query()->orderBy('id')->get()->map(static fn(PaymentMethodUser $rule): array => [$methods[$rule->payment_method_id], $telegram[$rule->user_id], $rule->rule->value, $rule->note])->all(),
            'cashback' => CashbackRule::query()->orderBy('id')->get()->map(static fn(CashbackRule $rule): array => [$rule->payment_method_id === null ? null : $methods[$rule->payment_method_id], $rule->percent, $rule->order_types, $rule->customer_group_id === null ? null : $groups[$rule->customer_group_id], $rule->enabled])->all(),
            'settings' => Setting::query()->orderBy('bot_id')->orderBy('key')->get()->map(static fn(Setting $setting): array => [$setting->bot_id, $setting->key, $setting->value])->all(),
            // device => [on, [[guide, on, media]]]
            'tutorials' => TutorialPlatform::query()->with('guides.media')->orderBy('sort')->orderBy('id')->get()->mapWithKeys(static fn(TutorialPlatform $platform): array => [$platform->name => [$platform->is_active, $platform->guides->map(static fn(TutorialGuide $guide): array => [$guide->title, $guide->is_active, $guide->media->count()])->all()]])->all(),
            // [customer, subject, status, messages, opened, closed]
            'tickets' => Ticket::query()->with('messages')->orderBy('id')->get()->map(static fn(Ticket $ticket): array => [$telegram[$ticket->user_id], $ticket->subject, $ticket->status->value, $ticket->messages->count(), $ticket->created_at?->format('Y-m-d H:i:s'), $ticket->closed_at?->format('Y-m-d H:i:s')])->all(),
            'emojis' => $this->service(EmojiMap::class)->stored(),
        ];
    }
}
