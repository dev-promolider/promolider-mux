<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Registro de eventos de webhook de Mux para idempotencia
 * (Mux puede reenviar eventos duplicados).
 */
class MuxWebhookEvent extends Model
{
    protected $table = 'mux_webhook_events';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'payload'     => 'array',
        'received_at' => 'datetime',
    ];

    public $timestamps = true;
}
