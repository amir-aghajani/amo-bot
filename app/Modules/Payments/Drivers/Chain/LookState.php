<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

/** Where a transaction stands on its network, as Network::find() read it. */
enum LookState
{
    /** The network knows no such transaction: a wrong id, another network's, or one not in a block yet. */
    case Unknown;
    /** In a block that may still be undone. */
    case Pending;
    /** In a block that is not undone any more, and done. */
    case Final;
    /** It failed: it moved nothing, whatever it says it was to move. */
    case Failed;
}
