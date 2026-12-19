<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI', '/auth/facebook/callback'),
    ],

    // Cloudflare Turnstile on the registration form (docs/AH.md §10): on only when both keys are set (free account,
    // no DNS move); without them the form is as it was
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret' => env('TURNSTILE_SECRET'),
        'verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
    ],

    // Measurement, loaded in the browser only after the visitor agreed in the cookie bar (App\Support\Consent)
    'ga4' => ['id' => env('GA_MEASUREMENT_ID')],
    // the Google Ads tag (AW-…) for the remarketing audiences, and the label of its purchase conversion (AW-…/…)
    'google_ads' => ['tag' => env('GOOGLE_ADS_TAG_ID'), 'purchase' => env('GOOGLE_ADS_PURCHASE_LABEL')],
    // Sklik: the account's code of Seznam's event measurement (Sklik → Nástroje → SEM – Správa měření → Jak nasadit SEM)
    'sklik' => ['sem' => env('SKLIK_SEM_ID')],
    'meta' => [
        'pixel_id' => env('META_PIXEL_ID'),
        // Graph API: a System User token of the business, the Facebook page, the Instagram account, the ad account
        'token' => env('META_SYSTEM_TOKEN'),
        'page_id' => env('META_PAGE_ID'),
        'ig_id' => env('META_IG_ID'),
        'ad_account_id' => env('META_AD_ACCOUNT_ID'),
        // Conversions API (server to Meta), sent only for visitors who allowed marketing cookies
        'capi_token' => env('META_CAPI_TOKEN'),
        'capi_test_code' => env('META_CAPI_TEST_CODE'),
        'version' => 'v21.0',
    ],

    // Packeta (Zásilkovna): the API key also opens the pickup point picker in the browser, the password is server-side only
    // the shared mailbox (info@): Gmail API with the owner's OAuth token file (refresh token, scopes gmail.modify + gmail.send)
    'gmail' => [
        'token_path' => env('GMAIL_TOKEN_PATH', storage_path('app/private/gmail_token.json')),
        'client_id' => env('GMAIL_CLIENT_ID'),
        'client_secret' => env('GMAIL_CLIENT_SECRET'),
        'inbox' => env('GMAIL_INBOX_EMAIL', 'info@matplace.com'),
    ],

    // text messages (sms-sluzba.cz, App\Support\Sms): "your model is ready" to a phone. Without the login no page offers a phone
    'sms' => [
        'enabled' => (bool) env('SMS_ENABLED', true),
        'login' => env('SMS_LOGIN'),
        'password' => env('SMS_PASSWORD'),
        'endpoint' => env('SMS_ENDPOINT', 'https://smsgateapi.sms-sluzba.cz/apilite30/sms'),
        'timeout' => 8,
    ],

    'packeta' => [
        'api_key' => env('PACKETA_API_KEY'),
        'api_password' => env('PACKETA_API_PASS'),
        'eshop' => env('PACKETA_ESHOP'),
        'endpoint' => env('PACKETA_API_URL', 'https://www.zasilkovna.cz/api/rest'),
        // list of carriers (home delivery and partners' pickup points); {key} = the API key
        'carriers_url' => env('PACKETA_CARRIERS_URL', 'https://pickup-point.api.packeta.com/v5/{key}/carrier/json?lang=en'),
        'validate_url' => env('PACKETA_VALIDATE_URL', 'https://widget.packeta.com/v6/pps/api/widget/v1/validate'),
        'tracking_url' => 'https://tracking.packeta.com/{locale}/?id={barcode}',
        'timeout' => 20,
    ],

];
