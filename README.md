# disify/laravel

Laravel validation rule for the [Disify API](https://disify.com/?utm_source=sdk-laravel&utm_medium=referral): reject disposable email addresses at sign-up. PHP 8.2 or later, Laravel 12 or 13. Uses [`disify/disify-php`](https://packagist.org/packages/disify/disify-php). Full documentation: <https://docs.disify.com/guide/sdk-laravel.html>.

```bash
composer require disify/laravel
```

```php
use Disify\Laravel\Rules\Disify;

$request->validate([
    'email' => ['bail', 'required', 'email', 'disify'],          // or: new Disify
]);
```

Optional settings in `.env` (publish the file with `php artisan vendor:publish --tag=disify-config`):

```
DISIFY_API_KEY=       # optional; core checks work anonymously
DISIFY_TIMEOUT=5      # seconds
DISIFY_ON_UNAVAILABLE=pass   # or fail: what to do when Disify cannot answer
DISIFY_REJECT_WITHOUT_MAIL_DNS=true   # reject domains with no usable mail DNS
```

Use `disify:fail` or `(new Disify)->whenUnavailable('fail')` to choose per field. An unavailable check is logged and follows that policy; it is never reported as a successful validation.

## Tests

From the repository, `scripts/test-sdks.sh laravel` runs the tests in pinned containers. Nothing needs installing on the host.

## License

MIT
