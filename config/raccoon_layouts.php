<?php

return [
    // false: register nothing and call RaccoonLayouts::routes() inside your own route group.
    'register_routes' => true,
    'route_prefix' => 'raccoon-layouts',
    // Route name prefix used to build the endpoint URLs (e.g. 'admin.raccoon-layouts.').
    'route_name_prefix' => 'raccoon-layouts.',
    'middleware' => ['web', 'auth'],
    'user_model' => App\Models\User::class,
    'page_key_strategy' => 'url', // 'url' | 'route_name'
    'locale' => 'en', // 'en' | 'it' | 'es' | 'fr' | 'de' | null (app locale)
    'publish_gate' => null, // Gate ability required to make a layout public; null: anyone
    'max_layout_bytes' => 65536,
];
