<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Exceptions\ValidationException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The `Idempotency-Key` header of a write a second identical request would do again: a key the caller makes per attempt (a
 * UUID), so the same request again is answered by what the key did, never done twice. A checkout, a wallet transfer and an
 * order support makes by hand need one (of(): `request_keys`, `wallet_transfers.request_key`); every other such write takes
 * one when it is sent (optional()) — kept on the line or the message it wrote (`request_key`), or in
 * Core\Database\KeyedRequests. 1 to 64 Latin letters, digits, `-` and `_`.
 */
final class IdempotencyKey
{
    public const HEADER = 'Idempotency-Key';

    public const MISSING = 'این درخواست باید هدر Idempotency-Key داشته باشد؛ برای هر بار انجام آن یک کلید تازه بسازید.';
    public const MALFORMED = 'Idempotency-Key باید 1 تا 64 کاراکتر از حروف و ارقام لاتین، «-» یا «_» باشد.';

    private const PATTERN = '/^[A-Za-z0-9_-]{1,64}\z/';

    /**
     * The request's key.
     *
     * @throws ValidationException 422 on `idempotency_key`: none sent, or not one
     */
    public static function of(ServerRequestInterface $request): string
    {
        if (!$request->hasHeader(self::HEADER)) {
            throw ValidationException::on('idempotency_key', self::MISSING);
        }
        $key = $request->getHeaderLine(self::HEADER);

        return preg_match(self::PATTERN, $key) === 1 ? $key : throw ValidationException::on('idempotency_key', self::MALFORMED);
    }

    /**
     * The request's key where the caller may send none (a client made before the change took one): null without the
     * header, the request then done each time it comes.
     *
     * @throws ValidationException 422 on `idempotency_key`: one sent that is not one
     */
    public static function optional(ServerRequestInterface $request): ?string
    {
        return $request->hasHeader(self::HEADER) ? self::of($request) : null;
    }
}
