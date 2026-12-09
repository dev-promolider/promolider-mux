<?php

namespace Tests\Feature;

use App\Models\MuxAsset;
use App\Services\Mux\MuxAssetStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La reserva local puede llegar después de un webhook `video.upload.*`
 * (Mux no garantiza el orden). No debe romper por la clave única de
 * upload_id ni hacer retroceder el estado.
 */
class MuxReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservation_after_webhook_row_does_not_fail_or_downgrade(): void
    {
        MuxAsset::create([
            'upload_id' => 'up-race',
            'status'    => 'asset_created',
            'passthrough' => 'pv-race',
        ]);

        $store = app(MuxAssetStore::class);

        $model = $store->recordReservation([
            'upload_id'       => 'up-race',
            'status'          => 'waiting',
            'playback_policy' => 'public',
            'passthrough'     => 'pv-race',
            'source'          => 'direct',
            'test'            => false,
        ]);

        $this->assertSame(1, MuxAsset::query()->where('upload_id', 'up-race')->count());
        $this->assertSame('asset_created', $model->status);
        $this->assertSame('public', $model->playback_policy);
    }

    public function test_repeated_reservation_is_idempotent(): void
    {
        $store = app(MuxAssetStore::class);
        $attrs = [
            'upload_id'       => 'up-repeat',
            'status'          => 'waiting',
            'playback_policy' => 'signed',
            'source'          => 'direct',
        ];

        $store->recordReservation($attrs);
        $model = $store->recordReservation($attrs);

        $this->assertSame(1, MuxAsset::query()->where('upload_id', 'up-repeat')->count());
        $this->assertSame('waiting', $model->status);
    }
}
