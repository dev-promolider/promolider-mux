<?php

namespace Tests\Feature;

use App\Models\MuxAsset;
use App\Models\MuxWebhookEvent;
use App\Services\Mux\MuxService;
use App\Services\Mux\MuxWebhookProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use MuxPhp\Models\Asset;
use Tests\TestCase;

class MuxAssetLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mux.api_auth' => 'none', 'mux.delete_after_ready' => false]);
    }

    public function test_deletion_preserves_state_and_event_deduplication(): void
    {
        MuxAsset::create([
            'asset_id' => 'asset-delete', 'upload_id' => 'upload-delete',
            'playback_id' => 'playback-delete', 'playback_policy' => 'public', 'status' => 'ready',
        ]);
        $event = [
            'id' => 'event-ready', 'type' => 'video.asset.ready',
            'data' => ['id' => 'asset-delete', 'status' => 'ready', 'upload_id' => 'upload-delete',
                'playback_ids' => [['id' => 'playback-delete', 'policy' => 'public']]],
        ];
        MuxWebhookEvent::create(['id' => $event['id'], 'type' => $event['type'], 'payload' => $event]);
        Cache::put('mux_upload_reservation:upload-delete', ['confirmed' => true], 3600);
        $mux = Mockery::mock(MuxService::class);
        $mux->shouldReceive('deleteAsset')->once()->with('asset-delete');
        $this->app->instance(MuxService::class, $mux);

        $this->deleteJson('/api/v1/mux/assets/asset-delete')->assertOk()
            ->assertJsonPath('metadata.mux_asset_local_marked_deleted', true)
            ->assertJsonPath('metadata.webhook_events_deleted', 0);
        $this->assertFalse(Cache::has('mux_upload_reservation:upload-delete'));
        $this->assertFalse(app(MuxWebhookProcessor::class)->process($event));
        $event['id'] = 'event-late-ready';
        $this->assertTrue(app(MuxWebhookProcessor::class)->process($event));
        $this->assertDatabaseHas('mux_assets', ['asset_id' => 'asset-delete', 'status' => 'deleted']);
        $this->getJson('/api/v1/mux/playback/playback-delete')->assertStatus(410);
    }

    public function test_deleting_pending_upload_does_not_lose_its_reservation(): void
    {
        MuxAsset::create(['upload_id' => 'upload-pending', 'status' => 'waiting']);
        $this->app->instance(MuxService::class, Mockery::mock(MuxService::class));

        $this->deleteJson('/api/v1/mux/assets/upload-pending')->assertStatus(409);
        $this->assertDatabaseHas('mux_assets', ['upload_id' => 'upload-pending', 'status' => 'waiting']);
    }

    public function test_asset_refresh_returns_the_updated_local_snapshot(): void
    {
        MuxAsset::create(['asset_id' => 'asset-fresh', 'status' => 'preparing']);
        $asset = new Asset([
            'id' => 'asset-fresh', 'status' => 'ready',
            'playback_ids' => [new \MuxPhp\Models\PlaybackID(['id' => 'playback-fresh', 'policy' => 'public'])],
        ]);
        $mux = Mockery::mock(MuxService::class, [[]])->makePartial();
        $mux->shouldReceive('getAsset')->once()->with('asset-fresh')->andReturn($asset);
        $this->app->instance(MuxService::class, $mux);

        $this->getJson('/api/v1/mux/assets/asset-fresh')->assertOk()
            ->assertJsonPath('data.local.status', 'ready')
            ->assertJsonPath('data.local.playback_id', 'playback-fresh');
    }
}
