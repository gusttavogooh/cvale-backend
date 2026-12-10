<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'ana' => [
        'enabled' => env('ANA_TELEMETRY_ENABLED', false),
    ],

    'defesa_civil_rs' => [
        'enabled' => env('DEFESA_CIVIL_RS_ENABLED', false),
    ],

    'open_meteo' => [
        'enabled' => env('OPEN_METEO_MONITOR_ENABLED', false),
        'mode' => env('OPEN_METEO_FORECAST_MODE', 'public'),
        'plan' => env('OPEN_METEO_PLAN', 'standard'),
        'key' => env('OPEN_METEO_API_KEY'),
        'per_minute' => env('OPEN_METEO_MONITOR_PER_MINUTE', 20),
        'per_day' => env('OPEN_METEO_MONITOR_PER_DAY', 1000),
    ],

    'openweather' => [
        'enabled' => env('OPENWEATHER_ENABLED', false),
        'forecast_alerts_enabled' => env('FORECAST_OPENWEATHER_ALERTS_ENABLED', false),
        'key' => env('OPENWEATHER_API_KEY'),
        'cache_seconds' => (int) env('OPENWEATHER_CACHE_MS', 600000) / 1000,
        'overview_cache_seconds' => (int) env('OPENWEATHER_OVERVIEW_CACHE_MS', 1800000) / 1000,
        'snap_decimals' => (int) env('OPENWEATHER_SNAP_DECIMALS', 2),
    ],

    'firms' => [
        'enabled' => env('FIRMS_ENABLED', false),
        'key' => env('NASA_FIRMS_MAP_KEY'),
        'day_range' => (int) env('FIRMS_DAY_RANGE', 1),
        'refresh_seconds' => (int) env('FIRMS_REFRESH_MS', 900000) / 1000,
        'sources' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'FIRMS_SOURCES',
            'VIIRS_SNPP_NRT,VIIRS_NOAA20_NRT,VIIRS_NOAA21_NRT,MODIS_NRT'
        ))))),
        'goes_sources' => array_values(array_filter(array_map('trim', explode(',', (string) env('FIRMS_GOES_SOURCES', ''))))),
        'report_radius_km' => (float) env('FIRMS_REPORT_RADIUS_KM', 5),
        'report_max_source_days' => (int) env('FIRMS_REPORT_MAX_SOURCE_DAYS', 31),
        'marker_ttl_hours' => (int) env('FIRE_REPORT_MARKER_TTL_HOURS', 24),
    ],

    'copernicus' => [
        'enabled' => env('COPERNICUS_ENABLED', false),
        's3_access_key' => env('COPERNICUS_S3_ACCESS_KEY'),
        's3_secret_key' => env('COPERNICUS_S3_SECRET_KEY'),
        'landsat_enabled' => env('COPERNICUS_LANDSAT_ENABLED', false),
        'per_minute' => env('COPERNICUS_PER_MINUTE', 60),
        'per_day' => env('COPERNICUS_PER_DAY', 500),
        'slot_wait_milliseconds' => (int) env('COPERNICUS_SLOT_WAIT_MS', 25000),
    ],

    'openai' => [
        'enabled' => env('OPENAI_ENABLED', false),
        'audio_enabled' => env('OPENAI_AUDIO_ENABLED', false),
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'per_minute' => env('OPENAI_PER_MINUTE', 10),
        'per_day' => env('OPENAI_PER_DAY', 100),
    ],

    'brevo' => [
        'enabled' => env('BREVO_ENABLED', false),
        'key' => env('BREVO_API_KEY'),
        'sender_email' => env('BREVO_SENDER_EMAIL'),
        'sender_name' => env('BREVO_SENDER_NAME', env('APP_NAME', 'Cvale')),
        'sms_sender' => env('BREVO_SMS_SENDER'),
    ],

    'geospatial' => [
        'python' => env('GEOSPATIAL_PYTHON', base_path(
            DIRECTORY_SEPARATOR === '\\'
                ? '.venv-geospatial\\Scripts\\python.exe'
                : '.venv-geospatial/bin/python'
        )),
    ],

];
