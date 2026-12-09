<?php

namespace App\Http\Controllers\Api\V1\Mux;

use App\Exceptions\MuxNotConfiguredException;
use App\Http\Controllers\Controller;
use App\Models\MuxAsset;
use App\Services\Mux\MuxAssetStore;
use App\Services\Mux\MuxJwtSigner;
use App\Services\Mux\MuxPlaybackService;
use App\Services\Mux\MuxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Reproducción. Construye URLs de Mux; con política 'signed' genera JWT RS256.
 * 503 si MUX_PLAYBACK_POLICY=signed y faltan MUX_SIGNING_KEY_ID /
 * MUX_SIGNING_KEY_PRIVATE_KEY. El vídeo vive en Mux; aquí no se almacena nada.
 */
class MuxPlaybackController extends Controller
{
    /** @var MuxService */
    private $mux;

    /** @var MuxAssetStore */
    private $store;

    public function __construct(MuxService $mux, MuxAssetStore $store)
    {
        $this->mux   = $mux;
        $this->store = $store;
    }

    /**
     * GET /api/v1/mux/playback/{id}
     * {id} puede ser Playback ID, Asset ID, Upload ID o passthrough interno.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $this->validateOptions($request);

        // thumbnail params (sin PII); en 'signed' van como claims dentro del JWT.
        $imageParams = array_filter([
            'time'     => $request->query('time'),
            'width'    => $request->query('width'),
            'height'   => $request->query('height'),
            'fit_mode' => $request->query('fit_mode'),
            'playback_restriction_id' => $request->query('playback_restriction_id'),
        ], function ($v) { return $v !== null && $v !== ''; });

        $local = $this->refreshLocalIfNeeded($this->findLocal($id));
        $expiresIn = $this->expiresIn($request, $local);

        if ($local !== null && $local->status === 'deleted') {
            return response()->json([
                'error'   => 'asset_deleted',
                'message' => 'El asset fue eliminado en Mux; su Playback ID ya no se puede reproducir.',
            ], 410);
        }

        // La política REAL del asset manda: si es public NO se añade token
        // (Mux falla si se añade ?token= a un playback ID público), y si es
        // signed SÍ se firma aunque MUX_PLAYBACK_POLICY sea public.
        $playbackId = $local !== null ? ($local->playback_id ?: null) : $id;
        $policy     = $local !== null ? $local->playback_policy : null;

        if ($playbackId === null || ($local !== null && $local->status !== 'ready')) {
            return response()->json([
                'error'   => 'playback_not_ready',
                'message' => 'El vídeo todavía no está disponible para reproducir. '
                           . 'Espera a video.asset.ready y a que tenga un Playback ID.',
            ], 409);
        }

        try {
            $service = new MuxPlaybackService(config('mux'), $policy);
            $urls    = $service->urlsFor($playbackId, $expiresIn, $imageParams,
                $service->staticMp4Filename($local !== null ? $local->toArray() : []));
        } catch (MuxNotConfiguredException $e) {
            return response()->json(['error' => 'mux_not_configured', 'message' => $e->getMessage()], 503);
        }

        return response()->json(['data' => $urls]);
    }

    /**
     * GET /api/v1/mux/playback/{id}/token?aud=v&expires_in=3600
     * Devuelve un JWT suelto para construir URLs propias.
     */
    public function token(Request $request, string $id): JsonResponse
    {
        $aud = $request->query('aud', MuxJwtSigner::AUD_VIDEO);
        if (!is_string($aud) || !in_array($aud, ['v', 't', 'g', 's', 'd'], true)) {
            return response()->json(['error' => 'invalid_aud', 'message' => 'aud debe ser v|t|g|s|d'], 422);
        }

        $this->validateOptions($request);

        $extra = array_filter([
            'time'     => $request->query('time'),
            'width'    => $request->query('width'),
            'height'   => $request->query('height'),
            'fit_mode' => $request->query('fit_mode'),
            'playback_restriction_id' => $request->query('playback_restriction_id'),
        ], function ($v) { return $v !== null && $v !== ''; });

        // Mux espera números en time/width/height, no strings.
        foreach (['time', 'width', 'height'] as $numericClaim) {
            if (isset($extra[$numericClaim]) && is_numeric($extra[$numericClaim])) {
                $extra[$numericClaim] = $extra[$numericClaim] + 0;
            }
        }

        $local = $this->refreshLocalIfNeeded($this->findLocal($id));
        $expiresIn = $this->expiresIn($request, $local);

        if ($local !== null && $local->status === 'deleted') {
            return response()->json([
                'error'   => 'asset_deleted',
                'message' => 'El asset fue eliminado en Mux; su Playback ID ya no se puede reproducir.',
            ], 410);
        }

        $playbackId = $local !== null ? ($local->playback_id ?: null) : $id;
        $policy     = $local !== null ? $local->playback_policy : null;

        if ($playbackId === null || ($local !== null && $local->status !== 'ready')) {
            return response()->json(['error' => 'playback_not_ready', 'message' => 'El vídeo todavía no está disponible para reproducir.'], 409);
        }

        try {
            $service = new MuxPlaybackService(config('mux'), $policy);
            if (!$service->isSigned()) {
                return response()->json([
                    'error'   => 'not_signed_policy',
                    'message' => 'La reproducción es pública para este asset; no se necesita token.',
                ], 200);
            }
            $token = $service->token($playbackId, $aud, $expiresIn, $extra);
        } catch (MuxNotConfiguredException $e) {
            return response()->json(['error' => 'mux_not_configured', 'message' => $e->getMessage()], 503);
        }

        return response()->json(['data' => [
            'playback_id' => $playbackId,
            'aud'         => $aud,
            'token'       => $token,
            'expires_in'  => $expiresIn,
        ]]);
    }

