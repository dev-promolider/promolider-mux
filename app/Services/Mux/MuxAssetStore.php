<?php

namespace App\Services\Mux;

use App\Models\MuxAsset;
use Illuminate\Support\Facades\DB;

/**
 * Persistencia local de referencias a Mux. NUNCA guarda el vídeo.
 */
class MuxAssetStore
{
    public function recordReservation(array $attrs): MuxAsset
    {
        $uploadId = $attrs['upload_id'] ?? null;

        // La reserva puede llegar DESPUÉS de un webhook `video.upload.*`
        // (Mux no garantiza el orden). No hacer un INSERT ciego: si la fila
        // ya existe, completarla sin retroceder el estado.
        $model = $uploadId
            ? MuxAsset::query()->firstOrNew(['upload_id' => $uploadId])
            : new MuxAsset();

        if (isset($attrs['status'])) {
            $attrs['status'] = $this->mergeStatus((string) $attrs['status'], $model->status);
        }

        $model->fill($attrs);
        $model->save();

        return $model;
    }

    /**
     * @param array<string,mixed> $upload  Upload normalizado (MuxService::normalizeUpload)
     */
    public function recordUpload(array $upload, ?MuxAsset $existing = null, array $extra = []): MuxAsset
    {
        $model = $existing ?? MuxAsset::query()->firstOrNew(['upload_id' => $upload['id'] ?? null]);

        if (!empty($upload['asset_id']) && MuxAsset::query()
            ->where('asset_id', $upload['asset_id'])->where('status', 'deleted')
            ->whereNull('upload_id')->exists()) {
            // La confirmación HTTP también puede descubrir a qué reserva
            // pertenece un deleted recibido antes que asset_created.
            $model = $this->recordAsset([
                'id' => $upload['asset_id'],
                'upload_id' => $upload['id'] ?? $model->upload_id,
                'status' => $upload['status'] ?? null,
            ]);
        }

        $model->fill(array_merge([
            'upload_id' => $upload['id'] ?? $model->upload_id,
            'status'    => $this->mergeStatus($upload['status'] ?? null, $model->status),
            'test'      => (bool) ($upload['test'] ?? $model->test ?? false),
            'mux_payload' => $upload,
        ], $extra));

        if (!empty($upload['asset_id'])) {
            $model->asset_id = $upload['asset_id'];
        }
        if (!empty($upload['error'])) {
            $model->error = json_encode($upload['error']);
        }

        $model->save();
        return $model;
    }

    /**
     * @param array<string,mixed> $asset  Asset normalizado (MuxService::normalizeAsset) o payload crudo de webhook
     */
    public function recordAsset(array $asset, ?string $uploadId = null, ?string $passthrough = null): MuxAsset
    {
        return DB::transaction(function () use ($asset, $uploadId, $passthrough) {
            return $this->persistAsset($asset, $uploadId, $passthrough);
        });
    }

