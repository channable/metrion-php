<?php

return [
    // A secret API key of the installation (Metrion platform, installation page). Server only.
    'secret_key' => env('METRION_SECRET_KEY', ''),

    'base_url' => env('METRION_BASE_URL', 'https://api.getmetrion.com'),

    'relay' => [
        // The path of the same-origin endpoint on this site, as chosen in the Metrion setup
        // wizard, for example "x7k2". The route /<path>/{any} is registered when this is set.
        'path' => env('METRION_RELAY_PATH'),

        // Where the relay forwards to: https://edge.getmetrion.com/p/<proxy key>. Optional: when
        // left out it is read from Metrion with the secret key and cached.
        'target' => env('METRION_RELAY_TARGET'),
    ],

    // Only when the installation renamed Metrion's cookies: the keys user, session, consent
    // and click_ids with the new names.
    'cookie_names' => [],

    // Seconds for an API call, and for the identity snapshot that runs inside a checkout request.
    'timeout' => 10.0,
    'identity_timeout' => 2.0,
];
