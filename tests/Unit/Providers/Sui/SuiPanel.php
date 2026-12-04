<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Sui;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\FakePanel;

/**
 * The fake panel of the S-UI tests, with the one thing its queue cannot know ahead: the S-UI name a save sent — a fresh
 * secret tail each time. In an answer that comes after such a save, the name NEW stands for the last name sent.
 */
final class SuiPanel
{
    public const NEW = '@NEW';

    /** The S-UI name the last save sent. */
    public ?string $sent = null;

    public function __construct(public readonly FakePanel $panel) {}

    /** A Guzzle client whose every request lands here. */
    public function client(): ClientInterface
    {
        return new Client(['handler' => HandlerStack::create($this)]);
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        parse_str((string) $request->getBody(), $form);
        $data = is_string($form['data'] ?? null) ? json_decode($form['data'], true) : null;
        if (is_array($data) && is_string($data['name'] ?? null)) {
            $this->sent = $data['name'];
        }

        return ($this->panel)($request, $options)->then(fn(ResponseInterface $response): ResponseInterface => $this->sent === null
            ? $response
            : $response->withBody(Utils::streamFor(str_replace('"' . self::NEW . '"', (string) json_encode($this->sent), (string) $response->getBody()))));
    }
}
