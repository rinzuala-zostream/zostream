<?php

return [

    'chat' => [
        // Keep RTDB unread listeners dark until emulator/security verification and
        // staged client rollout are complete. Clients must also negotiate rtdb-2.
        'realtime_unread_enabled' => (bool) env('CHAT_REALTIME_UNREAD_ENABLED', false),
        // Dual publication is opt-in. Legacy fanout retirement is separately
        // gated and must only be enabled after the deployment is upgraded.
        'shared_room_events_enabled' => (bool) env('CHAT_SHARED_ROOM_EVENTS_ENABLED', false),
        'shared_room_events_only' => (bool) env('CHAT_SHARED_ROOM_EVENTS_ONLY', false),
        'shared_room_events_compatibility_verified' => (bool) env('CHAT_SHARED_ROOM_EVENTS_COMPATIBILITY_VERIFIED', false),
        'shared_room_events_publication_safe' => (bool) env('CHAT_SHARED_ROOM_EVENTS_PUBLICATION_SAFE', false),
        'publication_capabilities_enabled' => (bool) env('CHAT_PUBLICATION_CAPABILITIES_ENABLED', false),
        'restricted_publication_enabled' => (bool) env('CHAT_RESTRICTED_PUBLICATION_ENABLED', false),
        'publication_capability_ttl_seconds' => (int) env('CHAT_PUBLICATION_CAPABILITY_TTL_SECONDS', 60),
        // Shortened only by disposable concurrency harnesses. Production
        // defaults preserve the established room lock lease and wait window.
        'room_lock_ttl_seconds' => (int) env('CHAT_ROOM_LOCK_TTL_SECONDS', 120),
        'room_lock_wait_seconds' => (int) env('CHAT_ROOM_LOCK_WAIT_SECONDS', 10),
    ],

    'apple_server' => [
        'issuer_id' => env('APPLE_SERVER_ISSUER_ID'),
        'key_id' => env('APPLE_SERVER_KEY_ID'),
        'private_key' => env('APPLE_SERVER_PRIVATE_KEY'),
        'bundle_id' => env('APPLE_SERVER_BUNDLE_ID'),
        'environment' => env('APPLE_SERVER_ENVIRONMENT', 'Production'),
        'products' => json_decode(env('APPLE_SERVER_PLAN_PRODUCTS', '{}'), true) ?: [],
    ],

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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'admin_qr' => [
        'allowed_uids' => array_values(array_filter(array_map(
            'trim',
            explode(',', env('ADMIN_QR_ALLOWED_UIDS', ''))
        ))),
    ],

    'app_links' => [
        'ios_app_ids' => array_filter(explode(',', env('IOS_APP_IDS', '5N48USNJ2K.com.buannel.pvt.ltd.zostream.Zo-Stream'))),
        'android_fingerprints' => array_filter(explode(',', env('ANDROID_SHA256_FINGERPRINTS', ''))),
    ],

    'isp_bandwidth_invoice' => [
        // Same approved five-parameter document template as the WiFi invoice.
        'template' => env('WHATSAPP_BANDWIDTH_INVOICE_TEMPLATE', 'zostream_wifi_invoice_v3'),
        'language' => env('WHATSAPP_BANDWIDTH_INVOICE_LANGUAGE', 'en'),
    ],

    'admin_whatsapp' => [
        'allowed_numbers' => array_values(array_filter(array_map(
            static fn ($number) => preg_replace('/\D+/', '', trim($number)),
            explode(',', env('ADMIN_WHATSAPP_ALLOWED_NUMBERS', ''))
        ))),
    ],

    'nexframe_dashboard' => [
        'email' => env('NEXFRAME_DASHBOARD_EMAIL'),
        'password_hash' => env('NEXFRAME_DASHBOARD_PASSWORD_HASH'),
        'partnership_started_at' => env('NEXFRAME_PARTNERSHIP_STARTED_AT'),
        'business_cache_store' => env('NEXFRAME_BUSINESS_CACHE_STORE', 'file'),
        'instagram' => [
            'access_token' => env('NEXFRAME_INSTAGRAM_ACCESS_TOKEN'),
            'account_id' => env('NEXFRAME_INSTAGRAM_ACCOUNT_ID', 'me'),
            'base_url' => env('NEXFRAME_INSTAGRAM_GRAPH_URL', 'https://graph.instagram.com'),
        ],
        'facebook' => [
            'access_token' => env('NEXFRAME_FACEBOOK_PAGE_ACCESS_TOKEN'),
            'page_id' => env('NEXFRAME_FACEBOOK_PAGE_ID'),
            'api_version' => env('NEXFRAME_META_API_VERSION'),
            'base_url' => env('NEXFRAME_FACEBOOK_GRAPH_URL', 'https://graph.facebook.com'),
        ],
        'play_store' => [
            'package_name' => env('NEXFRAME_PLAYSTORE_PACKAGE_NAME'),
            'bucket' => env('NEXFRAME_PLAYSTORE_REPORT_BUCKET'),
            'project_id' => env('NEXFRAME_GOOGLE_CLOUD_PROJECT_ID'),
            'credentials_path' => env('NEXFRAME_GOOGLE_SERVICE_ACCOUNT_JSON'),
            'installs_dimension' => env('NEXFRAME_PLAYSTORE_INSTALLS_DIMENSION', 'overview'),
            'store_performance_dimension' => env('NEXFRAME_PLAYSTORE_STORE_DIMENSION', 'country'),
        ],
    ],

    'whatsapp' => [
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v22.0'),
    ],

    'amazon_iap' => [
        'shared_secret' => env('AMAZON_IAP_SHARED_SECRET'),
        'sandbox' => env('AMAZON_IAP_SANDBOX', false),
        'parent_sku' => env('AMAZON_IAP_PARENT_SKU', 'zostream_sub'),
        'term_skus' => [
            'week' => env('AMAZON_IAP_WEEK_SKU', 'zostream.week'),
            'month' => env('AMAZON_IAP_MONTH_SKU', 'zostream.month'),
            'four_months' => env('AMAZON_IAP_FOUR_MONTHS_SKU', 'zostream.4months'),
            'six_months' => env('AMAZON_IAP_SIX_MONTHS_SKU', 'zostream.6months'),
            'year' => env('AMAZON_IAP_YEAR_SKU', 'zostream.year'),
        ],
    ],

    'zostream_subscription' => [
        'environment' => env('RAZORPAY_ENV', 'SANDBOX'),
        'source_name' => 'zostream-isp-panel',
        'operator_percentage' => (float) env('ZOSTREAM_OPERATOR_PERCENTAGE', 20),
    ],

];
