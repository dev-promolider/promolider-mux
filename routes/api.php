<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

/*
|--------------------------------------------------------------------------
| MUX VIDEO — microservicio de vídeo
|--------------------------------------------------------------------------
| NO se almacena vídeo. Subida directa a Mux (o relay sin persistencia).
| Reproducción pública o firmada (JWT RS256). Webhooks con firma verificada.
|
| Prefijo final: /api/v1/mux/...
*/
Route::prefix('v1/mux')->name('mux.')->group(function () {

    // ---- Público (no requiere token propio) -----------------------------
    // Salud: no expone secretos.
    Route::get('health', function () {
        return response()->json([
            'status'   => 'ok',
            'service'  => 'video-microservice',
            'mux'      => (bool) (config('mux.token_id') && config('mux.token_secret')),
            'playback_policy' => config('mux.playback_policy', 'signed'),
            'signed_playback_ready' => (bool) (
                (config('mux.playback_policy', 'signed') === 'public')
                || (config('mux.signing_key_id') && config('mux.signing_key_private_key'))
            ),
            'webhook'  => (bool) config('mux.webhook_secret'),
            'api_auth' => config('mux.api_auth', 'token'),
            'stores_video' => false,
        ]);
    });

    // Webhook Mux: SIN token propio; se autentica por firma HMAC (Mux-Signature).
    // POST público https://TU_DOMINIO/api/v1/mux/webhook ; 503 sin secreto, 401 firma inválida.
    // Límite propio (MUX_WEBHOOK_RATE_LIMIT) para no compartir los 60/min de la API.
    Route::post('webhook', [\App\Http\Controllers\Api\V1\Mux\MuxWebhookController::class, 'handle'])
        ->withoutMiddleware('throttle:api')
        ->middleware('throttle:mux-webhook');

    // ---- Protegido: MUX_API_AUTH (token|sanctum|none) -------------------
    Route::middleware('mux.auth')->group(function () {

        // Direct Upload está deshabilitado: no permite validar el contenido antes de Mux.
        // Se conservan las rutas de estado/confirmación para subidas existentes.
        Route::post('uploads', [\App\Http\Controllers\Api\V1\Mux\MuxUploadController::class, 'store']);
        Route::get('uploads/{upload}', [\App\Http\Controllers\Api\V1\Mux\MuxUploadController::class, 'show']);
        Route::post('uploads/{upload}/confirm', [\App\Http\Controllers\Api\V1\Mux\MuxUploadController::class, 'confirm']);
        Route::delete('uploads/{upload}/cancel', [\App\Http\Controllers\Api\V1\Mux\MuxUploadController::class, 'cancel']);

        // ---- Server-side RELAY (recibe 1 vez, reenvía de inmediato, NO guarda)
        Route::post('videos', [\App\Http\Controllers\Api\V1\Mux\MuxVideoController::class, 'relay']);

        // ---- Assets ------------------------------------------------------
        Route::get('assets', [\App\Http\Controllers\Api\V1\Mux\MuxAssetController::class, 'index']);
        // Vídeos de un usuario (creator_id enviado al crear la subida).
        Route::get('creators/{creatorId}/assets', [\App\Http\Controllers\Api\V1\Mux\MuxAssetController::class, 'creatorAssets']);
        Route::get('assets/{asset}', [\App\Http\Controllers\Api\V1\Mux\MuxAssetController::class, 'show']);
        Route::delete('assets/{asset}', [\App\Http\Controllers\Api\V1\Mux\MuxAssetController::class, 'destroy']);

        // ---- Reproducción ------------------------------------------------
        Route::get('playback/{id}', [\App\Http\Controllers\Api\V1\Mux\MuxPlaybackController::class, 'show']);
        Route::get('playback/{id}/token', [\App\Http\Controllers\Api\V1\Mux\MuxPlaybackController::class, 'token']);
    });
});