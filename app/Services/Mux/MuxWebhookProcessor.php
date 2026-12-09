<?php

namespace App\Services\Mux;

use App\Models\MuxAsset;
use App\Models\MuxWebhookEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Procesa un evento de webhook de Mux (ya con firma verificada).
 * Idempotente por `id`. Puede ejecutarse inline o en cola (ShouldQueue).
 */
class MuxWebhookProcessor
{
    /** @var MuxAssetStore */
    private $store;

    /** @var MuxService */
    private $mux;

    public function __construct(MuxAssetStore $store, MuxService $mux)
    {
        $this->store = $store;
        $this->mux   = $mux;
    }

    /**
     * @param array<string,mixed> $event
     * @return bool true si se procesó, false si era duplicado
     */
    public function process(array $event): bool
    {
        $type    = (string) ($event['type'] ?? '');
        $eventId = (string) ($event['id'] ?? '');
        $data    = is_array($event['data'] ?? null) ? $event['data'] : [];

        // Idempotencia rápida.
        if ($eventId !== '' && MuxWebhookEvent::query()->where('id', $eventId)->exists()) {
            return false;
        }

        $deleteAssetId = null;
        $processed     = true;

        try {
            DB::transaction(function () use ($eventId, $type, $event, $data, &$deleteAssetId, &$processed) {
                if ($eventId !== '') {
                    // `firstOrCreate` para no fallar por carrera de duplicados.
                    $record = MuxWebhookEvent::query()->firstOrCreate(
                        ['id' => $eventId],
                        ['type' => $type, 'payload' => $event, 'received_at' => now()]
                    );

                    // Otra entrega simultánea insertó el evento: no volver a
                    // aplicar efectos (borrado, cambios de estado, etc.).
                    if (!$record->wasRecentlyCreated) {
                        $processed = false;
                        return;
                    }
                }
                $deleteAssetId = $this->applyEvent($type, $data);
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // Carrera real de dos entregas simultáneas del mismo evento: la
            // otra petición insertó el id; para Mux es un duplicado correcto.
            if ($eventId !== '' && MuxWebhookEvent::query()->where('id', $eventId)->exists()) {
                return false;
            }
            throw $e;
        }

        if (!$processed) {
            return false;
        }

        // Llamada externa (API de Mux) FUERA de la transacción: si se hiciera
        // dentro y la transacción hiciera rollback, el asset estaría borrado
        // en Mux pero localmente seguiría como `ready`.
        if ($deleteAssetId !== null) {
            $this->maybeDeleteAfterReady($deleteAssetId);
        }

        return true;
    }

    /**
     * @return string|null asset_id que debe borrarse tras `ready` (opt-in)
     */
    private function applyEvent(string $type, array $data): ?string
    {
        $uploadId    = $data['upload_id'] ?? null;
        $passthrough = $data['passthrough'] ?? null;
        $assetId     = $data['id'] ?? null;

        switch ($type) {
            /* ----------------------------- Uploads ----------------------------- */
            case 'video.upload.created':
                $this->upsertUpload($data['id'] ?? null, 'waiting', $passthrough, $data);
                break;

            case 'video.upload.asset_created':
                $this->upsertUpload($data['id'] ?? null, 'asset_created', $passthrough, $data, $data['asset_id'] ?? null);
                break;

            case 'video.upload.errored':
                $this->upsertUpload($data['id'] ?? null, 'errored', $passthrough, $data);
                break;

            case 'video.upload.cancelled':   // Mux usa 'cancelled'
            case 'video.upload.canceled':    // tolerar variante US
                $this->upsertUpload($data['id'] ?? null, 'cancelled', $passthrough, $data);
                $this->store->markCancelled((string) ($data['id'] ?? ''));
                break;

            /* ------------------------------ Assets ------------------------------ */
            case 'video.asset.created':
            case 'video.asset.updated':
                $this->store->recordAsset($data, $uploadId, $passthrough);
                break;

            case 'video.asset.ready':
                // recordAsset ya aplica el estado `ready` con protección contra
                // retrocesos; no hace falta un UPDATE posterior.
                $this->store->recordAsset($data, $uploadId, $passthrough);
                return $assetId !== null ? (string) $assetId : null;

            case 'video.asset.errored':
                $this->store->recordAsset($data, $uploadId, $passthrough);
                break;

            case 'video.asset.deleted':
                if ($assetId) {
                    // Conservar el tombstone aunque aún no exista el asset;
                    // upload_id/passthrough permiten reutilizar su reserva.
                    $this->store->recordAsset(array_merge($data, ['status' => 'deleted']), $uploadId, $passthrough);
                }
                break;

            case 'video.asset.static_rendition.created':
            case 'video.asset.static_rendition.ready':
            case 'video.asset.static_rendition.skipped':
            case 'video.asset.static_rendition.deleted':
            case 'video.asset.static_rendition.errored':
            case 'video.asset.master.ready':
            case 'video.asset.master.preparing':
            case 'video.asset.master.deleted':
            case 'video.asset.master.errored':
            case 'video.asset.track.created':
            case 'video.asset.track.ready':
            case 'video.asset.track.errored':
            case 'video.asset.track.deleted':
                // Ack; estado refrescable vía GET /assets/{id}.
                break;

            default:
                // Mux envía muchos eventos; ignoramos los no relevantes con 200.
                break;
        }

        return null;
    }

    /**
     * Borrado automático tras video.asset.ready (opt-in MUX_DELETE_AFTER_READY).
     *
     * AVISO HONESTO: con esto activado, el asset se elimina en Mux tras estar
     * "ready", por lo que NO se podrá reproducir después. Es incompatible con
     * la reproducción posterior; usar solo si el objetivo es no conservar nada.
     * (Mux no permite reproducir sin almacenar; ver README §1.b.) Por eso NO
     * se borra un asset `test` (ya se autoborra a las 24h) y se hace best-effort.
     */
    private function maybeDeleteAfterReady(?string $assetId): void
    {
        if (!config('mux.delete_after_ready', false) || !$assetId) {
            return;
        }

        // No borrar test assets aquí; Mux los autoborra a las 24h.
        $local = MuxAsset::query()->where('asset_id', $assetId)->first();
        if ($local && $local->test) {
            return;
        }

        try {
            if ($this->mux->isConfigured()) {
                $this->mux->deleteAsset((string) $assetId);
                $this->store->markDeleted((string) $assetId);
            }
        } catch (\Throwable $e) {
            // best-effort; no romper la recepción del webhook.
            \Log::warning('Mux delete_after_ready failed', ['asset_id' => $assetId, 'error' => $e->getMessage()]);
        }
    }

    private function upsertUpload(?string $uploadId, string $status, ?string $passthrough, array $data, ?string $assetId = null): void
    {
        if (!$uploadId) {
            return;
        }

        $model = MuxAsset::query()->where('upload_id', $uploadId)->first();
        if ($assetId !== null && MuxAsset::query()->where('asset_id', $assetId)
            ->where('status', 'deleted')->whereNull('upload_id')->exists()) {
            // asset_created también puede revelar el upload de un borrado
            // recibido antes; fusionarlo antes de asignar la clave única.
            $model = $this->store->recordAsset([
                'id' => $assetId, 'upload_id' => $uploadId, 'status' => $status,
            ], $uploadId, $passthrough);
        }
        $model = $model ?: new MuxAsset(['upload_id' => $uploadId]);
        $model->upload_id = $uploadId;
        $model->status    = $this->store->mergeStatus($status, $model->status);
        if ($passthrough !== null) {
            $model->passthrough = $passthrough;
        }
        if ($assetId !== null) {
            $model->asset_id = $assetId;
        }
        $model->mux_payload = array_merge((array) $model->mux_payload, $data);
        $model->save();

        $key = 'mux_upload_reservation:' . $uploadId;
        $reservation = Cache::get($key);
        if (is_array($reservation)) {
            $reservation['status'] = $status;
            if ($assetId !== null) {
                $reservation['asset_id'] = $assetId;
            }
            Cache::put($key, $reservation, now()->addSeconds((int) config('mux.reservation_ttl', 86400)));
        }
    }
}
