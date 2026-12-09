<?php

/*
 * Divine Symphony Orchestra backend settings. Every secret comes from the environment.
 */
return [

    // Invited Owner account for the one-time activation flow.
    'owner_email' => strtolower(trim((string) env('DSO_OWNER_EMAIL', ''))),
    // One-time Owner setup token; activation is refused unless it is at least 32 characters.
    'owner_setup_token' => (string) env('DSO_OWNER_SETUP_TOKEN', ''),

    'session' => [
        // Absolute lifetime and idle timeout for administrator sessions, in minutes.
        'absolute_minutes' => (int) env('DSO_SESSION_ABSOLUTE_MINUTES', 480),
        'idle_minutes' => (int) env('DSO_SESSION_IDLE_MINUTES', 120),
        // __Host- cookies require HTTPS; local HTTP development uses the plain name.
        'cookie' => env('DSO_SESSION_COOKIE', env('APP_ENV') === 'production' ? '__Host-dso_admin_session' : 'dso_admin_session'),
        'secure' => (bool) env('DSO_SESSION_SECURE_COOKIE', env('APP_ENV') === 'production'),
    ],

    'login' => [
        'max_failures' => 5,          // consecutive failures before the account locks
        'lock_minutes' => 15,
    ],

    // Fixed-window rate limits: [max attempts, window in seconds].
    'rate_limits' => [
        'login_ip' => [10, 900],
        'login_account' => [5, 900],
        'owner_activation_ip' => [5, 3600],
        'public_form_ip' => [5, 3600],
        'media_upload_admin' => [120, 3600],
    ],

    // Pepper for hashing IP addresses in audit metadata (never store raw IPs).
    'fingerprint_pepper' => (string) env('DSO_FINGERPRINT_PEPPER', env('APP_KEY', '')),

    // Shared secret the Next.js server sends on every request. When set, requests without it are refused,
    // so the API cannot be called directly from the internet, bypassing the website.
    'proxy_secret' => (string) env('DSO_PROXY_SECRET', ''),

    // Origins allowed to send state-changing browser requests (comma-separated).
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('DSO_ALLOWED_ORIGINS', 'http://localhost:3000'))))),

    'media' => [
        'disk' => 'media',
        'max_bytes' => 12 * 1024 * 1024,
    ],

    // Connection used by dso:import-legacy. It writes every table, so it runs as the schema owner.
    'import_connection' => 'migrator',
];
