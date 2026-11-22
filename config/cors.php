<?php

/*
| CORS: permite que o site no GitHub Pages (outro domínio) use a API pública.
| Para restringir, defina CORS_ALLOWED_ORIGINS=https://usuario.github.io no Render.
*/
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'OPTIONS'],
    'allowed_origins' => array_filter(explode(',', env('CORS_ALLOWED_ORIGINS', '*'))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Accept', 'X-Requested-With', 'X-CSRF-TOKEN'],
    'exposed_headers' => [],
    'max_age' => 3600,
    'supports_credentials' => false,
];
