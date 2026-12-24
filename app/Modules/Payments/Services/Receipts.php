<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Exceptions\ValidationException;
use App\Modules\Payments\Exceptions\ReceiptUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Telegram\Api\TelegramUnreachableException;
use App\Modules\Users\Enums\PictureFolder;
use App\Modules\Users\Services\CustomerPictures;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Receipt pictures, under the shop's one rule for customer pictures (CustomerPictures): one sent in the bot stays
 * Telegram's (`receipt_file_id`); one uploaded from the website is kept in the receipts folder (`receipt_path`) until
 * discarded — after losing its compare-and-swap, or when its order expired.
 */
final class Receipts
{
    /** What a refusal of a receipt's picture calls it. */
    private const WHAT = 'تصویر رسید';

    private const NO_FILE = 'تصویر رسید را بفرستید.';

    /**
     * What whoever reviews a payment is told when its receipt's picture was sent for another too (%s: that one's number,
     * Payment::samePicture()); the panels' dialog says the same (components/payments/review-modal.tsx).
     */
    public const SAME_PICTURE = 'همین تصویر رسید برای پرداخت %s هم فرستاده شده است؛ مطمئن شوید که برای هر دو جدا واریز شده است.';

    public function __construct(private readonly CustomerPictures $pictures) {}

    /**
     * Judges a receipt uploaded from the website (CustomerPictures::judge()): its bytes and the extension to keep it under.
     *
     * @return array{bytes: string, extension: string}
     * @throws ValidationException 422 on `file`
     */
    public function judge(?UploadedFileInterface $file): array
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            throw ValidationException::on('file', self::NO_FILE);
        }

        return $this->pictures->judge($file, self::WHAT);
    }

    /**
     * Keeps an uploaded receipt under a name the shop makes (bot, payment, random part — never the customer's file
     * name) and returns that name for `receipt_path`.
     *
     * @throws \RuntimeException when the uploads folder cannot be written
     */
    public function keep(Payment $payment, string $bytes, string $extension): string
    {
        return $this->pictures->keep(PictureFolder::Receipts, $payment->bot_id . '-' . $payment->id, $bytes, $extension);
    }

    /**
     * The fingerprint of an uploaded picture, kept as `receipt_digest`: the same bytes give the same one. A copy saved
     * again or cropped is another picture, and one sent in the bot is compared with the bot's alone (ofTelegram()).
     */
    public static function fingerprint(string $bytes): string
    {
        return hash('sha256', 'upload|' . $bytes);
    }

    /**
     * The fingerprint of a picture sent in the bot, by its Telegram file's `file_unique_id` — the same for a photo
     * forwarded or sent again from Telegram, whichever bot receives it —; null without one.
     */
    public static function ofTelegram(?string $uniqueId): ?string
    {
        return $uniqueId === null || $uniqueId === '' ? null : hash('sha256', 'telegram|' . $uniqueId);
    }

    /** Uploaded receipts nobody needs any more, by their names (CustomerPictures::discard()). */
    public function discard(string ...$names): void
    {
        $this->pictures->discard(PictureFolder::Receipts, ...$names);
    }

    /**
     * The receipt's bytes, their sniffed type and a file name to save them under.
     *
     * @return array{body: string, mime: string, name: string}
     * @throws ReceiptUnavailableException 404: none was sent, or its file is no more — Telegram no longer hands it over,
     *                                     an upload deleted
     * @throws TelegramUnreachableException 502: Telegram could not be asked — the receipt is still there
     */
    public function fetch(Payment $payment): array
    {
        $body = match (true) {
            $payment->receipt_path !== null => $this->pictures->read(PictureFolder::Receipts, $payment->receipt_path) ?? throw ReceiptUnavailableException::removed(),
            $payment->receipt_file_id !== null => $this->pictures->fromTelegram($payment->receipt_file_id) ?? throw ReceiptUnavailableException::gone(),
            default => throw ReceiptUnavailableException::none(),
        };

        return CustomerPictures::served($body, $payment->receipt_name, 'receipt-' . $payment->id);
    }
}
