<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;

/**
 * /terms: the shop's terms, in its own words. Telegram asks a bot that sells for Stars to answer it, and the invoice of
 * such a payment names it (Payments\Drivers\Stars\StarsGateway); it is answered whatever the shop is paid with.
 */
final class TermsHandler implements Handler
{
    public const COMMAND = 'terms';

    public function __construct(private readonly BotTexts $texts) {}

    public function handle(Context $ctx): void
    {
        $ctx->reply($this->texts->message(BotText::Terms));
    }
}
