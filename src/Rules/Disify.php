<?php

declare(strict_types=1);

namespace Disify\Laravel\Rules;

use Closure;
use Disify\Disify as Client;
use Disify\DisifyException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Rejects an email address that Disify reports as invalid, disposable or blocked.
 *
 * The full address is always checked, never only its domain, because plus-aliases
 * and mailboxes are judged per address. A result the rule cannot rely on counts as
 * "unavailable" and follows the `disify.on_unavailable` policy: never as a verdict.
 */
final class Disify implements ValidationRule
{
    public const PASS = 'pass';

    public const FAIL = 'fail';

    /** Longest address the rule sends; anything longer cannot be a valid address. */
    private const MAX_LENGTH = 254;

    private ?string $onUnavailable = null;

    public function __construct(private ?Client $client = null) {}

    /** Choose what happens when the check is unavailable: 'pass' or 'fail'. */
    public function whenUnavailable(string $policy): static
    {
        if (! in_array($policy, [self::PASS, self::FAIL], true)) {
            throw new InvalidArgumentException("The Disify unavailable policy must be 'pass' or 'fail', got '$policy'.");
        }

        $clone = clone $this;
        $clone->onUnavailable = $policy;

        return $clone;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $key = $this->failure($value);
        if ($key !== null) {
            $fail($key)->translate();
        }
    }

    /** The translation key of the failure message, or null when the value is accepted. */
    public function failure(mixed $value): ?string
    {
        $policy = $this->policy();

        if (! is_string($value) || $value === '' || strlen($value) > self::MAX_LENGTH) {
            return 'disify::validation.disify';
        }

        try {
            $result = $this->client()->email($value);
        } catch (DisifyException $e) {
            // The address stays out of the log: transport messages contain the request URL.
            Log::warning('The Disify check was unavailable.', ['status' => $e->status, 'exception' => $e::class]);

            return $this->unavailable($policy);
        }

        if (($result['format'] ?? null) === false) {
            return 'disify::validation.disify';
        }
        // A valid-format response without a boolean verdict is an error, not a safe address.
        if (($result['format'] ?? null) !== true || ! is_bool($result['disposable'] ?? null)) {
            Log::warning('The Disify check returned an unexpected response.');

            return $this->unavailable($policy);
        }
        // A disposable verdict stands whatever else the response holds.
        if ($result['disposable']) {
            return 'disify::validation.disify';
        }
        // A decision field of the wrong type is a malformed response, not a safe address.
        if ((array_key_exists('blocked', $result) && ! is_bool($result['blocked']) && $result['blocked'] !== null)
            || (array_key_exists('dns', $result) && ! is_bool($result['dns']))
            || (array_key_exists('signals', $result) && ! is_array($result['signals']))) {
            Log::warning('The Disify check returned a malformed decision field.');

            return $this->unavailable($policy);
        }
        if (($result['blocked'] ?? null) === true) {
            return 'disify::validation.disify';
        }
        // Without dns_indeterminate, dns:false means no usable mail DNS was found.
        if (($result['dns'] ?? null) === false
            && ! in_array('dns_indeterminate', $result['signals'] ?? [], true)
            && config('disify.reject_without_mail_dns', true)) {
            return 'disify::validation.no_mail_dns';
        }
        // A present but null `blocked` means the relay decision is not available.
        if (array_key_exists('blocked', $result) && $result['blocked'] === null) {
            Log::warning('The Disify check returned no relay decision.');

            return $this->unavailable($policy);
        }

        return null;
    }

    private function unavailable(string $policy): ?string
    {
        return $policy === self::FAIL ? 'disify::validation.unavailable' : null;
    }

    private function policy(): string
    {
        if ($this->onUnavailable !== null) {
            return $this->onUnavailable;
        }

        $policy = config('disify.on_unavailable', self::PASS);
        if (! in_array($policy, [self::PASS, self::FAIL], true)) {
            throw new InvalidArgumentException("The disify.on_unavailable setting must be 'pass' or 'fail'.");
        }

        return $policy;
    }

    private function client(): Client
    {
        return $this->client ??= app(Client::class);
    }
}
