<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\DTO\KeptClient;
use App\Modules\Subscriptions\Models\TestAccount;

/**
 * The client a sale or a free test is about to make on a panel, written down before the panel is asked and gone once its
 * service is recorded or the panel certainly has no such client: a process that dies in between leaves its name behind.
 * A sale's is on its order (`orders.sending`), for the order's next try to find it by
 * (ProvisioningService::provision()); a test's has no next try and is kept beside the gifts (KeptGifts::keepTest()), for
 * the clean-up to take it off its panel.
 */
final class KeptClients
{
    public function __construct(private readonly KeptGifts $gifts) {}

    /** The client the order's last try may have left on a panel; null for none. */
    public function of(Order|TestAccount $for): ?KeptClient
    {
        $kept = $for instanceof Order ? $for->sending['client'] ?? null : $this->gifts->test($for->id)?->values;

        return is_array($kept) ? KeptClient::of($kept) : null;
    }

    /**
     * What a sale's order keeps of `$client`, in place of the one before it (a name its panel refused): written by its
     * delivery (ProvisioningService::markDelivery()), while the order is still its own.
     *
     * @return array{client: array<string, mixed>}
     */
    public static function sending(KeptClient $client): array
    {
        return ['client' => $client->toArray()];
    }

    /** Write down a test's `$client`, in place of the one before it. */
    public function keepTest(TestAccount $test, KeptClient $client): void
    {
        $this->gifts->keepTest($test, $client->toArray());
    }

    /** The panel has no such client. On an order, written with its failure (OrderService::failed()) or its next name. */
    public function forget(Order|TestAccount $for): void
    {
        if ($for instanceof TestAccount) {
            $this->gifts->forget($this->gifts->test($for->id));

            return;
        }
        $for->forceFill(['sending' => null]);
    }

    /** The owner was told that the client may be there. On an order, written with its failure, as forget()'s. */
    public function said(Order|TestAccount $for): void
    {
        $client = $this->of($for);
        if ($client === null || $client->said) {
            return;
        }
        if ($for instanceof Order) {
            $for->forceFill(['sending' => ['client' => $client->toArray(said: true)]]);

            return;
        }
        $test = $this->gifts->test($for->id);
        if ($test !== null) {
            $this->gifts->note($test, ['said' => true]);
        }
    }
}
