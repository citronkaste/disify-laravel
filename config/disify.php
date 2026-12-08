<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API key
    |--------------------------------------------------------------------------
    |
    | Optional: core checks work anonymously. A key is sent as the X-Api-Key
    | header and only when it is set. Keep it in the environment, never in
    | source control or frontend code.
    |
    */

    'api_key' => env('DISIFY_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Timeout
    |--------------------------------------------------------------------------
    |
    | Seconds to wait for the API, for connecting and for the whole request.
    | The check runs while a form is validated, so keep it short.
    |
    */

    'timeout' => (float) env('DISIFY_TIMEOUT', 5),

    /*
    |--------------------------------------------------------------------------
    | When the check is unavailable
    |--------------------------------------------------------------------------
    |
    | What the rule does when Disify cannot give an answer: a timeout, a rate
    | limit or quota response, a service error, a rejected key or an unexpected
    | response.
    |
    |   pass  accept the address provisionally, so an outage never stops sign-ups
    |   fail  reject the address with a "try again later" message
    |
    | The failure is logged either way. Override it for one field with
    | 'disify:pass' or 'disify:fail', or (new Disify)->whenUnavailable('fail').
    |
    */

    'on_unavailable' => env('DISIFY_ON_UNAVAILABLE', 'pass'),

    /*
    |--------------------------------------------------------------------------
    | Addresses without mail DNS
    |--------------------------------------------------------------------------
    |
    | Reject an address when Disify found no usable mail DNS for its domain
    | (dns: false). An inconclusive lookup (the dns_indeterminate signal) never
    | rejects, because it does not prove the mail servers are missing.
    |
    */

    'reject_without_mail_dns' => (bool) env('DISIFY_REJECT_WITHOUT_MAIL_DNS', true),

];
