<?php

namespace App\Http\Controllers\Api\V1\Mux;

use App\Http\Controllers\Controller;
use App\Services\Mux\MuxAssetStore;
use App\Services\Mux\MuxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use MuxPhp\ApiException;

/**
 * Server-side RELAY con validación del contenido antes de enviarlo a Mux.
 *
 * El cliente envía el vídeo UNA vez a este endpoint. El microservicio:
 *   - lo recibe en un fichero temporal de PHP,
 *   - crea una Direct Upload en Mux,
 *   - reenvía los bytes DE INMEDIATO (PUT) a Mux,
 *   - NO guarda copia alguna (no usa ->store(), no escribe en storage/,
 *     no conserva el temporal; PHP limpia el temporal al terminar).
 *
 * Las nuevas subidas directas están deshabilitadas para mantener esta validación.
 */
class MuxVideoController extends Controller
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

    public function relay(Request $request): JsonResponse
    {
        $rules = [
            'video'           => ['required', 'file', 'mimes:mp4,mov,m4v,avi,webm,mkv,wmv,flv,mpeg,mpg,3gp,ogv,ts,mxf'],
            'title'           => ['nullable', 'string', 'max:512'],
            'playback_policy' => ['nullable', 'in:public,signed'],
            'video_quality'   => ['nullable', 'in:basic,plus,premium'],
            'test'            => ['nullable', 'boolean'],
            // Relación usuario <-> vídeo (id del usuario en la app que llama).
            'creator_id'      => ['nullable', 'string', 'max:128'],
            'external_id'     => ['nullable', 'string', 'max:128'],
            'passthrough'     => ['nullable', 'string', 'max:255'],
            'source_app'      => ['nullable', 'string', 'max:128'],
        ];
        $maxKb = (int) config('mux.max_upload_kb', 0);
        if ($maxKb > 0) {
            $rules['video'][] = 'max:' . $maxKb;
        }
        $data = $request->validate($rules, [
            'video.mimes' => 'El archivo no es un video compatible. Formatos permitidos: MP4, MOV, M4V, AVI, WebM, MKV, WMV, FLV, MPEG, MPG, 3GP, OGV, TS o MXF.',
            'video.file' => 'Selecciona un archivo de video válido.',
        ]);

        $file = $request->file('video');
        if ($file === null || !$file->isValid()) {
            return response()->json(['error' => 'invalid_file', 'message' => 'Fichero de vídeo no válido.'], 422);
        }

        $originalName = $file->getClientOriginalName();
        $mimeType     = $file->getMimeType() ?: 'application/octet-stream';
        $tmpPath      = $file->getRealPath(); // temporal de PHP; NUNCA se copia ni persiste

        // passthrough: referencia interna propia. Si no se da, se genera.
        $passthrough = !empty($data['passthrough']) ? $data['passthrough'] : ('pv-' . Str::uuid()->toString());
        $policy      = $data['playback_policy'] ?? $this->mux->defaultPlaybackPolicy();
        $quality     = $data['video_quality'] ?? config('mux.video_quality', 'basic');
        $test        = (bool) ($data['test'] ?? config('mux.test_mode', false));

        // Relación usuario <-> vídeo (no PII sensible; ver doc de Mux meta).
        $creatorId = !empty($data['creator_id']) ? (string) $data['creator_id'] : null;
        $externalId = !empty($data['external_id']) ? (string) $data['external_id'] : null;
        $sourceApp  = !empty($data['source_app']) ? (string) $data['source_app'] : null;
        // Mux permite 255 caracteres en passthrough, pero solo 128 en
        // meta.external_id. Conservar íntegra la referencia larga en
        // passthrough y en la reserva local, sin copiarla a metadata inválida.
        $muxExternalId = $externalId ?? (mb_strlen($passthrough, 'UTF-8') <= 128 ? $passthrough : null);
        $meta = array_filter([
            'title'       => $data['title'] ?? $originalName, // sin PII
            'creator_id'  => $creatorId,
            'external_id' => $muxExternalId,
        ], function ($v) { return $v !== null; });

        try {
            // 1) crear Direct Upload en Mux
            $upload = $this->mux->createDirectUpload([
                'cors_origin'      => '*',
                'passthrough'      => $passthrough,
                'test'             => $test,
                'playback_policies'=> [$policy],
                'video_quality'    => $quality,
                'meta'             => $meta, // sin PII
            ]);
        } catch (ApiException $e) {
            return response()->json(['error' => 'mux_api_error', 'message' => $e->getMessage()], 502);
        }

        $normalized = $this->mux->normalizeUpload($upload);
        $uploadId   = $normalized['id'];
        $ttl        = (int) config('mux.reservation_ttl', 86400);

        // IMPORTANTE: persistir la reserva ANTES de hacer el PUT. Mux puede
        // entregar webhooks en cuanto recibe el fichero; si el webhook llega
        // antes de esta fila, el processor crearía el upload_id y el INSERT de
        // la reserva chocaría con la clave única (500).
        Cache::put('mux_upload_reservation:' . $uploadId, [
            'upload_id'       => $uploadId,
            'passthrough'     => $passthrough,
            'playback_policy' => $policy,
            'source'          => 'relay',
            'confirmed'       => false,
            'created_at'      => now()->toIso8601String(),
        ], now()->addSeconds($ttl));

        $model = $this->store->recordReservation([
            'upload_id'       => $uploadId,
            'status'          => 'waiting',
            'playback_policy' => $policy,
            'passthrough'     => $passthrough,
            'source'          => 'relay',
            'test'            => $test,
            'mux_payload'     => $normalized,
            'creator_id'      => $creatorId,
            'external_id'     => $externalId ?? $passthrough,
            'source_app'      => $sourceApp,
        ]);

        try {
            // 2) reenviar los bytes DE INMEDIATO a Mux (no se almacenan)
            $this->mux->pushToUploadUrl($upload->getUrl(), $tmpPath, $mimeType);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            // La reserva ya existe; no dejarla como `waiting` para siempre.
            $this->store->recordUpload(array_merge($normalized, [
                'status' => 'errored',
                'error'  => ['type' => 'relay_upload_failed', 'message' => $e->getMessage()],
            ]), $model);
            Cache::forget('mux_upload_reservation:' . $uploadId);

            return response()->json(['error' => 'mux_upload_failed', 'message' => $e->getMessage()], 502);
        } finally {
            // Garantía explícita: nada propio que limpiar; nunca se guardó copia.
            // PHP elimina el temporal del upload al terminar la petición.
        }

        return response()->json([
            'data' => $normalized,
            'note' => 'Vídeo reenviado de inmediato a Mux. NO se almacena copia local ni en este microservicio.',
            'next' => [
                'confirm' => url('/api/v1/mux/uploads/' . $uploadId . '/confirm'),
                'webhook' => url('/api/v1/mux/webhook'),
            ],
            'reference_id' => $model->id,
        ], 201);
    }
}
