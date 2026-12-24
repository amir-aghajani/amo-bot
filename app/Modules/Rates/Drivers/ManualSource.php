<?php

declare(strict_types=1);

namespace App\Modules\Rates\Drivers;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Modules\Rates\Contracts\RateSource;

/**
 * «نرخ دستی»: the owner's own number for a currency (its `manual_rate` in RateSettings), used as it is — no markup, no
 * spike guard, no first-rate rule (the owner set it), never too old (its age is shown). A currency's only source when
 * chosen: it reads nothing from anywhere, so it has no symbols and no quotes.
 */
final class ManualSource implements RateSource
{
    public const KEY = 'manual';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'نرخ دستی',
            description: 'نرخی که خودتان وارد می‌کنید و همان‌طور که هست به کار می‌رود: افزایش یا کاهش درصدی، حد جهش و تایید اولین نرخ درباره‌اش نیست و تا خودتان عوضش نکنید، قدیمی حساب نمی‌شود.',
            form: new Form(self::KEY, []),
            notes: ['همراه منبع دیگری انتخاب نمی‌شود.'],
            traits: ['sides' => [], 'manual' => true],
        );
    }

    public function symbols(): array
    {
        return [];
    }

    public function quotes(array $values, array $symbols): array
    {
        return [];
    }
}