    /* ------------------------------ helpers ------------------------------ */

    /**
     * Si la referencia local aún no está lista (webhook retrasado o perdido,
     * típico en local), consulta el estado REAL del asset en Mux y sincroniza
     * la fila local. El playback se autocorrige; el vídeo sigue viviendo SOLO
     * en Mux (aquí no se almacena nada).
     */
    private function refreshLocalIfNeeded(?MuxAsset $local): ?MuxAsset
    {
        if ($local === null) {
            return null;
        }
        // Estados terminales: no se refrescan (no van a cambiar solos).
        if (in_array($local->status, ['deleted', 'errored', 'cancelled', 'canceled', 'timed_out'], true)) {
            return $local;
        }
        if ($local->status === 'ready' && $local->playback_id) {
            return $local;
        }
        if (!$local->asset_id && $local->upload_id) {
            try {
                $upload = $this->mux->getDirectUpload($local->upload_id);
                $normalized = $this->mux->normalizeUpload($upload);
                $local = $this->store->recordUpload($normalized, $local) ?: $local;
            } catch (\Throwable $e) {
                Log::warning('No se pudo refrescar el upload de Mux para playback: ' . $e->getMessage(), [
                    'upload_id'    => $local->upload_id,
                    'local_status' => $local->status,
                ]);
                return $local;
            }
        }
        if (!$local->asset_id) {
            return $local;
        }

        try {
            $asset = $this->mux->getAsset($local->asset_id);
            $synced = $this->store->recordAsset($this->mux->assetToFullArray($asset));
            return $synced->fresh() ?: $synced;
        } catch (\Throwable $e) {
            Log::warning('No se pudo refrescar el asset de Mux para playback: ' . $e->getMessage(), [
                'asset_id'     => $local->asset_id,
                'local_status' => $local->status,
            ]);
            return $local;
        }
    }

    private function validateOptions(Request $request): void
    {
        validator($request->query(), [
            'expires_in' => ['sometimes', 'integer', 'min:60', 'max:604800'],
            'time' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'width' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'height' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'fit_mode' => ['sometimes', 'nullable', 'string', 'in:preserve,stretch,crop,smartcrop,pad'],
            'playback_restriction_id' => ['sometimes', 'nullable', 'string', 'max:255'],
        ])->validate();
    }

    private function expiresIn(Request $request, ?MuxAsset $local): int
    {
        // Evitar que el valor por defecto corte vídeos de más de una hora.
        // Un expires_in explícito sigue siendo una decisión del cliente.
        $default = max(3600, (int) ceil($local !== null ? (float) $local->duration : 0) + 60);
        return max(60, min(604800, (int) $request->query('expires_in', $default)));
    }

    /**
     * Busca la referencia local por playback_id / asset_id / upload_id /
     * passthrough / id interno. Devuelve null si no está en BD (en ese caso
     * el llamador asume que `id` es un Playback ID crudo de Mux).
     */
    private function findLocal(string $id): ?MuxAsset
    {
        return MuxAsset::query()
            ->where(function ($query) use ($id) {
                $query->where('playback_id', $id)
                    ->orWhere('asset_id', $id)
                    ->orWhere('upload_id', $id)
                    ->orWhere('passthrough', $id);
                if (ctype_digit($id)) {
                    $query->orWhere('id', (int) $id);
                }
            })
            ->orderByDesc('id')
            ->first();
    }
}
