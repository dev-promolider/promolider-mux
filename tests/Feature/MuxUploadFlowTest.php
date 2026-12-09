<?php

namespace Tests\Feature;

use App\Models\MuxAsset;
use App\Services\Mux\MuxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use MuxPhp\ApiException;
use MuxPhp\Models\Asset;
use MuxPhp\Models\PlaybackID;
use MuxPhp\Models\Upload;
use Tests\TestCase;

class MuxUploadFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mux.api_auth' => 'none']);
    }

    public function test_direct_upload_is_disabled_so_video_content_is_validated_by_relay(): void
    {
        $passthrough = str_repeat('ñ', 200);
        $mux = Mockery::mock(MuxService::class);
        $mux->shouldNotReceive('createDirectUpload');
        $this->app->instance(MuxService::class, $mux);

        $this->postJson('/api/v1/mux/uploads', ['passthrough' => $passthrough, 'meta' => ['title' => 'Mi clase']])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Las cargas directas están deshabilitadas. Envía el video al endpoint relay para validar el contenido antes de contactar Mux.');
        $this->assertDatabaseCount('mux_assets', 0);
    }

    public function test_confirmation_keeps_asset_id_when_asset_lookup_is_temporarily_unavailable(): void
    {
        MuxAsset::create(['upload_id' => 'upload-confirm', 'status' => 'waiting']);
        $mux = Mockery::mock(MuxService::class, [[]])->makePartial();
        $mux->shouldReceive('getDirectUpload')->once()->with('upload-confirm')
            ->andReturn(new Upload(['id' => 'upload-confirm', 'status' => 'asset_created', 'asset_id' => 'asset-confirm']));
        $mux->shouldReceive('getAsset')->once()->with('asset-confirm')->andThrow(new ApiException('Not ready', 404));
        $this->app->instance(MuxService::class, $mux);

        $this->postJson('/api/v1/mux/uploads/upload-confirm/confirm')->assertOk();
        $this->assertDatabaseHas('mux_assets', [
            'upload_id' => 'upload-confirm', 'asset_id' => 'asset-confirm',
            'status' => 'asset_created', 'confirmed' => true,
        ]);
    }

    public function test_upload_polling_reports_terminal_states_without_webhooks(): void
    {
        $mux = Mockery::mock(MuxService::class, [[]])->makePartial();
        $this->app->instance(MuxService::class, $mux);

        foreach (['errored', 'cancelled', 'timed_out'] as $status) {
            $uploadId = 'upload-' . $status;
            MuxAsset::create(['upload_id' => $uploadId, 'status' => 'waiting']);
            $mux->shouldReceive('getDirectUpload')->once()->with($uploadId)
                ->andReturn(new Upload(['id' => $uploadId, 'status' => $status]));

            $this->getJson('/api/v1/mux/uploads/' . $uploadId)->assertOk()
                ->assertJsonPath('local.status', $status);
            $this->assertDatabaseHas('mux_assets', ['upload_id' => $uploadId, 'status' => $status]);
        }
    }

    public function test_upload_polling_keeps_asset_id_during_temporary_asset_lookup_failure(): void
    {
        MuxAsset::create(['upload_id' => 'upload-poll', 'status' => 'waiting']);
        $mux = Mockery::mock(MuxService::class, [[]])->makePartial();
        $mux->shouldReceive('getDirectUpload')->once()->with('upload-poll')
            ->andReturn(new Upload(['id' => 'upload-poll', 'status' => 'asset_created', 'asset_id' => 'asset-poll']));
        $mux->shouldReceive('getAsset')->once()->with('asset-poll')->andThrow(new ApiException('Not ready', 404));
        $this->app->instance(MuxService::class, $mux);

        $this->getJson('/api/v1/mux/uploads/upload-poll')->assertOk()
            ->assertJsonPath('local.status', 'asset_created')->assertJsonPath('local.asset_id', 'asset-poll');
        $this->assertDatabaseHas('mux_assets', [
            'upload_id' => 'upload-poll', 'asset_id' => 'asset-poll', 'status' => 'asset_created',
        ]);
    }

    public function test_confirmation_does_not_offer_playback_while_asset_is_preparing(): void
    {
        MuxAsset::create(['upload_id' => 'upload-preparing', 'status' => 'waiting']);
        $mux = Mockery::mock(MuxService::class, [[]])->makePartial();
        $mux->shouldReceive('getDirectUpload')->once()->andReturn(new Upload([
            'id' => 'upload-preparing', 'status' => 'asset_created', 'asset_id' => 'asset-preparing',
        ]));
        $mux->shouldReceive('getAsset')->once()->andReturn(new Asset([
            'id' => 'asset-preparing', 'status' => 'preparing', 'upload_id' => 'upload-preparing',
            'playback_ids' => [new PlaybackID(['id' => 'playback-preparing', 'policy' => 'public'])],
        ]));
        $this->app->instance(MuxService::class, $mux);

        $this->postJson('/api/v1/mux/uploads/upload-preparing/confirm')->assertOk()
            ->assertJsonPath('playback', null)->assertJsonPath('local.status', 'preparing');
    }

    public function test_confirmation_merges_an_early_deleted_asset_with_its_reservation(): void
    {
        $reservation = MuxAsset::create(['upload_id' => 'upload-deleted', 'status' => 'waiting']);
        MuxAsset::create(['asset_id' => 'asset-deleted', 'status' => 'deleted']);
        $mux = Mockery::mock(MuxService::class, [[]])->makePartial();
        $mux->shouldReceive('getDirectUpload')->once()->andReturn(new Upload([
            'id' => 'upload-deleted', 'status' => 'asset_created', 'asset_id' => 'asset-deleted',
        ]));
        $mux->shouldReceive('getAsset')->once()->andThrow(new ApiException('Deleted', 404));
        $this->app->instance(MuxService::class, $mux);

        $this->postJson('/api/v1/mux/uploads/upload-deleted/confirm')->assertOk()
            ->assertJsonPath('playback', null);
        $this->assertDatabaseCount('mux_assets', 1);
        $this->assertDatabaseHas('mux_assets', [
            'id' => $reservation->id, 'asset_id' => 'asset-deleted',
            'upload_id' => 'upload-deleted', 'status' => 'deleted',
        ]);
        $this->getJson('/api/v1/mux/playback/upload-deleted')->assertStatus(410);
    }
}
