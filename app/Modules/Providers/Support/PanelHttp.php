<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

use App\Core\Http\AnswerCap;
use App\Core\Http\LinkLocalAddressException;
use App\Core\Http\Origin;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Support\Requirements;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * How a connector talks to its panel: the shop's outgoing HTTP client (the container's — a test swaps its transport)
 * with the one request shape every panel gets, the log a connector notes its sign-ins in, and the one reading of an
 * answer every connector shares (json(), unreadable()). Handed to each panel client as its connector builds it
 * (PanelDriver::connect()).
 */
final class PanelHttp
{
    /**
     * The most of a panel's answer the shop reads whatever the host's memory, bytes: far above any panel's listing (50,000
     * clients). A host with less memory reads less (most()).
     */
    public const ANSWER_MOST = 64 * 1024 * 1024;

    /**
     * The option of send() naming the customer's secrets a call carries in its path or query (a list of them: a link's
     * token, a subscription id): masked with the server's own in every failure of the call. Never sent to Guzzle.
     */
    public const CARRIES = 'carries';

    /** What is read however little memory is left, bytes: any one client's answer. */
    private const ANSWER_LEAST = 1024 * 1024;

    /** The memory an answer takes while it is read, in its own sizes: a list of small rows decodes to 8 to 10 times its text. */
    private const DECODED = 12;

    /** How much of an answer that is not the API is read for its readable start, bytes: past a page's styles and scripts. */
    private const PAGE_READ = 256 * 1024;

    /** How much of that start is kept, characters. */
    private const EXCERPT_MAX = 200;

    /** What a failure says in place of JSON that came cut short: none of it is quoted. */
    private const CUT_SHORT = 'an answer that is not whole JSON';

    public function __construct(
        private readonly ClientInterface $client,
        public readonly LoggerInterface $logger,
        /** The most of an answer read, bytes; null: what the memory left has room for (most()). */
        private readonly ?int $most = null,
    ) {}

    /** The most of an answer a PHP of `$limit` bytes (memory_limit; -1: none) with `$used` of them taken can read and decode. */
    public static function most(int $limit, int $used): int
    {
        return $limit < 0 ? self::ANSWER_MOST : max(self::ANSWER_LEAST, min(self::ANSWER_MOST, intdiv($limit - $used, self::DECODED)));
    }

    /**
     * One request to the panel at `$connection`: its address plus `$path`, its TLS rule, timeouts and proxy. The answer
     * comes back whatever its status (the connector reads it) and a redirect is never followed (the connector reports it:
     * a wrong address). An answer larger than the memory left has room for is never read (most(), AnswerCap).
     *
     * @param array<string, mixed> $options Guzzle request options (headers, body), and CARRIES
     * @throws ConnectionException on a transport failure, or an address no request can go to
     * @throws ResponseTooLargeException past the most read
     */
    public function send(PanelConnection $connection, string $method, string $path, array $options = []): ResponseInterface
    {
        $most = $this->most ?? self::most(Requirements::memoryLimit(), memory_get_usage());
        $stopped = false;
        PanelSecrets::asked($connection, $options, $options[self::CARRIES] ?? []);
        unset($options[self::CARRIES]);
        try {
            $response = $this->client->request($method, $connection->baseUrl . $path, $options + $connection->requestOptions() + [
                'http_errors' => false,
                'allow_redirects' => false,
            ] + AnswerCap::options($most, $stopped));
        } catch (LinkLocalAddressException) {
            throw new ConnectionException(ConnectionFailure::Address, '');
        } catch (GuzzleException $e) {
            throw $stopped ? new ResponseTooLargeException($most) : ConnectionException::fromTransport($e, proxied: $connection->proxy !== null);
        } catch (\InvalidArgumentException $e) {
            // An address the forms refuse today, kept by a row saved before: the client throws at it before it asks anything.
            throw Origin::of($connection->baseUrl) === null ? new ConnectionException(ConnectionFailure::Address, '') : $e;
        }
        if (AnswerCap::past($response, $most)) {
            throw new ResponseTooLargeException($most);
        }

        return $response;
    }

    /**
     * GET one of the panel's public subscription routes — `$path` under its address, without the API's credentials, as
     * a client app asks it with a link's token. Its JSON object, or null for any other answer: a token it did not sign or
     * revoked, a page, an error. Such an answer is no failure of the panel's API, and the path — which holds a customer's
     * token — goes into no message.
     *
     * @return array<string, mixed>|null
     * @throws ConnectionException when nothing answered
     * @throws ResponseTooLargeException past the most read
     */
    public function anonymous(PanelConnection $connection, string $path): ?array
    {
        $response = $this->send($connection, 'GET', $path, ['headers' => ['Accept' => 'application/json']]);
        $body = $response->getStatusCode() === 200 ? json_decode((string) $response->getBody(), true) : null;

        return is_array($body) && $body !== [] && !array_is_list($body) ? $body : null;
    }

