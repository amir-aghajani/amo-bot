<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;

/**
 * A payment driver of the tests alone, for a method paid straight on a blockchain (PaysOnChain puts it under the shop):
 * what its transfer carries and what its network says is each test's to set.
 */
final class ChainDriver implements GatewayDriver
{
    public ?string $memo = null;
    public ?string $uri = null;

    /** Its network cannot be read: no payment opens. */
    public bool $isOut = false;

    /** @var (\Closure(Payment): OnlineVerdict)|null What check() answers; null: nothing came, waiting while the page is open */
    public ?\Closure $verdict = null;

    /** @var list<list<string>> The hashes each check() asked with */
    public array $asked = [];

    /** @var (\Closure(): list<int>)|null The payments arrived() says money came for; null: none */
    public ?\Closure $arrived = null;

    /** @var (\Closure(Payment): list<SeenTransfer>)|null What cameFor() answers of a payment; null: nothing came */
    public ?\Closure $came = null;

    /** How many times money that came late was looked for: arrived()'s calls. */
    public int $looked = 0;

    public function key(): string
    {
        return ChainGateway::key();
    }

    public function describe(): Descriptor
    {
        return new Descriptor(key: $this->key(), label: 'Chain', description: '', form: new Form($this->key(), []), traits: [self::KIND => GatewayKind::Online->value, self::BUILTIN => false]);
    }

    public function summary(array $settings): ?string
    {
        return null;
    }

    public function currency(array $settings): Currency
    {
        return Currency::USDT;
    }

    public function gateway(array $settings): GatewayInterface
    {
        return new ChainGateway($this);
    }
}
