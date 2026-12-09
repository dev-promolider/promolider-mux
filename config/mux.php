<?php

/**
 * Configuración del microservicio de vídeo con Mux.
 *
 * Todos los valores se leen del entorno (.env). NO subas nunca
 * MUX_TOKEN_SECRET, MUX_SIGNING_KEY_PRIVATE_KEY ni MUX_WEBHOOK_SECRET
 * a un repositorio. Ver el bloque "MUX VIDEO" del .env / .env.example.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Access token de la API de Mux (OBLIGATORIO)
    |--------------------------------------------------------------------------
    | dashboard.mux.com > Settings > API access tokens
    | Permisos requeridos: Mux Video read/write. El secreto se muestra
    | UNA SOLA VEZ al crear el token. No es la contraseña de la cuenta.
    */
    'token_id'     => env('MUX_TOKEN_ID'),
    'token_secret' => env('MUX_TOKEN_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Base URL de la API de Mux
    |--------------------------------------------------------------------------
    */
    'base_url' => env('MUX_BASE_URL', 'https://api.mux.com'),

    /*
    |--------------------------------------------------------------------------
    | Timeout (segundos) para las peticiones HTTP a la API de Mux
    |--------------------------------------------------------------------------
    */
    'timeout' => (int) env('MUX_TIMEOUT', 300),

    /*
    |--------------------------------------------------------------------------
    | Política de reproducción por defecto
    |--------------------------------------------------------------------------
    | 'signed' (por defecto) exige un JWT válido para reproducir.
    | 'public' permite reproducir con la URL sin token.
    | Si es 'signed', hacen falta MUX_SIGNING_KEY_ID y
    | MUX_SIGNING_KEY_PRIVATE_KEY o la reproducción responde 503.
    */
    'playback_policy' => env('MUX_PLAYBACK_POLICY', 'signed'),

    /*
    |--------------------------------------------------------------------------
    | Calidad de vídeo (coste + calidad): basic | plus | premium
    |--------------------------------------------------------------------------
    */
    'video_quality' => env('MUX_VIDEO_QUALITY', 'basic'),

    /*
    |--------------------------------------------------------------------------
    | Signing key para reproducción firmada (DISTINTA del access token)
    |--------------------------------------------------------------------------
    | dashboard.mux.com > Settings > Signing keys
    | La clave privada se entrega en base64 (PEM RSA); pégala tal cual.
    */
    'signing_key_id'          => env('MUX_SIGNING_KEY_ID'),
    'signing_key_private_key' => env('MUX_SIGNING_KEY_PRIVATE_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Secreto de firma de webhooks (OBLIGATORIO para aceptar eventos)
    |--------------------------------------------------------------------------
    | dashboard.mux.com > Settings > Webhooks > tu webhook > "Signing secret".
    | NO es un dominio ni una URL. Sin él, /api/v1/mux/webhook responde 503.
    */
    'webhook_secret' => env('MUX_WEBHOOK_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Tolerancia (segundos) del timestamp de Mux-Signature
    |--------------------------------------------------------------------------
    */
    'webhook_tolerance' => (int) env('MUX_WEBHOOK_TOLERANCE', 300),

    /*
    |--------------------------------------------------------------------------
    | Límite de peticiones/minuto para el webhook (por IP)
    |--------------------------------------------------------------------------
    | Los webhooks no comparten el límite de la API: Mux envía varios eventos
    | por asset y podría recibir 429 (y reintentar más tarde).
    */
    'webhook_rate_limit' => (int) env('MUX_WEBHOOK_RATE_LIMIT', 600),

    /*
    |--------------------------------------------------------------------------
    | Límite de peticiones/minuto para /api/v1/mux/* (por IP o usuario)
    |--------------------------------------------------------------------------
    | El CRM es el único cliente y llama siempre desde su IP de servidor con
    | el token de API: este límite es, en la práctica, el de TODA la
    | plataforma (reproducción, confirmaciones, listados). 60/min (el valor
    | por defecto del esqueleto de Laravel) se agota con pocas decenas de
    | alumnos reproduciendo a la vez. /health también cuenta.
    */
    'api_rate_limit' => (int) env('MUX_API_RATE_LIMIT', 600),

    /*
    |--------------------------------------------------------------------------
    | Origen CORS por defecto para las subidas directas desde navegador
    |--------------------------------------------------------------------------
    */
    'cors_origin' => env('MUX_CORS_ORIGIN', '*'),

    /*
    |--------------------------------------------------------------------------
    | Tiempo (segundos) que la URL de subida directa sigue siendo válida
    |--------------------------------------------------------------------------
    | Mux: timeout mínimo 60, máximo 604800 (7 días), por defecto 3600.
    */
    'upload_timeout' => (int) env('MUX_UPLOAD_TIMEOUT', 3600),

    /*
    |--------------------------------------------------------------------------
    | Reserva de subida (cache)
    |--------------------------------------------------------------------------
    | Entre "solicitar subida" (POST /uploads) y "confirmar" (POST .../confirm)
    | se guarda una reserva. Usa un CACHE_DRIVER PERSISTENTE (file/redis)
    | compartido entre servidores; con `array` se perdería entre peticiones.
    */
    'reservation_ttl' => (int) env('MUX_RESERVATION_TTL', 86400),

    /*
    |--------------------------------------------------------------------------
    | Streams URLs
    |--------------------------------------------------------------------------
    */
    'stream_base_url' => env('MUX_STREAM_BASE_URL', 'https://stream.mux.com'),
    'image_base_url'  => env('MUX_IMAGE_BASE_URL', 'https://image.mux.com'),

    /*
    |--------------------------------------------------------------------------
    | Anti-abuso del flujo server-side relay (POST /api/v1/mux/videos)
    |--------------------------------------------------------------------------
    | Este endpoint recibe el fichero UNA vez, lo reenvía de inmediato a Mux
    | sin conservar copia. Las nuevas subidas directas están deshabilitadas.
    */
    'max_upload_kb' => (int) env('MUX_MAX_UPLOAD_KB', 0), // 0 = sin límite propio

    /*
    |--------------------------------------------------------------------------
    | Subida "test" (sin coste; watermark Mux; máx 10s; se borra a las 24h)
    |--------------------------------------------------------------------------
    */
    'test_mode' => (bool) env('MUX_TEST_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | PROTECCIÓN delante de /api/v1/mux/* (EXCEPTO /webhook y /health)
    |--------------------------------------------------------------------------
    | MUX_API_AUTH:
    |   'token'   (defecto): Bearer <MUX_API_TOKEN> o X-Mux-Token; 401 si no.
    |                        503 si se activa sin MUX_API_TOKEN.
    |   'sanctum'          : Laravel Sanctum (usuario + token); 401 si no.
    |   'none'             : sin protección (NO recomendado en producción).
    |
    | /api/v1/mux/webhook NO usa esto: Mux no envía token; se verifica la
    | firma HMAC-SHA256 (Mux-Signature + MUX_WEBHOOK_SECRET). /health no expone
    | secretos. NOTA: el PUT a upload_url de Mux va DIRECTO a Mux, no a este MS.
    */
    'api_auth'  => env('MUX_API_AUTH', 'token'),
    'api_token' => env('MUX_API_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Webhook: procesar en COLA (ShouldQueue)
    |--------------------------------------------------------------------------
    | MUX_WEBHOOK_QUEUE=true + QUEUE_CONNECTION!=sync + `php artisan queue:work`.
    | Se verifica firma y se responde 200 rápido; proceso async. Idempotente.
    */
    'webhook_queue' => (bool) env('MUX_WEBHOOK_QUEUE', false),

    /*
    |--------------------------------------------------------------------------
    | Borrado automático tras video.asset.ready (opt-in)
    |--------------------------------------------------------------------------
    | MUX_DELETE_AFTER_READY=true borra el asset EN MUX al recibir
    | video.asset.ready. AVISO: entonces NO se podrá REPRODUCIR después.
    | Mux no permite reproducir sin almacenar (ver README §1.b). Incompatible
    | con reproducción posterior; por defecto FALSE. test assets no se tocan
    | (Mux los autoborra a las 24h). Combinable con MUX_TEST_MODE.
    */
    'delete_after_ready' => (bool) env('MUX_DELETE_AFTER_READY', false),
];
