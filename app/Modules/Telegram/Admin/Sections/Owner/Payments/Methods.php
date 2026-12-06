<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Payments;

use App\Core\Security\Encrypter;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Owner\Forms\DescribedForm;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Json;
use Illuminate\Database\Connection;

/**
 * The payment methods as the API answers them, for the screens that work on one: the list in checkout order, one of
 * it, the gateway drivers described, and a method saved whole again with its cards or its account age changed (PUT
 * /payment-methods/{id} takes the whole form — a card method's every card).
 */
final class Methods
{
    /**
     * Every method, in checkout order.
     *
     * @return list<array<string, mixed>>
     * @throws ApiRefusal
     */
    public static function all(Admin $admin): array
    {
        return Json::rows($admin->api->get('/payment-methods'), 'methods');
    }

    /**
     * The method `$id`; null for none.
     *
     * @return array<string, mixed>|null
     * @throws ApiRefusal
     */
    public static function find(Admin $admin, int $id): ?array
    {
        foreach (self::all($admin) as $method) {
            if ((int) ($method['id'] ?? 0) === $id) {
                return $method;
            }
        }

        return null;
    }

    /**
     * The open method (PaymentCardsScreen's) and where card `$id` is among its cards; the place null when it is not one
     * of them.
     *
     * @param array<string, mixed>|null $method The method as just saved, when it was
     * @return array{0: array<string, mixed>|null, 1: int|null}
     * @throws ApiRefusal
     */
    public static function located(Admin $admin, int $id, ?array $method = null): array
    {
        $method ??= self::find($admin, (int) ($admin->state(PaymentCardsScreen::ID)['method'] ?? 0));
        foreach (array_values(array_filter((array) ($method['cards'] ?? []), is_array(...))) as $index => $card) {
            if ((int) ($card['id'] ?? 0) === $id) {
                return [$method, $index];
            }
        }

        return [$method, null];
    }

    /**
     * `$change` run with method `$method`'s cards locked first — the open method's (PaymentCardsScreen's) when none is
     * named —, as the panel's save locks them (PaymentMethods::update()), its reads after the lock: two admins' taps
     * handled at once — each chat's turn is its own, and the webhook takes updates side by side — read and save one after
     * the other, so neither sends the method's cards back over what the other just saved (a card the other added deleted,
     * one it deleted made again, a card's groups lost — shown to everyone). Every whole-cards save reads and saves inside
     * it. The panel's API is served in-process on this same connection (PanelBridge): its own transaction is a savepoint
     * of this one. A refusal rolls it back and propagates. Only the API is asked inside: a word to Telegram waits until
     * the lock is let go.
     *
     * @template T
     * @param \Closure(): T $change
     * @return T
     */
    public static function locked(Connection $db, Admin $admin, \Closure $change, ?int $method = null): mixed
    {
        $method ??= (int) ($admin->state(PaymentCardsScreen::ID)['method'] ?? 0);

        return $db->transaction(static function () use ($db, $method, $change): mixed {
            $db->table('payment_cards')->where('payment_method_id', $method)->orderBy('sort')->orderBy('id')->lockForUpdate()->pluck('id');

            return $change();
        });
    }

    /**
     * The gateway drivers installed, as the API describes them.
     *
     * @return list<array<string, mixed>>
     * @throws ApiRefusal
     */
    public static function drivers(Admin $admin): array
    {
        return Json::rows($admin->api->get('/payment-methods/drivers'), 'drivers');
    }

    /**
     * The gateway driver `$key` as the API describes it; null for one not installed.
     *
     * @return array<string, mixed>|null
     * @throws ApiRefusal
     */
    public static function driver(Admin $admin, string $key): ?array
    {
        foreach (self::drivers($admin) as $driver) {
            if (($driver['key'] ?? null) === $key) {
                return $driver;
            }
        }

        return null;
    }

    /**
     * A card method saved again as it is, its cards `$cards` (each as the API takes one): the label, switch and bounds
     * kept, the driver's fields as kept — the answer's method.
     *
     * @param array<string, mixed> $method
     * @param list<array<string, mixed>> $cards
     * @return array<string, mixed>
     * @throws ApiRefusal
     */
    public static function saveCards(Admin $admin, Encrypter $crypt, array $method, array $cards): array
    {
        $saved = self::saveWith($admin, $crypt, $method, ['cards' => $cards])['method'] ?? [];

        return is_array($saved) ? $saved : [];
    }

    /**
     * A method saved again as it is with `$changes` over it (its account age, a card method's cards): the label, switch
     * and bounds kept, the driver's fields as kept (a secret unsent: kept), a card method's cards as they are unless
     * `$changes` names them — the API's whole answer (`method`, and `webhook` for a gateway that registers one).
     *
     * @param array<string, mixed> $method
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     * @throws ApiRefusal
     */
    public static function saveWith(Admin $admin, Encrypter $crypt, array $method, array $changes): array
    {
        $driver = self::driver($admin, (string) ($method['driver'] ?? '')) ?? [];
        $form = new DescribedForm(Json::rows($driver, 'fields'), $crypt);
        $body = $form->payload($form->draft(Json::part($method, 'config')));
        if (($method['driver'] ?? null) === 'manual') {
            $body['cards'] = self::cards($method);
        }

        return $admin->api->put('/payment-methods/' . (int) ($method['id'] ?? 0), $changes + $body);
    }

    /**
     * A method's cards as the API takes them back: each kept by its id, in their order — their groups left out, so each
     * keeps its own (PaymentCardGroupsScreen alone sends a card's `group_ids`).
     *
     * @param array<string, mixed> $method
     * @return list<array<string, mixed>>
     */
    public static function cards(array $method): array
    {
        return array_values(array_map(static fn(array $card): array => [
            'id' => (int) ($card['id'] ?? 0),
            'number' => (string) ($card['number'] ?? ''),
            'holder' => (string) ($card['holder'] ?? ''),
            'bank' => (string) ($card['bank'] ?? ''),
            'enabled' => Json::on($card, 'enabled'),
            'daily_cap' => is_scalar($card['daily_cap'] ?? null) ? (string) (int) round((float) $card['daily_cap']) : '',
        ], array_filter((array) ($method['cards'] ?? []), is_array(...))));
    }
}
