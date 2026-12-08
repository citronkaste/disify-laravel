<?php

declare(strict_types=1);

namespace Disify\Laravel\Tests;

use Disify\Laravel\DisifyServiceProvider;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Orchestra\Testbench\TestCase as Orchestra;
use Psr\Http\Message\RequestInterface;

abstract class TestCase extends Orchestra
{
    /** @var list<array{request: RequestInterface, options: array<string, mixed>}> */
    protected array $requests = [];

    protected function getPackageProviders($app): array
    {
        return [DisifyServiceProvider::class];
    }

    /**
     * Replace the HTTP layer: every request is recorded and answered by $respond,
     * which returns a body array (HTTP 200), a status code, or throws.
     */
    protected function fakeApi(callable $respond): void
    {
        $this->app->instance('disify.handler', function (RequestInterface $request, array $options) use ($respond) {
            $this->requests[] = ['request' => $request, 'options' => $options];
            $answer = $respond($request);

            return Create::promiseFor(is_int($answer)
                ? new Response($answer, ['Content-Type' => 'application/json'], '{"error":"Failed"}')
                : new Response(200, ['Content-Type' => 'application/json'], is_string($answer) ? $answer : json_encode($answer)));
        });
    }
}