    private function persistAsset(array $asset, ?string $uploadId, ?string $passthrough): MuxAsset
    {
        $assetId = $asset['id'] ?? null;
        $uploadId = $uploadId ?? ($asset['upload_id'] ?? null);

        // Encontrar fila existente por asset_id, upload_id o passthrough.
        $query = MuxAsset::query()->lockForUpdate();
        $model = null;
        if ($assetId) {
            $model = (clone $query)->where('asset_id', $assetId)->first();
        }
        if ($uploadId) {
            $reservation = (clone $query)->where('upload_id', $uploadId)->first();
            if (!$model) {
                $model = $reservation;
            } elseif ($reservation && $reservation->id !== $model->id
                && $model->status === 'deleted' && !$model->upload_id && !$reservation->asset_id) {
                // Un deleted sin upload_id creó un tombstone independiente.
                // Un evento posterior revela la reserva a la que pertenece:
                // conservar su referencia local y fusionar el estado terminal.
                $reservation->status = 'deleted';
                if ($model->playback_id) {
                    $reservation->playback_id = $model->playback_id;
                    $reservation->playback_policy = $model->playback_policy;
                }
                $model->delete();
                $model = $reservation;
            }
        }
        if (!$model) {
            $passthrough = $passthrough ?? ($asset['passthrough'] ?? null);
            if ($passthrough) {
                // passthrough es una referencia del cliente, no una identidad
                // única de Mux. Solo correlacionar una reserva pendiente que
                // no pertenezca a otro upload ni a otro asset.
                $candidates = (clone $query)->where('passthrough', $passthrough)
                    ->whereNull('asset_id');
                if ($uploadId) {
                    $candidates->where(function ($query) use ($uploadId) {
                        $query->whereNull('upload_id')->orWhere('upload_id', $uploadId);
                    });
                }
                $matches = $candidates->limit(2)->get();
                if ($matches->count() === 1) {
                    $model = $matches->first();
                }
            }
        }
        $model = $model ?: new MuxAsset();

        $status = $this->mergeStatus($asset['status'] ?? null, $model->status);
        $olderSnapshot = isset($asset['status']) && $status !== $asset['status'];
        // Un snapshot vigente con [] significa que los IDs se revocaron.
        // Si el campo falta, conservarlo. Un created atrasado no debe borrar
        // los IDs recibidos con ready. Un tombstone puede completar sus IDs
        // para reconocer esas referencias, pero siempre mantiene deleted.
        $updatePlayback = isset($asset['playback_ids']) && is_array($asset['playback_ids'])
            && (!$olderSnapshot || ($model->status === 'deleted' && $model->playback_id === null));
        $playback = $updatePlayback ? $this->extractPlayback($asset, $model->playback_policy) : [];

        $model->fill([
            'asset_id'    => $assetId ?? $model->asset_id,
            'upload_id'   => $uploadId ?? ($asset['upload_id'] ?? null) ?? $model->upload_id,
            'playback_id' => $updatePlayback ? ($playback['id'] ?? null) : $model->playback_id,
            'playback_policy' => $playback['policy'] ?? $model->playback_policy ?? 'signed',
            'status'      => $status,
            'confirmed'   => (bool) ($model->confirmed || ($asset['status'] ?? null) === 'ready'),
            'passthrough' => $passthrough ?? ($asset['passthrough'] ?? null) ?? $model->passthrough,
            'test'        => (bool) ($asset['test'] ?? $model->test ?? false),
            'duration'    => isset($asset['duration']) ? (float) $asset['duration'] : $model->duration,
            'aspect_ratio'=> $asset['aspect_ratio'] ?? $model->aspect_ratio,
            'max_stored_resolution' => $asset['max_stored_resolution'] ?? $model->max_stored_resolution,
            'mux_payload' => $asset,
            // Metadata adicional para gestión y diagnóstico; no toda es
            // necesaria para reproducir mediante HLS.
            'mux_asset'   => $asset,                                  // completo, sin vídeo
            'playback_ids'=> $updatePlayback ? array_values($asset['playback_ids']) : ($model->playback_ids ?? null),
            'tracks'      => isset($asset['tracks']) && is_array($asset['tracks']) ? array_values($asset['tracks']) : ($model->tracks ?? null),
            'static_renditions' => $asset['static_renditions'] ?? ($model->static_renditions ?? null),
            'meta'        => $asset['meta'] ?? ($model->meta ?? null),
            // Relación usuario <-> vídeo (id de usuario de la app que llama).
            'creator_id'  => $this->creatorFrom($asset) ?? $model->creator_id,
            'external_id' => $this->externalFrom($asset) ?? $model->external_id,
            'source_app'  => $this->metaValue($asset, 'source_app') ?? $model->source_app,
            'mp4_support' => $asset['mp4_support'] ?? ($model->mp4_support ?? null),
            'video_quality'=> $asset['video_quality'] ?? ($asset['encoding_tier'] ?? ($model->video_quality ?? null)),
            'resolution_tier' => $asset['resolution_tier'] ?? ($model->resolution_tier ?? null),
            'max_resolution_tier' => $asset['max_resolution_tier'] ?? ($model->max_resolution_tier ?? null),
            'max_stored_frame_rate' => isset($asset['max_stored_frame_rate']) ? (string) $asset['max_stored_frame_rate'] : ($model->max_stored_frame_rate ?? null),
            'error'       => isset($asset['errors']) && $asset['errors'] ? json_encode($asset['errors']) : null,
        ]);

        $model->save();
        return $model;
    }

