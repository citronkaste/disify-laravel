<?php

declare(strict_types=1);

namespace Disify\Laravel\Tests;

use Disify\Laravel\Rules\Disify;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class RuleTest extends TestCase
{
    private const SAFE = ['format' => true, 'disposable' => false, 'dns' => true];

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function blocked(): iterable
    {
        yield 'invalid format' => [['format' => false]];
        yield 'disposable' => [['format' => true, 'disposable' => true, 'dns' => true]];
        yield 'disposable despite whitelist' => [['format' => true, 'disposable' => true, 'dns' => true, 'whitelist' => true]];
        yield 'blocked by the paid policy' => [['format' => true, 'disposable' => false, 'dns' => true, 'blocked' => true]];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function disposableWithMalformedField(): iterable
    {
        $disposable = ['format' => true, 'disposable' => true];
        yield 'blocked as a string' => [$disposable + ['blocked' => 'true']];
        yield 'dns as a string' => [$disposable + ['dns' => 'true']];
        yield 'dns null' => [$disposable + ['dns' => null]];
        yield 'signals as a string' => [$disposable + ['signals' => 'x']];
    }

    /** @return iterable<string, array{callable}> */
    public static function unavailable(): iterable
    {
        yield 'rate limit' => [fn () => 429];
        yield 'service unavailable' => [fn () => 503];
        yield 'invalid key' => [fn () => 401];
        yield 'timeout' => [fn () => throw new ConnectException('timed out', new Request('GET', 'https://example.test'))];
        yield 'invalid json' => [fn () => 'not json'];
        yield 'missing disposable' => [fn () => ['format' => true, 'dns' => true]];
        yield 'non-boolean disposable' => [fn () => ['format' => true, 'disposable' => 'no']];
        yield 'missing format' => [fn () => ['disposable' => false]];
        yield 'relay decision null' => [fn () => self::SAFE + ['blocked' => null]];
        yield 'blocked as a string' => [fn () => self::SAFE + ['blocked' => 'true']];
        yield 'blocked as an integer' => [fn () => self::SAFE + ['blocked' => 1]];
        yield 'dns as a string' => [fn () => ['format' => true, 'disposable' => false, 'dns' => 'false']];
        yield 'dns as an integer' => [fn () => ['format' => true, 'disposable' => false, 'dns' => 0]];
        yield 'dns null' => [fn () => ['format' => true, 'disposable' => false, 'dns' => null]];
        yield 'signals as a string' => [fn () => self::SAFE + ['signals' => 'dns_indeterminate']];
        yield 'signals null' => [fn () => self::SAFE + ['signals' => null]];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('blocked')]
    public function test_blocked_outcomes_fail_with_the_package_message_in_both_forms(array $body): void
    {
        $this->fakeApi(fn () => $body);

        foreach (['disify', [new Disify]] as $rules) {
            $validator = Validator::make(['email' => 'user@example.com'], ['email' => $rules]);

            $this->assertTrue($validator->fails());
            $this->assertSame(
                ['The email field must be a valid email address that is not disposable.'],
                $validator->errors()->get('email'),
            );
        }
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('disposableWithMalformedField')]
    public function test_a_disposable_verdict_is_rejected_under_both_policies_despite_a_malformed_field(array $body): void
    {
        $this->fakeApi(fn () => $body);

        foreach (['pass', 'fail'] as $policy) {
            $this->assertSame('disify::validation.disify', (new Disify)->whenUnavailable($policy)->failure('user@example.com'));
        }
    }

    public function test_a_quota_response_is_unavailable_not_a_verdict(): void
    {
        $this->app->instance('disify.handler', fn () => \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(
            429,
            ['Content-Type' => 'application/json'],
            '{"error":"Quota exceeded","reset_at":"2030-01-01T00:00:00Z"}',
        )));
        config(['disify.on_unavailable' => 'fail']);

        $validator = Validator::make(['email' => 'a@example.com'], ['email' => 'disify']);

        $this->assertTrue($validator->fails());
        $this->assertSame(['The email field could not be checked right now. Please try again later.'], $validator->errors()->get('email'));
    }

    public function test_allowed_outcome_passes_in_both_forms(): void
    {
        $this->fakeApi(fn () => self::SAFE + ['blocked' => false]);

        foreach (['disify', [new Disify]] as $rules) {
            $this->assertTrue(Validator::make(['email' => 'user@example.com'], ['email' => $rules])->passes());
        }
    }

    public function test_missing_mail_dns_fails_with_its_own_message(): void
    {
        $this->fakeApi(fn () => ['format' => true, 'disposable' => false, 'dns' => false]);

        foreach (['disify', [new Disify]] as $rules) {
            $validator = Validator::make(['email' => 'user@example.com'], ['email' => $rules]);

            $this->assertSame(['The email field must use a domain that can receive email.'], $validator->errors()->get('email'));
        }

        config(['disify.reject_without_mail_dns' => false]);
        $this->assertTrue(Validator::make(['email' => 'user@example.com'], ['email' => 'disify'])->passes());
    }

    public function test_inconclusive_dns_never_fails_on_dns_but_other_checks_still_apply(): void
    {
        $inconclusive = ['format' => true, 'disposable' => false, 'dns' => false, 'signals' => ['dns_indeterminate']];

        $this->fakeApi(fn () => $inconclusive);
        $this->assertTrue(Validator::make(['email' => 'user@example.com'], ['email' => 'disify'])->passes());

        $this->app->forgetInstance(\Disify\Disify::class);
        $this->fakeApi(fn () => ['disposable' => true] + $inconclusive);
        $this->assertTrue(Validator::make(['email' => 'user@example.com'], ['email' => 'disify'])->fails());
    }

    public function test_the_full_address_is_checked_and_plus_tags_survive(): void
    {
        $this->fakeApi(fn () => self::SAFE);

        Validator::make(['email' => 'user+tag@gmail.com'], ['email' => 'disify'])->passes();

        $this->assertCount(1, $this->requests);
        $this->assertSame('/api/email/user%2Btag%40gmail.com', $this->requests[0]['request']->getUri()->getPath());
    }

    public function test_the_key_is_sent_only_when_configured(): void
    {
        $this->fakeApi(fn () => self::SAFE);

        Validator::make(['email' => 'a@example.com'], ['email' => 'disify'])->passes();
        $this->assertFalse($this->requests[0]['request']->hasHeader('X-Api-Key'));

        config(['disify.api_key' => '']);
        $this->app->forgetInstance(\Disify\Disify::class);
        Validator::make(['email' => 'a@example.com'], ['email' => 'disify'])->passes();
        $this->assertFalse($this->requests[1]['request']->hasHeader('X-Api-Key'));

        config(['disify.api_key' => 'secret-key']);
        $this->app->forgetInstance(\Disify\Disify::class);
        Validator::make(['email' => 'a@example.com'], ['email' => 'disify'])->passes();
        $this->assertSame('secret-key', $this->requests[2]['request']->getHeaderLine('X-Api-Key'));
    }

    public function test_requests_use_the_configured_timeout_and_name_this_package_in_the_user_agent(): void
    {
        config(['disify.timeout' => 2.5]);
        $this->fakeApi(fn () => self::SAFE);

        Validator::make(['email' => 'a@example.com'], ['email' => 'disify'])->passes();

        $this->assertSame(2.5, $this->requests[0]['options']['timeout']);
        $this->assertSame(2.5, $this->requests[0]['options']['connect_timeout']);
        $this->assertFalse($this->requests[0]['options']['allow_redirects']);
        $this->assertMatchesRegularExpression('#^disify-php/\d+\.\d+\.\d+ disify-laravel/1\.0\.0$#', $this->requests[0]['request']->getHeaderLine('User-Agent'));
    }

    /** @param callable $answer */
    #[DataProvider('unavailable')]
    public function test_unavailable_passes_by_default_and_is_logged_without_the_address(callable $answer): void
    {
        $this->fakeApi($answer);
        Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context = []) => ! str_contains(json_encode($context), 'user@example.com'));

        $this->assertTrue(Validator::make(['email' => 'user@example.com'], ['email' => 'disify'])->passes());
    }

    /** @param callable $answer */
    #[DataProvider('unavailable')]
    public function test_unavailable_fails_with_a_distinct_message_when_configured_to_fail(callable $answer): void
    {
        $this->fakeApi($answer);
        config(['disify.on_unavailable' => 'fail']);

        foreach (['disify', [new Disify]] as $rules) {
            $validator = Validator::make(['email' => 'user@example.com'], ['email' => $rules]);

            $this->assertTrue($validator->fails());
            $this->assertSame(['The email field could not be checked right now. Please try again later.'], $validator->errors()->get('email'));
        }
    }

    public function test_a_transport_error_message_with_the_address_stays_out_of_the_log(): void
    {
        $this->fakeApi(fn (\Psr\Http\Message\RequestInterface $request) => throw new ConnectException('cURL error 28 for '.$request->getUri(), $request));
        $logged = [];
        Log::shouldReceive('warning')->once()->andReturnUsing(function (string $message, array $context = []) use (&$logged): void {
            $logged = [$message, $context];
        });

        $this->assertTrue(Validator::make(['email' => 'user@example.com'], ['email' => 'disify'])->passes());

        $this->assertNotSame([], $logged);
        $this->assertStringNotContainsString('user', json_encode($logged));
        $this->assertStringNotContainsString('example.com', json_encode($logged));
    }

    public function test_the_policy_can_be_overridden_per_field(): void
    {
        $this->fakeApi(fn () => 503);

        config(['disify.on_unavailable' => 'pass']);
        $this->assertTrue(Validator::make(['email' => 'a@example.com'], ['email' => 'disify:fail'])->fails());
        $this->assertTrue(Validator::make(['email' => 'a@example.com'], ['email' => [(new Disify)->whenUnavailable('fail')]])->fails());

        config(['disify.on_unavailable' => 'fail']);
        $this->assertTrue(Validator::make(['email' => 'a@example.com'], ['email' => 'disify:pass'])->passes());
        $this->assertTrue(Validator::make(['email' => 'a@example.com'], ['email' => [(new Disify)->whenUnavailable('pass')]])->passes());
    }

    public function test_an_unknown_policy_is_rejected_loudly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Disify)->whenUnavailable('maybe');
    }

    public function test_an_unknown_configured_policy_is_rejected_loudly(): void
    {
        $this->fakeApi(fn () => self::SAFE);
        config(['disify.on_unavailable' => 'maybe']);

        $this->expectException(InvalidArgumentException::class);
        Validator::make(['email' => 'a@example.com'], ['email' => 'disify'])->passes();
    }

    public function test_values_that_cannot_be_addresses_fail_without_a_request(): void
    {
        $this->fakeApi(fn () => self::SAFE);

        foreach ([['a@example.com'], str_repeat('a', 250).'@example.com', 12] as $value) {
            $this->assertTrue(Validator::make(['email' => $value], ['email' => [new Disify]])->fails());
        }
        $this->assertSame([], $this->requests);
    }

    public function test_each_item_of_a_list_is_checked_with_its_own_message(): void
    {
        $this->fakeApi(fn (\Psr\Http\Message\RequestInterface $request) => str_contains($request->getUri()->getPath(), 'mailinator')
            ? ['format' => true, 'disposable' => true, 'dns' => true]
            : self::SAFE);

        $validator = Validator::make(['emails' => ['a@example.com', 'b@mailinator.com']], ['emails.*' => 'disify']);

        $this->assertTrue($validator->fails());
        $this->assertSame(['emails.1'], array_keys($validator->errors()->messages()));
    }
}
