<?php

declare(strict_types=1);

namespace Disify\Laravel\Tests;

use Disify\Disify as Client;
use Disify\Laravel\DisifyServiceProvider;
use Disify\Laravel\Package;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;

final class ServiceProviderTest extends TestCase
{
    public function test_config_defaults_ask_for_no_key_and_pass_when_unavailable(): void
    {
        $this->assertNull(config('disify.api_key'));
        $this->assertSame(5.0, config('disify.timeout'));
        $this->assertSame('pass', config('disify.on_unavailable'));
        $this->assertTrue(config('disify.reject_without_mail_dns'));
    }

    public function test_the_client_is_shared(): void
    {
        $this->assertInstanceOf(Client::class, $this->app->make(Client::class));
        $this->assertSame($this->app->make(Client::class), $this->app->make(Client::class));
    }

    public function test_config_and_translations_are_publishable(): void
    {
        $paths = DisifyServiceProvider::pathsToPublish(DisifyServiceProvider::class);

        $this->assertContains(config_path('disify.php'), $paths);
        $this->assertContains($this->app->langPath('vendor/disify'), $paths);
        $this->assertSame('The :attribute field must be a valid email address that is not disposable.', trans('disify::validation.disify'));
    }

    public function test_composer_registers_the_provider_for_discovery(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__.'/../composer.json'), true);

        $this->assertSame([DisifyServiceProvider::class], $composer['extra']['laravel']['providers']);
    }

    public function test_version_is_a_release_version(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', Package::VERSION);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function packageMessages(): iterable
    {
        yield 'disposable' => [['format' => true, 'disposable' => true, 'dns' => true], 'The email field must be a valid email address that is not disposable.'];
        yield 'no mail dns' => [['format' => true, 'disposable' => false, 'dns' => false], 'The email field must use a domain that can receive email.'];
        yield 'unavailable' => [['format' => true, 'dns' => true], 'The email field could not be checked right now. Please try again later.'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('packageMessages')]
    public function test_the_package_message_is_used_when_the_app_supplies_none(array $body, string $message): void
    {
        $this->fakeApi(fn () => $body);
        config(['disify.on_unavailable' => 'fail']);

        $validator = Validator::make(['email' => 'user@example.com'], ['email' => 'disify']);

        $this->assertSame([$message], $validator->errors()->get('email'));
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('packageMessages')]
    public function test_an_app_message_for_the_attribute_wins(array $body, string $packageMessage): void
    {
        $this->fakeApi(fn () => $body);
        config(['disify.on_unavailable' => 'fail']);

        $validator = Validator::make(['email' => 'user@example.com'], ['email' => 'disify'], ['email.disify' => 'Mine']);

        $this->assertSame(['Mine'], $validator->errors()->get('email'));
        $this->assertNotSame($packageMessage, 'Mine');
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('packageMessages')]
    public function test_an_app_translation_for_the_attribute_wins(array $body, string $packageMessage): void
    {
        $this->fakeApi(fn () => $body);
        config(['disify.on_unavailable' => 'fail']);
        app('translator')->addLines(['validation.custom.email.disify' => 'Translated'], 'en');

        $validator = Validator::make(['email' => 'user@example.com'], ['email' => 'disify']);

        $this->assertSame(['Translated'], $validator->errors()->get('email'));
        $this->assertNotSame($packageMessage, 'Translated');
    }

    public function test_an_attribute_level_inline_message_wins(): void
    {
        $this->fakeApi(fn () => ['format' => true, 'disposable' => true, 'dns' => true]);

        $validator = Validator::make(['email' => 'user@example.com'], ['email' => 'disify'], ['email' => ['disify' => 'Mine']]);

        $this->assertSame(['Mine'], $validator->errors()->get('email'));
    }

    public function test_a_wildcard_translation_for_a_list_item_wins(): void
    {
        $this->fakeApi(fn () => ['format' => true, 'disposable' => true, 'dns' => true]);
        app('translator')->addLines(['validation.custom.emails.*.disify' => 'Wild'], 'en');

        $validator = Validator::make(['emails' => ['a@example.com']], ['emails.*' => 'disify']);

        $this->assertSame(['Wild'], $validator->errors()->get('emails.0'));
    }

    public function test_an_app_message_equal_to_the_package_text_stays_for_a_dns_failure(): void
    {
        $this->fakeApi(fn () => ['format' => true, 'disposable' => false, 'dns' => false]);
        $same = trans('disify::validation.disify');

        $validator = Validator::make(['email' => 'user@example.com'], ['email' => 'disify'], ['email.disify' => $same]);

        $this->assertSame(['The email field must be a valid email address that is not disposable.'], $validator->errors()->get('email'));
    }

    public function test_an_app_message_for_a_list_item_pattern_wins(): void
    {
        $this->fakeApi(fn () => ['format' => true, 'disposable' => true, 'dns' => true]);

        $validator = Validator::make(['emails' => ['a@example.com']], ['emails.*' => 'disify'], ['emails.*.disify' => 'Item mine']);

        $this->assertSame(['Item mine'], $validator->errors()->get('emails.0'));
    }

    public function test_the_package_message_follows_the_result_when_a_validator_runs_twice(): void
    {
        $answer = ['format' => true, 'disposable' => true, 'dns' => true];
        $this->fakeApi(function () use (&$answer) {
            return $answer;
        });
        $validator = Validator::make(['email' => 'user@example.com'], ['email' => 'disify']);
        $this->assertTrue($validator->fails());

        $answer = ['format' => true, 'disposable' => false, 'dns' => false];
        $this->assertTrue($validator->fails());
        $this->assertSame(['The email field must use a domain that can receive email.'], $validator->errors()->get('email'));
    }
}
