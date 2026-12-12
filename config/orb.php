<?php

return [
    /*
    |--------------------------------------------------------------------------
    | ORB Identity
    |--------------------------------------------------------------------------
    |
    | Unique identifier for this Object Request Broker (ORB) instance within
    | your distributed Laravel Reverb WebSocket topology.
    |
    */
    'orb_id' => env('ORB_ID', env('APP_NAME', 'laravel-orb')),

    /*
    |--------------------------------------------------------------------------
    | Transport Driver
    |--------------------------------------------------------------------------
    |
    | Supported: "reverb", "memory"
    | "reverb" connects directly to Laravel Reverb over WebSockets (Pusher v7)
    | and triggers events via the Reverb HTTP/WebSocket bridge.
    |
    */
    'transport' => env('ORB_TRANSPORT', 'reverb'),

    /*
    |--------------------------------------------------------------------------
    | Laravel Reverb WebSocket Connection
    |--------------------------------------------------------------------------
    */
    'reverb' => [
        'scheme' => env('ORB_REVERB_SCHEME', env('REVERB_SCHEME', 'http')),
        'host' => env('ORB_REVERB_HOST', env('REVERB_HOST', '127.0.0.1')),
        'port' => (int) env('ORB_REVERB_PORT', env('REVERB_PORT', 8080)),
        'app_id' => env('ORB_REVERB_APP_ID', env('REVERB_APP_ID', 'ns-orb')),
        'app_key' => env('ORB_REVERB_APP_KEY', env('REVERB_APP_KEY', 'ns-orb-key')),
        'app_secret' => env('ORB_REVERB_APP_SECRET', env('REVERB_APP_SECRET', 'ns-orb-secret')),
        // 'auto', 'websocket' (client-giop frames), or 'http_trigger' (Pusher REST + WS reply)
        'dispatch_mode' => env('ORB_REVERB_DISPATCH_MODE', 'auto'),
        'use_private_channels' => (bool) env('ORB_REVERB_PRIVATE_CHANNELS', false),
        'channel_prefix' => env('ORB_CHANNEL_PREFIX', 'orb'),
        'request_timeout' => (float) env('ORB_REQUEST_TIMEOUT', 10.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | CosNaming Name Server Configuration
    |--------------------------------------------------------------------------
    */
    'naming' => [
        'enabled' => (bool) env('ORB_NAMING_ENABLED', true),
        'object_key' => env('ORB_NAMING_OBJECT_KEY', 'NameService'),
        'corbaloc' => env('ORB_NAMING_CORBALOC'),
        // 'memory' or 'json'
        'store' => env('ORB_NAMING_STORE', 'json'),
        'store_path' => env('ORB_NAMING_STORE_PATH', storage_path('orb/naming.json')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Registered POA Servants
    |--------------------------------------------------------------------------
    |
    | Map CORBA object keys to Servant class names (resolved via Laravel's
    | service container) to auto-activate when `php artisan orb:server` starts.
    |
    */
    'servants' => [
        // 'Greeter' => \App\Orb\Servants\GreeterServant::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Inter-ORB Peers & Federation
    |--------------------------------------------------------------------------
    |
    | Configure remote ORB domains / Reverb clusters for Inter-ORB bridging.
    |
    */
    'inter_orb' => [
        'bridge_channel' => env('ORB_INTER_CHANNEL', 'orb.inter'),
        'peers' => [
            // 'rust-billing' => [
            //     'orb_id' => 'billing-rust-orb',
            //     'scheme' => 'http',
            //     'host' => '127.0.0.1',
            //     'port' => 8081,
            //     'app_id' => 'billing',
            //     'app_key' => 'billing-key',
            //     'app_secret' => 'billing-secret',
            //     'naming_prefix' => 'billing',
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | CORBA EventChannel / Pub-Sub System
    |--------------------------------------------------------------------------
    */
    'events' => [
        'channel_prefix' => env('ORB_EVENT_CHANNEL_PREFIX', 'orb.event'),
        'buffer_size' => (int) env('ORB_EVENT_BUFFER_SIZE', 200),
        'bridge_laravel_events' => (bool) env('ORB_BRIDGE_LARAVEL_EVENTS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | CORBA Audio/Video Streams (AVStreams)
    |--------------------------------------------------------------------------
    */
    'av_streams' => [
        'channel_prefix' => env('ORB_AV_CHANNEL_PREFIX', 'orb.av.stream'),
        'max_frames_per_flow' => (int) env('ORB_AV_MAX_FRAMES', 250),
        'supported_codecs' => ['opus', 'aac', 'pcm', 'vp8', 'vp9', 'h264', 'av1'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Security & Zero-Trust Policy
    |--------------------------------------------------------------------------
    */
    'security' => [
        'require_tls' => (bool) env('ORB_REQUIRE_TLS', false),
        'allow_arbitrary_ior_hosts' => (bool) env('ORB_ALLOW_ARBITRARY_IOR_HOSTS', false),
        'allowed_hosts' => array_filter(explode(',', (string) env('ORB_ALLOWED_HOSTS', ''))),
        'require_hmac_auth' => (bool) env('ORB_REQUIRE_HMAC_AUTH', false),
        'hmac_secret' => env('ORB_HMAC_SECRET', env('ORB_REVERB_APP_SECRET', env('REVERB_APP_SECRET', ''))),
        'replay_window_seconds' => (int) env('ORB_REPLAY_WINDOW_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | IDL Compiler Defaults
    |--------------------------------------------------------------------------
    */
    'idl' => [
        'source_dir' => base_path('idl'),
        'output' => [
            'php' => app_path('Orb/Generated'),
            'rust' => base_path('orb-generated/rust'),
            'go' => base_path('orb-generated/go'),
            'dart' => base_path('orb-generated/dart'),
            'inertia' => resource_path('js/orb-generated'),
            'typescript' => base_path('orb-generated/ts'),
            'javascript' => base_path('orb-generated/js'),
            'vue' => resource_path('js/orb-vue'),
        ],
        'php_namespace' => 'App\\Orb\\Generated',
        'go_package' => 'orbgen',
        'dart_package' => 'orb_generated',
    ],
];
