<?php

return [

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    // SumUp import: the time zone that splits SumUp sales into days (and so their dates and daily fees)
    'sumup' => [
        'timezone' => env('SUMUP_TIMEZONE', 'Europe/London'),
    ],

];