    public function markCancelled(string $uploadId): ?MuxAsset
    {
        $model = MuxAsset::query()->where('upload_id', $uploadId)->first();
        if ($model) {
            $model->status = $this->mergeStatus('cancelled', $model->status);
            $model->save();
        }
        return $model;
    }

    public function markDeleted(string $assetId): ?MuxAsset
    {
        // Guardar también el borrado de un asset desconocido: el webhook
        // deleted puede llegar antes que created/ready.
        return $this->recordAsset(['id' => $assetId, 'status' => 'deleted']);
    }

    /* ------------------------------ helpers ------------------------------ */

    /**
     * creator_id del usuario: raíz del asset, meta.creator_id o meta.crm_user_id.
     */
    private function creatorFrom(array $asset): ?string
    {
        if (!empty($asset['creator_id'])) {
            return (string) $asset['creator_id'];
        }
        return $this->metaValue($asset, 'creator_id') ?? $this->metaValue($asset, 'crm_user_id');
    }

    private function externalFrom(array $asset): ?string
    {
        if (!empty($asset['external_id'])) {
            return (string) $asset['external_id'];
        }
        $meta = $this->metaValue($asset, 'external_id');
        if ($meta !== null) {
            return $meta;
        }
        return !empty($asset['passthrough']) ? (string) $asset['passthrough'] : null;
    }

    private function metaValue(array $asset, string $key): ?string
    {
        $meta = $asset['meta'] ?? null;
        if (is_array($meta) && !empty($meta[$key])) {
            return (string) $meta[$key];
        }
        return null;
    }

    /**
     * @param array<string,mixed> $asset
     * @return array{id?:string,policy?:string}
     */
    private function extractPlayback(array $asset, ?string $preferPolicy): array
    {
        $ids = $asset['playback_ids'] ?? [];
        if (!is_array($ids) || empty($ids)) {
            return [];
        }

        // preferir policy actual
        foreach ($ids as $p) {
            if (($p['policy'] ?? null) === $preferPolicy) {
                return ['id' => $p['id'] ?? null, 'policy' => $p['policy'] ?? null];
            }
        }

        $first = $ids[0];
        return ['id' => $first['id'] ?? null, 'policy' => $first['policy'] ?? null];
    }

    /**
     * Evita retrocesos de estado cuando Mux entrega webhooks desordenados.
     * Ej.: un `video.asset.created` (preparing) que llega DESPUÉS de
     * `video.asset.ready` no debe volver a `preparing`, ni un
     * `video.upload.created` (waiting) debe pisar `asset_created`/`ready`.
     */
    public function mergeStatus(?string $incoming, ?string $current): string
    {
        $incoming = $incoming !== null ? trim($incoming) : '';
        $current  = $current !== null ? trim($current) : '';

        if ($incoming === '') {
            return $current !== '' ? $current : 'preparing';
        }
        if ($current === '') {
            return $incoming;
        }

        $rank = [
            'reservation'   => 0,
            'waiting'       => 1,
            'asset_created' => 2,
            'preparing'     => 3,
            'errored'       => 4,
            'cancelled'     => 4,
            'canceled'      => 4, // variante US tolerada
            'timed_out'     => 4,
            'ready'         => 5,
            'deleted'       => 6,
        ];

        $currentRank  = $rank[$current] ?? 0;
        $incomingRank = $rank[$incoming] ?? 0;

        return $incomingRank < $currentRank ? $current : $incoming;
    }
}
