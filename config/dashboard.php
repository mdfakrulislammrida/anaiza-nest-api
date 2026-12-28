<?php

/*
|--------------------------------------------------------------------------
| The website dashboard (Admin > Dashboard)
|--------------------------------------------------------------------------
|
| Every key is optional: a part without its key says "Not connected yet". All of them only read. docs/dashboard.md says where each one comes from, and
| `php artisan dashboard:check` tries them without showing them.
*/

return [
    // What one returned parcel costs the shop, in taka (delivery out and back). Used for "Money lost on returns".
    'return_cost' => max(0, (int) env('DASHBOARD_RETURN_COST', 100)),

    // The full path of the Google service account's key file (JSON). Keep it outside the website folder and the project folder.
    'google_key_file' => env('GOOGLE_DASHBOARD_KEY_FILE'),

    // The numbers of the Google Analytics property, not the "G-..." id.
    'ga4_property' => env('GA4_PROPERTY_ID'),

    // Microsoft Clarity > Settings > Data Export > Generate new API token.
    'clarity_token' => env('CLARITY_API_TOKEN'),
];