    /**
     * Guzzle options with `$headers` added; a header the options set already gives way to these.
     *
     * @param array<string, mixed> $options
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public static function withHeaders(array $options, array $headers): array
    {
        $options['headers'] = $headers + (array) ($options['headers'] ?? []);

        return $options;
    }

    public static function isRedirect(ResponseInterface $response): bool
    {
        return $response->getStatusCode() >= 300 && $response->getStatusCode() < 400;
    }

    /**
     * The JSON object or list an answer of the panel's API is — a refusal's too, which the connector reads by its status
     * and words. An answer that was not understood is never "nothing there": a redirect, a page, JSON cut short and, to a
     * read, a success without a body or with a bare value (`true`) are failures. To a write (`$write`) such a success
     * is the write done with nothing to say of it: [].
     *
     * @param (\Closure(string): string)|null $hide Masks what of an answer no failure may quote (a secret the call carried)
     * @return array<mixed>
     * @throws UnexpectedResponseException
     */
    public static function json(ResponseInterface $response, bool $write, AnswerHints $hints, ?\Closure $hide = null): array
    {
        if (self::isRedirect($response)) {
            throw self::redirected($response, $hints, $hide);
        }
        $raw = trim((string) $response->getBody());
        $body = json_decode($raw, true);
        if (is_array($body)) {
            return $body;
        }
        if ($write && $response->getStatusCode() < 300 && ($raw === '' || json_validate($raw))) {
            return [];
        }

        throw self::unreadable($response, $write, $hints, $hide);
    }

    /**
     * An answer that is not what the API answers: something else's page (notTheApi()); or JSON, of which nothing is quoted
     * — its start may be a sign-in's token or clients' credentials —: of another shape, or cut short on its way. A write
     * (`$write`) answered so with a success may be done: a release of the panel may shape its answer anew.
     *
     * @param (\Closure(string): string)|null $hide
     */
    public static function unreadable(ResponseInterface $response, bool $write, AnswerHints $hints, ?\Closure $hide = null): UnexpectedResponseException
    {
        $status = $response->getStatusCode();
        $raw = trim((string) $response->getBody());
        if (!self::looksJson($raw)) {
            return self::notTheApi($response, $hints, $hide);
        }
        $failure = json_validate($raw)
            ? new UnexpectedResponseException($status, hint: $hints->of($status))
            : new UnexpectedResponseException($status, self::CUT_SHORT, hint: $hints->byStatus[$status] ?? '');

        return $write && $status < 300 ? $failure->afterWrite() : $failure;
    }

    /**
     * The rows of the list an answer holds under `$key` (listed()).
     *
     * @param array<mixed> $answer
     * @return list<array<string, mixed>>
     * @throws UnexpectedResponseException
     */
    public static function rows(array $answer, string $key): array
    {
        return Raw::objectsOf(self::listed($answer, $key));
    }

    /**
     * The words — a client's links — of the list an answer holds under `$key` (listed()).
     *
     * @param array<mixed> $answer
     * @return list<string>
     * @throws UnexpectedResponseException
     */
    public static function strings(array $answer, string $key): array
    {
        return Raw::stringsOf(self::listed($answer, $key));
    }

    /**
     * The list an answer holds under `$key`. One without it is no list — read as an empty one, it would say that every
     * client, inbound or config is gone —; null is the empty list of a panel written in Go.
     *
     * @param array<mixed> $answer
     * @return array<mixed>
     * @throws UnexpectedResponseException
     */
    private static function listed(array $answer, string $key): array
    {
        $list = array_key_exists($key, $answer) ? $answer[$key] ?? [] : null;

        return is_array($list) ? $list : throw new UnexpectedResponseException(200, "an answer without its list of {$key}");
    }

    /**
     * A redirect where the API should have answered (http to https, another address).
     *
     * @param (\Closure(string): string)|null $hide
     */
    public static function redirected(ResponseInterface $response, AnswerHints $hints, ?\Closure $hide = null): UnexpectedResponseException
    {
        $location = $response->getHeaderLine('Location');

        return new UnexpectedResponseException($response->getStatusCode(), location: $hide !== null ? $hide($location) : $location, hint: $hints->redirect);
    }

    /**
     * An answer that is not the panel's API — an unknown route, a web page, a proxy's error — with the readable start of
     * its body for the owner's diagnosis (excerpt()) and the connector's guess at why.
     *
     * @param (\Closure(string): string)|null $hide
     */
    public static function notTheApi(ResponseInterface $response, AnswerHints $hints, ?\Closure $hide = null): UnexpectedResponseException
    {
        $status = $response->getStatusCode();

        return new UnexpectedResponseException($status, self::excerpt((string) $response->getBody(), $hide), hint: $hints->of($status));
    }

    /**
     * The readable start of a page, on one line; '' for a body that may be the panel's own JSON (looksJson()). The panel's
     * secrets, and what `$hide` masks, are masked before it is cut: a cut through one would leave a part no mask finds.
     * So the word the first cut of a long page went through is left out.
     *
     * @param (\Closure(string): string)|null $hide
     */
    public static function excerpt(string $body, ?\Closure $hide = null): string
    {
        if (self::looksJson($body)) {
            return '';
        }
        $page = mb_strcut($body, 0, self::PAGE_READ);
        if (strlen($page) < strlen($body)) {
            $page = substr($page, 0, strlen($page) - strcspn(strrev($page), " \t\r\n<>"));
        }
        $page = PanelSecrets::hide($page);
        $page = strip_tags($hide !== null ? $hide($page) : $page);

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $page) ?? ''), 0, self::EXCERPT_MAX);
    }

    /**
     * Whether a body begins as JSON — an object, a list, or text, which a sign-in's token may be —, whole or cut short: the
     * panel's own, never quoted.
     */
    public static function looksJson(string $raw): bool
    {
        return preg_match('/^(?:\xEF\xBB\xBF)?\s*[{["]/', $raw) === 1;
    }
}
