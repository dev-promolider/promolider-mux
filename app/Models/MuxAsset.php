<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Referencia local a un vídeo de Mux. NUNCA contiene el vídeo en sí,
 * solo metadata + identificadores (upload_id / asset_id / playback_id).
 */
class MuxAsset extends Model
{
    protected $table = 'mux_assets';

    protected $guarded = [];

    protected $casts = [
        'meta'        => 'array',
        'mux_payload' => 'array',
        // metadata completa para reproducción posterior (nunca el vídeo)
        'mux_asset'   => 'array',
        'playback_ids'=> 'array',
        'tracks'      => 'array',
        'static_renditions' => 'array',
        'test'        => 'boolean',
        'confirmed'   => 'boolean',
        'duration'    => 'float',
        'reserved_until' => 'datetime',
    ];

    public function scopeByAsset($query, string $assetId)
    {
        return $query->where('asset_id', $assetId);
    }

    public function scopeByUpload($query, string $uploadId)
    {
        return $query->where('upload_id', $uploadId);
    }

    public function scopeByPlayback($query, string $playbackId)
    {
        return $query->where('playback_id', $playbackId);
    }
}
