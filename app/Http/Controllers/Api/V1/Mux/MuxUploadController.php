<?php

namespace App\Http\Controllers\Api\V1\Mux;

use App\Http\Controllers\Controller;
use App\Models\MuxAsset;
use App\Services\Mux\MuxAssetStore;
use App\Services\Mux\MuxPlaybackService;
use App\Services\Mux\MuxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use MuxPhp\ApiException;

/**
 * Gestión de subidas creadas por el relay. Las reservas directas están
 * deshabilitadas para permitir validar el contenido antes de contactar Mux.
 *
 * Flujo (Mux Direct Uploads + reserva entre solicitar y confirmar):
 *   1) POST /api/v1/mux/videos recibe y valida el archivo antes de reenviarlo.
 *   2) Este controller conserva lectura/confirmación de uploads legacy.
 */
class MuxUploadController extends Controller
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

    /* Las nuevas subidas deben usar relay para validar el contenido. */

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title'           => ['nullable', 'string', 'max:512'],
            'filename'        => ['nullable', 'string', 'max:512', 'regex:/\.(mp4|mov|m4v|avi|webm|mkv|wmv|flv|mpeg|mpg|3gp|ogv|ts|mxf)$/i'],
            'playback_policy' => ['nullable', 'in:public,signed'],
            'video_quality'   => ['nullable', 'in:basic,plus,premium'],
            'test'            => ['nullable', 'boolean'],
            'creator_id'      => ['nullable', 'string', 'max:128'],
            'external_id'     => ['nullable', 'string', 'max:128'],
            'passthrough'     => ['nullable', 'string', 'max:255'],
            'source_app'      => ['nullable', 'string', 'max:128'],
            'cors_origin'     => ['nullable', 'string', 'max:255'],
        ], [
            'filename.regex' => 'El archivo no es un video compatible. Formatos permitidos: MP4, MOV, M4V, AVI, WebM, MKV, WMV, FLV, MPEG, MPG, 3GP, OGV, TS o MXF.',
        ]);

        $passthrough = !empty($data['passthrough']) ? $data['passthrough'] : ('pv-' . \Illuminate\Support\Str::uuid()->toString());
        $policy      = $data['playback_policy'] ?? $this->mux->defaultPlaybackPolicy();
        $quality     = $data['video_quality'] ?? config('mux.video_quality', 'basic');
        $test        = (bool) ($data['test'] ?? config('mux.test_mode', false));

        $creatorId  = !empty($data['creator_id']) ? (string) $data['creator_id'] : null;
        $externalId = !empty($data['external_id']) ? (string) $data['external_id'] : null;
        $sourceApp  = !empty($data['source_app']) ? (string) $data['source_app'] : null;
        $muxExternalId = $externalId ?? (mb_strlen($passthrough, 'UTF-8') <= 128 ? $passthrough : null);

        $meta = array_filter([
            'title'       => $data['title'] ?? ($data['filename'] ?? null),
            'creator_id'  => $creatorId,
            'external_id' => $muxExternalId,
        ], function ($v) { return $v !== null; });

        try {
            $upload = $this->mux->createDirectUpload([
                'cors_origin'       => $data['cors_origin'] ?? '*',
                'passthrough'       => $passthrough,
                'test'              => $test,
                'playback_policies' => [$policy],
                'video_quality'     => $quality,
                'meta'              => $meta,
            ]);
        } catch (ApiException $e) {
            return $this->muxError($e);
        }

        $normalized = $this->mux->normalizeUpload($upload);
        $uploadId   = $normalized['id'];
        $ttl        = (int) config('mux.reservation_ttl', 86400);

        Cache::put($this->cacheKey($uploadId), [
            'upload_id'       => $uploadId,
            'passthrough'     => $passthrough,
            'playback_policy' => $policy,
            'source'          => 'direct',
            'confirmed'       => false,
            'created_at'      => now()->toIso8601String(),
        ], now()->addSeconds($ttl));

        $model = $this->store->recordReservation([
            'upload_id'       => $uploadId,
            'status'          => 'waiting',
            'playback_policy' => $policy,
            'passthrough'     => $passthrough,
            'source'          => 'direct',
            'test'            => $test,
            'mux_payload'     => $normalized,
            'creator_id'      => $creatorId,
            'external_id'     => $externalId,
            'source_app'      => $sourceApp,
            'title'           => $data['title'] ?? ($data['filename'] ?? null),
        ]);

        return response()->json([
            'data' => [
                'upload_id'       => $uploadId,
                'upload_url'      => $normalized['url'] ?? null,
                'status'          => $normalized['status'] ?? 'waiting',
                'playback_policy' => $policy,
                'passthrough'     => $passthrough,
                'reference_id'    => $model ? $model->id : null,
            ],
        ], 201);
    }

    /* 2) Estado de la subida --------------------------------------------- */

    public function show(string $upload): JsonResponse
    {
        try {
            $muxUpload = $this->mux->getDirectUpload($upload);
        } catch (ApiException $e) {
            return $this->muxError($e);
        }

        $normalized = $this->mux->normalizeUpload($muxUpload);
        $local      = MuxAsset::query()->where('upload_id', $upload)->first();
        // En local puede no llegar el webhook. Persistir también estados
        // terminales y asset_id antes de consultar el asset: el CRM consume
        // `local`, y de otro modo mantendría `waiting` indefinidamente.
        $local = $this->store->recordUpload($normalized, $local);

        $payload = [
            'data' => $normalized,
            'local' => $local ? $this->localShape($local) : null,
        ];

        // Si ya hay asset, adjuntar info + reproducción.
        if (!empty($normalized['asset_id'])) {
            try {
                $muxAsset = $this->mux->getAsset($normalized['asset_id']);
                $asset = $this->mux->normalizeAsset($muxAsset);
                $local = $this->store->recordAsset($this->mux->assetToFullArray($muxAsset), $upload);
                $payload['asset'] = $asset;
                $payload['local'] = $this->localShape($local);
                $payload['playback'] = $local->status === 'ready'
                    ? $this->playbackFor($this->mux->assetToFullArray($muxAsset), $local->playback_policy)
                    : null;
            } catch (ApiException $e) {
                // El asset puede no estar listo todavía; no romper.
            }
        }

        return response()->json($payload);
    }

    /* 3) Confirmar subida ------------------------------------------------- */

    public function confirm(string $upload): JsonResponse
    {
        $key         = $this->cacheKey($upload);
        $reservation = Cache::get($key);

        // Si no está en cache (p.ej. cache perdido), reconstruir desde BD.
        if ($reservation === null) {
            $local = MuxAsset::query()->where('upload_id', $upload)->first();
            if ($local === null) {
                return response()->json([
                    'error' => 'reservation_not_found',
                    'message' => 'No hay reserva para esta subida. Usa un CACHE_DRIVER persistente '
                               . '(file/redis), no `array`, entre solicitar y confirmar.',
                ], 409);
            }
            $reservation = ['upload_id' => $upload, 'passthrough' => $local->passthrough, 'confirmed' => (bool) $local->confirmed];
        }

        try {
            $muxUpload = $this->mux->getDirectUpload($upload);
        } catch (ApiException $e) {
            return $this->muxError($e);
        }

        $normalized = $this->mux->normalizeUpload($muxUpload);
        $local      = MuxAsset::query()->where('upload_id', $upload)->first();

        // Aún no ha llegado el fichero: no es error.
        if ($normalized['status'] === 'waiting') {
            return response()->json([
                'status'  => 'waiting',
                'message' => 'Aún no se ha recibido el vídeo en Mux. Sube el fichero a upload_url (PUT) y vuelve a confirmar.',
                'data'    => $normalized,
            ], 202);
        }

        if (in_array($normalized['status'], ['errored', 'cancelled', 'timed_out'], true)) {
            $this->store->recordUpload($normalized, $local);
            return response()->json([
                'status'  => $normalized['status'],
                'message' => 'La subida no se completó.',
                'data'    => $normalized,
            ], 409);
        }

        // Conservar asset_id incluso si la consulta del asset falla temporalmente.
        $local = $this->store->recordUpload($normalized, $local);

        // status == 'asset_created'
        $result = ['data' => $normalized, 'asset' => null, 'playback' => null];

        if (!empty($normalized['asset_id'])) {
            try {
                $muxAssetObj = $this->mux->getAsset($normalized['asset_id']);
                $asset = $this->mux->normalizeAsset($muxAssetObj);   // respuesta limpia
                $full  = $this->mux->assetToFullArray($muxAssetObj); // metadata raw, sin vídeo
                $model = $this->store->recordAsset(
                    $full,
                    $upload,
                    $reservation['passthrough'] ?? null
                );
                $result['asset']    = $asset;
                $result['playback'] = $model->status === 'ready'
                    ? $this->playbackFor($full, $model->playback_policy)
                    : null;
                $result['local']    = $this->localShape($model);
            } catch (ApiException $e) {
                // Asset creado pero aún no consultable; igual marcar confirmado.
            }
        }

        // Marcar confirmado (cache + BD).
        $reservation['confirmed'] = true;
        Cache::put($key, $reservation, now()->addSeconds((int) config('mux.reservation_ttl', 86400)));

        $model = MuxAsset::query()->where('upload_id', $upload)->first();
        if ($model) {
            $model->confirmed = true;
            $model->status    = $model->status === 'waiting' ? 'asset_created' : $model->status;
            $model->save();
        }

        return response()->json(['status' => 'asset_created', 'message' => 'Subida confirmada.'] + $result, 200);
    }

    /* 4) Cancelar subida -------------------------------------------------- */

    public function cancel(string $upload): JsonResponse
    {
        try {
            $muxUpload = $this->mux->cancelDirectUpload($upload);
        } catch (ApiException $e) {
            return $this->muxError($e);
        }

        $normalized = $this->mux->normalizeUpload($muxUpload);
        $local = $this->store->markCancelled($upload);

        // El cache lo conservamos marcado cancelado un momento para trazabilidad.
        $key = $this->cacheKey($upload);
        $reservation = Cache::get($key);
        if (is_array($reservation)) {
            $reservation['confirmed'] = false;
            $reservation['cancelled'] = true;
            Cache::put($key, $reservation, now()->addHour());
        }

        return response()->json(['data' => $normalized, 'local' => $local ? $this->localShape($local) : null]);
    }

    /* ------------------------------ helpers ------------------------------ */

    private function cacheKey(string $uploadId): string
    {
        return 'mux_upload_reservation:' . $uploadId;
    }

    /**
     * @param array<string,mixed> $asset
     * @param string|null         $preferPolicy Política guardada en BD para el asset.
     * @return array<string,mixed>|null
     */
    private function playbackFor(array $asset, ?string $preferPolicy = null): ?array
    {
        if (($asset['status'] ?? null) !== 'ready') {
            return null;
        }

        $playbackIds = $asset['playback_ids'] ?? [];
        if (empty($playbackIds)) {
            return null;
        }

        // Preferir el playback ID cuya política coincide con la del asset.
        $selected = null;
        foreach ($playbackIds as $candidate) {
            if ($preferPolicy !== null && ($candidate['policy'] ?? null) === $preferPolicy) {
                $selected = $candidate;
                break;
            }
        }
        $selected = $selected ?: $playbackIds[0];

        $playbackId = $selected['id'] ?? null;
        $policy     = $selected['policy'] ?? $preferPolicy;

        if (!$playbackId) {
            return null;
        }

        try {
            // La política del asset manda (Mux falla con token en un ID público).
            $service = new MuxPlaybackService(config('mux'), $policy);
            $expiresIn = min(604800, max(3600, (int) ceil($asset['duration'] ?? 0) + 60));
            $urls    = $service->urlsFor($playbackId, $expiresIn, [], $service->staticMp4Filename($asset));
        } catch (\App\Exceptions\MuxNotConfiguredException $e) {
            return [
                'playback_id' => $playbackId,
                'status'      => $asset['status'] ?? null,
                'error'       => 'signed_playback_not_configured',
                'message'     => $e->getMessage(),
            ];
        }

        return ['playback_id' => $playbackId, 'status' => $asset['status'] ?? null, 'urls' => $urls];
    }

    /**
     * @return array<string,mixed>
     */
    private function localShape(MuxAsset $m): array
    {
        return [
            'id'            => $m->id,
            'upload_id'     => $m->upload_id,
            'asset_id'      => $m->asset_id,
            'playback_id'   => $m->playback_id,
            'playback_policy' => $m->playback_policy,
            'status'        => $m->status,
            'passthrough'   => $m->passthrough,
            'confirmed'     => (bool) $m->confirmed,
            'test'          => (bool) $m->test,
            'duration'      => $m->duration,
            'aspect_ratio'  => $m->aspect_ratio,
        ];
    }

    private function muxError(ApiException $e): JsonResponse
    {
        return response()->json([
            'error'   => 'mux_api_error',
            'message' => $e->getMessage(),
            'mux_code'=> $e->getCode(),
            // No exponer secretos ni cuerpos con credenciales.
        ], 502);
    }
}
