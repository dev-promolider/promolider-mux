<?php

namespace App\Http\Controllers\Api\V1\Mux;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMuxWebhook;
use App\Services\Mux\MuxWebhookProcessor;
use App\Services\Mux\MuxWebhookVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook de Mux: POST /api/v1/mux/webhook
 *
 * RUTA PÚBLICA (Mux no envía token propio); se autentica con FIRMA:
 *  - 503 si falta MUX_WEBHOOK_SECRET.
 *  - 401 si la firma Mux-Signature es inválida (HMAC-SHA256 t.body + tolerancia).
 *  - 200 rápido (Mux timeout 5s; reintenta 24h; duplicados posibles -> idempotente).
 *
 * Procesado:
 *  - inline (defecto) dentro de transacción; o
 *  - COLA (MUX_WEBHOOK_QUEUE=true) con job ProcessMuxWebhook (ShouldQueue).
 *    Requiere QUEUE_CONNECTION != sync + `php artisan queue:work`. Se responde
 *    200 en cuanto está verificado y despachado; el trabajo corre async.
 */
class MuxWebhookController extends Controller
{
    /** @var MuxWebhookProcessor */
    private $processor;

    public function __construct(MuxWebhookProcessor $processor)
    {
        $this->processor = $processor;
    }

    public function handle(Request $request): JsonResponse
    {
        $secret = (string) config('mux.webhook_secret', '');

        // 503 si falta el secreto de firma del webhook.
        if (trim($secret) === '') {
            return response()->json([
                'error'   => 'mux_webhook_not_configured',
                'message' => 'Mux no está configurado: falta MUX_WEBHOOK_SECRET.',
            ], 503);
        }

        $rawBody   = $request->getContent(); // cuerpo CRUDO exacto
        $signature = (string) $request->header('Mux-Signature', '');

        $verifier = new MuxWebhookVerifier($secret, (int) config('mux.webhook_tolerance', 300));

        // 401 si la firma es inválida. (Autenticación del webhook; NO requiere token propio.)
        if (!$verifier->verify($rawBody, $signature)) {
            return response()->json(['error' => 'invalid_signature', 'message' => 'Firma Mux-Signature inválida.'], 401);
        }

        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            return response()->json(['error' => 'invalid_payload'], 400);
        }

        $eventId = (string) ($event['id'] ?? '');

        // --- Cola (ShouldQueue) -------------------------------------------
        if (config('mux.webhook_queue', false)) {
            // Idempotencia previa; el job re-verifica y procesa async.
            ProcessMuxWebhook::dispatch($event);
            return response()->json(['received' => true, 'queued' => true, 'id' => $eventId]);
        }

        // --- Inline --------------------------------------------------------
        try {
            $processed = $this->processor->process($event);
        } catch (\Throwable $e) {
            // No perder el evento: Mux reintentará (no enviamos 2xx). Sin secretos.
            Log::error('Mux webhook processing failed', [
                'type'  => $event['type'] ?? null,
                'id'    => $eventId,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['error' => 'processing_failed'], 500);
        }

        return response()->json([
            'received'  => true,
            'duplicate' => !$processed,
        ]);
    }
}
