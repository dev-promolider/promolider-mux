<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guarda TODA la metadata necesaria para reproducción posterior.
 * `mux_asset` = asset COMPLETO tal cual lo entrega Mux (JSON, sin vídeo).
 * (`meta` ya existe desde la migración original; no se re-añade.)
 */
class AddFullMetadataToMuxAssetsTable extends Migration
{
    public function up()
    {
        Schema::table('mux_assets', function (Blueprint $table) {
            $table->json('mux_asset')->nullable();         // asset completo raw de Mux
            $table->json('playback_ids')->nullable();      // [{id,policy,drm_configuration_id}]
            $table->json('tracks')->nullable();            // pistas audio/video/text
            $table->json('static_renditions')->nullable(); // MP4 estáticos
            $table->string('mp4_support')->nullable();
            $table->string('video_quality')->nullable();
            $table->string('resolution_tier')->nullable();
            $table->string('max_resolution_tier')->nullable();
            $table->string('max_stored_frame_rate')->nullable();
        });
    }

    public function down()
    {
        Schema::table('mux_assets', function (Blueprint $table) {
            $table->dropColumn([
                'mux_asset', 'playback_ids', 'tracks', 'static_renditions',
                'mp4_support', 'video_quality', 'resolution_tier',
                'max_resolution_tier', 'max_stored_frame_rate',
            ]);
        });
    }
}
