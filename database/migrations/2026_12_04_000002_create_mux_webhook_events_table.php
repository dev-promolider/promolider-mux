<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMuxWebhookEventsTable extends Migration
{
    public function up()
    {
        Schema::create('mux_webhook_events', function (Blueprint $table) {
            $table->string('id')->primary();   // id del evento Mux (dedupe)
            $table->string('type')->nullable()->index();
            $table->json('payload')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('mux_webhook_events');
    }
}
