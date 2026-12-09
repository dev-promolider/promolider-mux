<?php

namespace App\Http\Controllers\Api\V1\Mux;

use App\Http\Controllers\Controller;
use App\Models\MuxAsset;
use App\Services\Mux\MuxAssetStore;
use App\Services\Mux\MuxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MuxPhp\ApiException;

/**
 * Gestión de Assets de Mux. Solo se manipulan referencias; el vídeo nunca
 * se almacena localmente. Borrar un asset lo elimina DE MUX (no hay copia propia).
 */
class MuxAssetController extends Controller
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

    /** GET /api/v1/mux/assets  (referencias locales) */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->query('per_page', 25)));
        $query   = MuxAsset::query()->orderByDesc('id');

        // Filtrar por usuario / referencia (relación usuario <-> vídeo).
        if ($request->filled('creator_id')) {
            $query->where('creator_id', $request->query('creator_id'));
        }
        if ($request->filled('external_id')) {
            $query->where('external_id', $request->query('external_id'));
        }
        if ($request->filled('passthrough')) {
            $query->where('passthrough', $request->query('passthrough'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json($query->paginate($perPage));
    }

    /**
     * GET /api/v1/mux/creators/{creatorId}/assets
     * Todos los vídeos de un usuario (creator_id enviado al crear la subida).
     */
    public function creatorAssets(Request $request, string $creatorId): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->query('per_page', 25)));
        $query   = MuxAsset::query()->where('creator_id', $creatorId)->orderByDesc('id');
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        return response()->json($query->paginate($perPage));
    }

    /** GET /api/v1/mux/assets/{asset}  (refresca desde Mux) */
    public function show(string $asset): JsonResponse
    {
        $local = $this->findLocal($asset);

        if ($local !== null && !$local->asset_id && $local->upload_id && $local->status !== 'deleted') {
            try {
                $muxUpload = $this->mux->getDirectUpload($local->upload_id);
                $local = $this->store->recordUpload($this->mux->normalizeUpload($muxUpload), $local) ?: $local;
            } catch (ApiException $e) {
                // Continuar con el estado local si falla la consulta temporal del upload.
            }
        }

        $muxAssetId = $local ? ($local->asset_id ?: null) : $asset;

        $payload = ['local' => $local ? $local->toArray() : null, 'mux' => null];

        if ($local !== null && $local->status === 'deleted') {
            return response()->json(['data' => $payload]);
        }

        if ($muxAssetId !== null) {
            try {
                $muxAssetObj = $this->mux->getAsset($muxAssetId);
                $muxAsset = $this->mux->normalizeAsset($muxAssetObj);
                $payload['mux'] = $muxAsset;
                // sincronizar local con TODA la metadata (raw completo) de Mux
                $local = $this->store->recordAsset($this->mux->assetToFullArray($muxAssetObj));
                $payload['local'] = $local->toArray();
            } catch (ApiException $e) {
                return response()->json(['error' => 'mux_api_error', 'message' => $e->getMessage()], 502);
            }
        }

        return response()->json(['data' => $payload]);
    }

    /** DELETE /api/v1/mux/assets/{asset}  (borra en Mux + referencia local) */
    public function destroy(string $asset): JsonResponse
    {
        $local = $this->findLocal($asset);
        $muxAssetId = $local ? ($local->asset_id ?: null) : $asset;

        if ($local !== null && $muxAssetId === null) {
            return response()->json([
                'error' => 'asset_not_created',
                'message' => 'La subida todavía no tiene asset. Cancélala con DELETE /uploads/{upload}/cancel.',
            ], 409);
        }

        if ($muxAssetId !== null) {
            try {
                $this->mux->deleteAsset($muxAssetId);
            } catch (ApiException $e) {
                // Si no existe en Mux (404), igual limpiar local.
                if ($e->getCode() !== 404) {
                    return response()->json(['error' => 'mux_api_error', 'message' => $e->getMessage()], 502);
                }
            }
        }

        // Conservar la referencia borrada y la deduplicación de webhooks.
        // Mux puede volver a entregar un evento ready después del DELETE.
        $uploadId = $local ? $local->upload_id : null;
        $clearedReservation = false;

        $local = $this->store->markDeleted($muxAssetId);

        // Cache de reserva de subida (mux_upload_reservation:{upload_id|asset_id|id|passthrough})
        $reservationKeys = [];
        if ($uploadId) { $reservationKeys[] = $uploadId; }
        if ($muxAssetId) { $reservationKeys[] = $muxAssetId; }
        if ($local) {
            if ($local->asset_id) { $reservationKeys[] = $local->asset_id; }
            if ($local->passthrough) { $reservationKeys[] = $local->passthrough; }
            if ($local->id) { $reservationKeys[] = (string) $local->id; }
        }
        foreach (array_unique($reservationKeys) as $rk) {
            if (\Illuminate\Support\Facades\Cache::forget('mux_upload_reservation:' . $rk)) {
                $clearedReservation = true;
            }
        }

        return response()->json([
            'deleted' => true,
            'asset_id' => $muxAssetId,
            'upload_id' => $uploadId,
            'metadata' => [
                // La fila local NO se borra: se marca `deleted` para conservar
                // la deduplicación de eventos y bloquear la reproducción (410).
                'mux_asset_local_deleted' => 0,
                'mux_asset_local_marked_deleted' => $local !== null,
                'webhook_events_deleted' => 0,
                'upload_reservation_cleared' => $clearedReservation,
            ],
        ]);
    }

    private function findLocal(string $id): ?MuxAsset
    {
        return MuxAsset::query()
            ->where(function ($query) use ($id) {
                $query->where('asset_id', $id)
                    ->orWhere('upload_id', $id)
                    ->orWhere('passthrough', $id)
                    ->orWhere('playback_id', $id);
                if (ctype_digit($id)) {
                    $query->orWhere('id', (int) $id);
                }
            })
            ->orderByDesc('id')
            ->first();
    }
}
