<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Protección delante de /api/v1/mux/* (todo EXCEPTO /webhook, que se autentica
 * por firma HMAC de Mux, y /health que no expone secretos).
 *
 * MUX_API_AUTH:
 *   'token'   (defecto) -> Bearer <MUX_API_TOKEN> o cabecera X-Mux-Token. 401 si no.
 *                          503 si se activa pero falta MUX_API_TOKEN.
 *   'sanctum'           -> Laravel Sanctum (auth:sanctum); usuario + token Sanctum. 401 si no.
 *   'none'              -> sin auth (NO recomendado en producción).
 *
 * NOTA: Mux llama a /api/v1/mux/webhook sin token; esa ruta va FUERA de este
 * middleware y se protege con Mux-Signature (HMAC-SHA256, MUX_WEBHOOK_SECRET).
 */
class MuxApiAuth
{
    public function handle(Request $request, Closure $next)
    {
        $mode = strtolower(trim((string) config('mux.api_auth', 'token')));

        if ($mode === 'none') {
            return $next($request);
        }

        if ($mode === 'sanctum') {
            if (!Auth::guard('sanctum')->check()) {
                return response()->json([
                    'error'   => 'unauthenticated',
                    'message' => 'Se requiere autenticación Sanctum.',
                ], 401);
            }
            return $next($request);
        }

        // modo 'token'
        $configured = trim((string) config('mux.api_token', ''));
        if ($configured === '') {
            return response()->json([
                'error'   => 'mux_api_auth_not_configured',
                'message' => 'Protección /v1/mux activada (MUX_API_AUTH=token) pero falta MUX_API_TOKEN. '
                           . 'Define uno, o usa MUX_API_AUTH=sanctum / MUX_API_AUTH=none.',
            ], 503);
        }

        $provided = $this->extractToken($request);

        if ($provided === '' || !hash_equals($configured, $provided)) { // timing-safe
            return response()->json([
                'error'   => 'unauthenticated',
                'message' => 'Token de acceso ausente o inválido. Usa Authorization: Bearer <MUX_API_TOKEN> o X-Mux-Token.',
            ], 401);
        }

        return $next($request);
    }

    private function extractToken(Request $request): string
    {
        $bearer = (string) $request->bearerToken();
        if ($bearer !== '') {
            return trim($bearer);
        }
        $x = (string) ($request->header('X-Mux-Token') ?? $request->header('X-API-Token') ?? '');
        return trim($x);
    }
}
