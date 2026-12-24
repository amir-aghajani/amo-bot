<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Context;

/**
 * The management's window an admin's message was asked from («➕ پیام همگانی تازه», «✨ افزودن ایموجی تازه»), kept with the
 * step that awaits it: once the message is in, the window's «✖️ انصراف» becomes the way back to the management.
 */
final class AskingWindow
{
    private const WINDOW = 'asked_from';
    private const BACK = 'asked_back';

    /**
     * What the step keeps: the window's message, and its way back (a button's data).
     *
     * @return array<string, int|string>
     */
    public static function scratch(int $window, string $back): array
    {
        return [self::WINDOW => $window, self::BACK => $back];
    }

    /**
     * The message is in: `$words` (Telegram HTML) in the window with «⚙️ بازگشت به مدیریت», best effort — one too old to
     * edit stays as it was. Nothing for a step no window asked. Called while the step still holds its scratch.
     */
    public static function answered(Context $ctx, string $words): void
    {
        $window = $ctx->session->get(self::WINDOW);
        $back = $ctx->session->get(self::BACK);
        if (!is_int($window) || !is_string($back)) {
            return;
        }
        try {
            $ctx->api->editMessageText($ctx->chatId(), $window, $words, [
                'reply_markup' => ['inline_keyboard' => [[['text' => '⚙️ بازگشت به مدیریت', 'callback_data' => $back]]]],
            ]);
        } catch (TelegramApiException) {
            // The window is gone or past editing, or Telegram out of reach: what comes below it says it all.
        }
    }
}
