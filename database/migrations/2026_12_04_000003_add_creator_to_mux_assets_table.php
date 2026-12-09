<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Relación usuario <-> vídeo.
 *
 * Cada vídeo que sube un usuario queda con su propio código que genera Mux
 * (upload_id / asset_id / playback_id) Y con el `creator_id` del usuario.
 * Aquí `creator_id` = id del usuario en la app que llama (p.ej.
 * crm_promolider_backend envía "crm_promolider_backend:user:123").
 * No se comparten bases de datos: el vínculo es por cadena.
 */
class AddCreatorToMuxAssetsTable extends Migration
{
    public function up()
    {
        Schema::table('mux_assets', function (Blueprint $table) {
            if (!Schema::hasColumn('mux_assets', 'creator_id')) {
                $table->string('creator_id')->nullable()->index();
            }
            if (!Schema::hasColumn('mux_assets', 'external_id')) {
                $table->string('external_id')->nullable()->index();
            }
            if (!Schema::hasColumn('mux_assets', 'source_app')) {
                $table->string('source_app')->nullable();
            }
        });
    }

    public function down()
    {
        Schema::table('mux_assets', function (Blueprint $table) {
            $table->dropColumn(['creator_id', 'external_id', 'source_app']);
        });
    }
}
