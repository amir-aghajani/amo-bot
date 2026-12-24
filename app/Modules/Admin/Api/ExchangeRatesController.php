<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Http\ApiController;
use App\Core\Http\LongRunning;
use App\Modules\Admin\Services\RatesScreen;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * «نرخ ارز», the owner's, in the main shop: the rates and how they are made, saved a part at a time; read again now, a
 * source tried, a rate held or waiting accepted.
 */
final class ExchangeRatesController extends ApiController
{
    /** Seconds a request that asks the sources is given: each source's own limit, one after another, and the answer. */
    private const TIME_LIMIT = 90;

    public function __construct(
        private readonly RatesScreen $screen,
    ) {}

    /** GET /rates */
    public function show(Request $request, Response $response): Response
    {
        return $this->json($response, ['rates' => $this->screen->present()]);
    }

    /** PATCH /rates/settings — any part of them, once a reading at it is done */
    public function update(Request $request, Response $response): Response
    {
        LongRunning::keepGoing(self::TIME_LIMIT);
        $this->screen->save($this->input($request));

        return $this->show($request, $response);
    }

    /** POST /rates/refresh — «دریافت دوباره» */
    public function refresh(Request $request, Response $response): Response
    {
        LongRunning::keepGoing(self::TIME_LIMIT);
        $this->screen->refresh();

        return $this->show($request, $response);
    }

    /** POST /rates/test — «تست»: one source asked now, nothing kept */
    public function test(Request $request, Response $response): Response
    {
        LongRunning::keepGoing(self::TIME_LIMIT);

        return $this->json($response, ['test' => $this->screen->test($this->input($request))]);
    }

    /** POST /rates/accept — «پذیرفتن» */
    public function accept(Request $request, Response $response): Response
    {
        $this->screen->accept($this->input($request));

        return $this->show($request, $response);
    }
}
