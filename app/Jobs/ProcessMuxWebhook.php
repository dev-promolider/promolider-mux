<?php

namespace App\Jobs;

use App\Services\Mux\MuxWebhookProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Procesa un evento de webhook de Mux en COLA (opt-in MUX_WEBHOOK_QUEUE=true).
 * La firma ya se verificó antes de despachar. Idempotente por id de evento.
 * Requiere un QUEUE_CONNECTION != sync + worker (`php artisan queue:work`).
 */
class ProcessMuxWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Reintentos si el procesamiento falla. */
    public $tries = 3;

    /** Backoff entre reintentos (segundos). */
    public $backoff = [5, 30, 120];

    /** @var array<string,mixed> */
    public $event;

    /**
     * @param array<string,mixed> $event
     */
    public function __construct(array $event)
    {
        $this->event = $event;
    }

    public function handle(MuxWebhookProcessor $processor): void
    {
        $processor->process($this->event);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('ProcessMuxWebhook failed', [
            'type'  => $this->event['type'] ?? null,
            'id'    => $this->event['id'] ?? null,
            'error' => $exception->getMessage(),
        ]);
    }
}
