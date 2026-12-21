<?php

return [
    'base_url' => env('OPENWA_BASE_URL', 'http://127.0.0.1:3000/api'),

    'api_key' => env('OPENWA_API_KEY'),

    'webhook_secret' => env('OPENWA_WEBHOOK_SECRET'),

    'webhook_url' => env('OPENWA_WEBHOOK_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/internal/openwa/messages'),

    'require_webhook_secret' => (bool) env('OPENWA_REQUIRE_WEBHOOK_SECRET', env('APP_ENV') === 'production'),

    'session_name' => env('OPENWA_SESSION_NAME', 'whatsapp-sistemas'),

    'timeout' => (int) env('OPENWA_TIMEOUT', 5),

    'media_timeout' => (int) env('OPENWA_MEDIA_TIMEOUT', 30),

    'video_conversion_timeout' => (int) env('OPENWA_VIDEO_CONVERSION_TIMEOUT', 90),

    'sync_timeout' => (int) env('OPENWA_SYNC_TIMEOUT', 15),

    'import_max_age_days' => (int) env('OPENWA_IMPORT_MAX_AGE_DAYS', 150),

    'recent_sync_window_hours' => (int) env('OPENWA_RECENT_SYNC_WINDOW_HOURS', 24),

    'retry_media_window_hours' => (int) env('OPENWA_RETRY_MEDIA_WINDOW_HOURS', 240),

    'retry_media_cooldown_hours' => (int) env('OPENWA_RETRY_MEDIA_COOLDOWN_HOURS', 6),

    'recovery_sync_cooldown_minutes' => (int) env('OPENWA_RECOVERY_SYNC_COOLDOWN_MINUTES', 15),

    'sync_maintenance_stale_minutes' => (int) env('OPENWA_SYNC_MAINTENANCE_STALE_MINUTES', 27),

    'sync_maintenance_queue_stale_minutes' => (int) env('OPENWA_SYNC_MAINTENANCE_QUEUE_STALE_MINUTES', 10),

    'sync_maintenance_heartbeat_stale_minutes' => (int) env('OPENWA_SYNC_MAINTENANCE_HEARTBEAT_STALE_MINUTES', 3),

    'sync_maintenance_media_limit' => (int) env('OPENWA_SYNC_MAINTENANCE_MEDIA_LIMIT', 10),

    'import_unknown_historical_chats' => (bool) env('OPENWA_IMPORT_UNKNOWN_HISTORICAL_CHATS', false),

    'sync_recent' => [
        'enabled' => (bool) env('WHATSAPP_SYNC_RECENT_ENABLED', false),
        'limit_chats' => (int) env('WHATSAPP_SYNC_RECENT_LIMIT_CHATS', 20),
        'limit_messages' => (int) env('WHATSAPP_SYNC_RECENT_LIMIT_MESSAGES', 20),
    ],

    'retry_media' => [
        'enabled' => (bool) env('WHATSAPP_RETRY_MEDIA_ENABLED', false),
        'limit' => (int) env('WHATSAPP_RETRY_MEDIA_LIMIT', 50),
        'minutes' => (int) env('WHATSAPP_RETRY_MEDIA_MINUTES', 1440),
    ],
];
