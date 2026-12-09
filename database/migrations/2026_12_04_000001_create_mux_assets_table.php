<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMuxAssetsTable extends Migration
{
    public function up()
    {
        Schema::create('mux_assets', function (Blueprint $table) {
            $table->id();

            // Estado del flujo de subida
            $table->string('upload_id')->nullable()->unique();     // Direct Upload id (Mux)
            $table->string('asset_id')->nullable()->unique();      // Asset id (Mux)
            $table->string('playback_id')->nullable()->index();    // Playback id (Mux)
            $table->string('playback_policy')->default('signed');  // public | signed

            // status: reservation | waiting | asset_created | preparing | ready |
            //         errored | cancelled | timed_out | deleted | processing
            $table->string('status')->default('reservation')->index();

            $table->string('passthrough')->nullable();             // id interno (<=255)
            $table->string('source')->default('direct');           // direct | relay | api
            $table->boolean('test')->default(false);

            $table->float('duration')->nullable();
            $table->string('aspect_ratio')->nullable();
            $table->string('max_stored_resolution')->nullable();
            $table->json('meta')->nullable();
            $table->json('mux_payload')->nullable();               // último payload relevante (sin vídeo)
            $table->text('error')->nullable();

            // Reserva de cache entre "solicitar" y "confirmar" subida
            $table->timestamp('reserved_until')->nullable();
            $table->boolean('confirmed')->default(false);

            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('mux_assets');
    }
}
