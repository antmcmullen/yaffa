<?php

/*
|--------------------------------------------------------------------------
| Auditor (YAFFA vs Paperless NGX)
|--------------------------------------------------------------------------
|
| The auditor page compares a YAFFA user's records with the documents of one
| Paperless NGX storage path. Each user turns it on and sets their Paperless
| token and mappings on their own Auditor settings page (auditor_settings).
|
| Only server-wide settings live here. The Paperless URL is one server setting,
| not per user, so a user can never make the server call an arbitrary address.
|
*/

return [
    'paperless_url' => env('PAPERLESS_URL'),

    // Set to false only for a Paperless host whose certificate this server does not trust.
    'verify_ssl' => (bool) env('PAPERLESS_VERIFY_SSL', true),

    // Queue for the Paperless write-back jobs. A worker must listen to it, e.g.
    // php artisan queue:work --queue=auditor (other workers on "default" never take these jobs).
    'queue' => env('AUDITOR_QUEUE', 'auditor'),

    // How long fetched Paperless documents are reused before being fetched again.
    'cache_minutes' => 10,

    // Allowed gap (days) between a proof and its invoice, and between a spend and a suggested document.
    'date_tolerance_days' => 7,
];
