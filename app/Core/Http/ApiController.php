<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Database\PageRequest;
use App\Core\Database\Sorting;
use App\Core\Exceptions\ValidationException;
use App\Support\Input;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Base for JSON endpoints. An action is load → service → present; ErrorHandler answers refusals (DomainRuleException)
 * and missing rows (404) in the one error shape, so an action catches only what it phrases differently.
 */
abstract class ApiController
{
    /** What a panel shows as it is: pictures, and a sticker's video. */
    private const INLINE = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'video/webm'];

    protected function json(Response $response, mixed $data, int $status = 200): Response
    {
        return Json::respond($response, $data, $status);
    }

    protected function noContent(Response $response): Response
    {
        return $response->withStatus(204);
    }

    /**
     * A file answer (a receipt, a sticker) with its length and `$cache` (a Cache-Control value). A picture or a sticker's
     * video goes as itself; anything else — a document a customer sent, an SVG — as an `application/octet-stream`
     * attachment, so it is saved, never rendered on the panels' origin.
     */
    protected function bytes(Response $response, string $body, string $mime, string $cache, ?string $filename = null): Response
    {
        $inline = in_array(strtolower($mime), self::INLINE, true);

        $response->getBody()->write($body);
        $response = $response
            ->withHeader('Content-Type', $inline ? $mime : 'application/octet-stream')
            ->withHeader('Content-Length', (string) strlen($body))
            ->withHeader('Cache-Control', $cache);

        if ($inline && $filename === null) {
            return $response;
        }

        $disposition = $inline ? 'inline' : 'attachment';

        return $response->withHeader('Content-Disposition', $filename === null ? $disposition : FileResponder::disposition($filename, $disposition));
    }

    /**
     * The row the route's `{id}` names, with `$with` loaded. The BelongsToBot scope makes another shop's row as missing
     * as a deleted one: a 404.
     *
     * @template TModel of Model
     * @param class-string<TModel> $model
     * @param array<string, string> $args The route's arguments
     * @param list<string> $with
     * @return TModel
     * @throws ModelNotFoundException
     */
    protected function load(string $model, array $args, array $with = []): Model
    {
        return $model::query()->with($with)->findOrFail($this->routeId($args));
    }

    /**
     * The route argument `$name` as a row id; 0 (no row) for anything else.
     *
     * @param array<string, string> $args The route's arguments
     */
    protected function routeId(array $args, string $name = 'id'): int
    {
        return Input::integerOf($args[$name] ?? null) ?? 0;
    }

    /** A paged list's request — its page, search, filters and order — read off the query string. */
    protected function pageRequest(Request $request): PageRequest
    {
        return PageRequest::fromQuery($request->getQueryParams());
    }

    /** The file a multipart form uploaded under `$field`; null for none, or a JSON body. */
    protected function uploadedFile(Request $request, string $field = 'file'): ?UploadedFileInterface
    {
        $file = $request->getUploadedFiles()[$field] ?? null;

        return $file instanceof UploadedFileInterface ? $file : null;
    }

    /**
     * The picture a multipart form uploaded under `file`.
     *
     * @throws ValidationException 422 on `file`: none
     */
    protected function uploadedPicture(Request $request): UploadedFileInterface
    {
        return $this->uploadedFile($request) ?? throw ValidationException::on('file', 'تصویری انتخاب نشده است.');
    }

    /**
     * A switch the request sets under `$field` (Input::switch()): a 422 when it is not a boolean, or is missing without a
     * `$default` of its own.
     *
     * @throws ValidationException
     */
    protected function switch(Request $request, string $field, ?bool $default = null): bool
    {
        return Input::switch($this->input($request), $field, $default);
    }

    /** @return array<string, mixed> */
    protected function input(Request $request): array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : [];
    }

    /**
     * The `ids` list of a reorder request, as row ids — read as Input::integerOf() reads one: "2abc", a list or a
     * boolean is no row's id —, as many as one reorder takes (Sorting::MAX_IDS) at most.
     *
     * @return list<int>
     * @throws ValidationException when it is missing or empty, longer than a reorder takes (before any is read), or one
     *                             is not an id
     */
    protected function reorderIds(Request $request): array
    {
        $ids = $this->input($request)['ids'] ?? null;
        if (!is_array($ids) || $ids === []) {
            throw ValidationException::on('ids', 'لیست شناسه‌ها خالی است.');
        }
        Sorting::refuseTooMany($ids);

        $read = array_values(array_map(static fn(mixed $id): int => Input::integerOf($id) ?? 0, $ids));

        return in_array(0, $read, true) ? throw ValidationException::on('ids', 'یکی از شناسه‌ها درست نیست؛ صفحه را دوباره باز کنید.') : $read;
    }
}
