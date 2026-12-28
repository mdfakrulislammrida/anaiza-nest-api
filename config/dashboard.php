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

    // Google Search Console: the property exactly as it is called there, and the OAuth client the "Connect Search Console" button uses. What Google gives for the
    // sign-in itself is not here: it is kept encrypted in the database.
    'search_property' => env('GSC_SITE_URL'),
    'search_client_id' => env('GSC_OAUTH_CLIENT_ID'),
    'search_client_secret' => env('GSC_OAUTH_CLIENT_SECRET'),

    // PageSpeed Insights: a Google API key for that API only, and (optional) which pages to test, with a comma between them; at most four.
    'pagespeed_key' => env('PAGESPEED_API_KEY'),
    'pagespeed_urls' => env('PAGESPEED_URLS'),

    // Meta Ads: a system user's token with ads_read and nothing else, the ad account ("act_..."), and how many taka one unit of the account's currency is.
    'meta_token' => env('META_ADS_ACCESS_TOKEN'),
    'meta_account' => env('META_AD_ACCOUNT_ID'),
    'meta_rate' => (float) env('META_ADS_BDT_RATE', 0),
];
