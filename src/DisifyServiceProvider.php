<?php

declare(strict_types=1);

namespace Disify\Laravel;

use Disify\Disify as Client;
use Disify\Laravel\Rules\Disify as DisifyRule;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

class DisifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/disify.php', 'disify');

        $this->app->singleton(Client::class, function ($app): Client {
            $key = $app['config']->get('disify.api_key');
            $timeout = (float) $app['config']->get('disify.timeout', 5);

            // The SDK fixes its own timeout, so the handler applies the configured one,
            // and adds this package to the SDK's User-Agent. 'disify.handler' lets tests
            // or a proxy replace the transport.
            $stack = HandlerStack::create($app->bound('disify.handler') ? $app->make('disify.handler') : null);
            $stack->push(Middleware::mapRequest(fn (RequestInterface $request): RequestInterface => $request
                ->withHeader('User-Agent', trim($request->getHeaderLine('User-Agent').' disify-laravel/'.Package::VERSION))));
            $stack->push(fn (callable $handler): callable => fn (RequestInterface $request, array $options) => $handler(
                $request,
                ['timeout' => $timeout, 'connect_timeout' => $timeout] + $options,
            ));

            return new Client(is_string($key) && $key !== '' ? $key : null, handler: $stack);
        });
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'disify');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/disify.php' => config_path('disify.php')], 'disify-config');
            $this->publishes([__DIR__.'/../resources/lang' => $this->app->langPath('vendor/disify')], 'disify-lang');
        }

        $this->callAfterResolving('validator', function (Factory $factory): void {
            // $validator is the Illuminate\Validation\Validator running the rule.
            $factory->extend('disify', function (string $attribute, mixed $value, array $parameters, $validator): bool {
                $rule = $this->app->make(DisifyRule::class);
                if ($parameters !== []) {
                    $rule = $rule->whenUnavailable($parameters[0]);
                }

                $key = $rule->failure($value);
                if ($key === null) {
                    return true;
                }
                // Fallback messages rank below the app's inline and translated messages,
                // and the failure message is built straight after this callback returns.
                $validator->setFallbackMessages(array_merge($validator->fallbackMessages, ['disify' => __($key)]));

                return false;
            });
        });
    }
}
