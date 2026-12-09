<?php

namespace Tests\Feature;

use App\Models\MuxAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MuxWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mux.webhook_secret' => self::SECRET,
            'mux.api_auth' => 'none',
            'mux.webhook_queue' => false,
            'mux.delete_after_ready' => false,
        ]);
    }

    public function test_503_when_webhook_secret_missing(): void
    {
        config(['mux.webhook_secret' => '']);
        $this->postJson('/api/v1/mux/webhook', ['type' => 'x'])->assertStatus(503);
    }

    public function test_401_when_signature_invalid(): void
    {
        $this->call('POST', '/api/v1/mux/webhook', [], [], [], ['HTTP_MUX_SIGNATURE' => 't=1,v1=bad'], '{}')
            ->assertStatus(401);
    }

    public function test_video_asset_ready_persists_playback(): void
    {
        $body = json_encode([
            'type' => 'video.asset.ready',
            'id'   => 'evt-1',
            'data' => [
                'id' => 'asset-1',
                'status' => 'ready',
                'duration' => 9.5,
                'aspect_ratio' => '16:9',
                'upload_id' => 'up-1',
                'passthrough' => 'clase-1',
                'playback_ids' => [['id' => 'pb-1', 'policy' => 'signed']],
            ],
        ]);

        $ts = (string) time();
        $sig = 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $body, self::SECRET);

        $this->call('POST', '/api/v1/mux/webhook', [], [], [], ['HTTP_MUX_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'], $body)
            ->assertStatus(200)->assertJson(['received' => true]);

        $asset = MuxAsset::where('asset_id', 'asset-1')->first();
        $this->assertNotNull($asset);
        $this->assertSame('ready', $asset->status);
        $this->assertSame('pb-1', $asset->playback_id);
        $this->assertSame('clase-1', $asset->passthrough);
        $this->assertTrue($asset->confirmed);

        // Idempotencia
        $this->call('POST', '/api/v1/mux/webhook', [], [], [], ['HTTP_MUX_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'], $body)
            ->assertStatus(200)->assertJson(['duplicate' => true]);
    }

    public function test_out_of_order_events_do_not_downgrade_ready(): void
    {
        $readyBody = json_encode([
            'type' => 'video.asset.ready',
            'id'   => 'evt-ready',
            'data' => [
                'id' => 'asset-1',
                'status' => 'ready',
                'upload_id' => 'up-1',
                'passthrough' => 'clase-1',
                'playback_ids' => [['id' => 'pb-1', 'policy' => 'signed']],
            ],
        ]);
        $this->postSigned($readyBody)->assertStatus(200);
        $this->assertSame('ready', MuxAsset::where('asset_id', 'asset-1')->first()->status);

        // Un video.asset.created (preparing) atrasado no debe pisar ready.
        $createdBody = json_encode([
            'type' => 'video.asset.created',
            'id'   => 'evt-created-late',
            'data' => [
                'id' => 'asset-1',
                'status' => 'preparing',
                'upload_id' => 'up-1',
                'playback_ids' => [['id' => 'pb-1', 'policy' => 'signed']],
            ],
        ]);
        $this->postSigned($createdBody)->assertStatus(200);
        $this->assertSame('ready', MuxAsset::where('asset_id', 'asset-1')->first()->status);

        // Un video.upload.created (waiting) atrasado tampoco.
        $uploadBody = json_encode([
            'type' => 'video.upload.created',
            'id'   => 'evt-upload-late',
            'data' => ['id' => 'up-1', 'status' => 'waiting'],
        ]);
        $this->postSigned($uploadBody)->assertStatus(200);
        $this->assertSame('ready', MuxAsset::where('upload_id', 'up-1')->first()->status);
    }

    public function test_deleted_does_not_resurrect_with_late_ready(): void
    {
        $deletedBody = json_encode([
            'type' => 'video.asset.deleted',
            'id'   => 'evt-deleted',
            'data' => ['id' => 'asset-del'],
        ]);
        $this->postSigned($deletedBody)->assertStatus(200);

        $this->assertDatabaseHas('mux_assets', [
            'asset_id' => 'asset-del',
            'status' => 'deleted',
        ]);

        $readyBody = json_encode([
            'type' => 'video.asset.ready',
            'id'   => 'evt-ready-late',
            'data' => [
                'id' => 'asset-del',
                'status' => 'ready',
                'upload_id' => 'up-del',
                'playback_ids' => [['id' => 'pb-del', 'policy' => 'signed']],
            ],
        ]);
        $this->postSigned($readyBody)->assertStatus(200);

        $this->assertSame('deleted', MuxAsset::where('asset_id', 'asset-del')->first()->status);
    }

    public function test_deleted_event_correlates_with_an_upload_reservation(): void
    {
        $reservation = MuxAsset::create(['upload_id' => 'up-del', 'status' => 'waiting']);

        $this->postSigned(json_encode([
            'id' => 'evt-reservation-deleted',
            'type' => 'video.asset.deleted',
            'data' => ['id' => 'asset-del', 'upload_id' => 'up-del'],
        ]))->assertStatus(200);

        $this->assertSame(1, MuxAsset::count());
        $this->assertSame('asset-del', $reservation->fresh()->asset_id);
        $this->assertSame('deleted', $reservation->fresh()->status);
    }

    public function test_late_ready_reconciles_a_deleted_tombstone_with_its_reservation(): void
    {
        $reservation = MuxAsset::create(['upload_id' => 'up-del', 'status' => 'waiting', 'source' => 'relay']);

        $this->postSigned(json_encode([
            'id' => 'evt-deleted-without-upload',
            'type' => 'video.asset.deleted',
            'data' => ['id' => 'asset-del'],
        ]))->assertStatus(200);
        $this->postSigned(json_encode([
            'id' => 'evt-ready-with-upload',
            'type' => 'video.asset.ready',
            'data' => [
                'id' => 'asset-del', 'upload_id' => 'up-del', 'status' => 'ready',
                'playback_ids' => [['id' => 'pb-del', 'policy' => 'signed']],
            ],
        ]))->assertStatus(200);

        $this->assertSame(1, MuxAsset::count());
        $this->assertSame('deleted', $reservation->fresh()->status);
        $this->assertSame('asset-del', $reservation->fresh()->asset_id);
        $this->assertSame('pb-del', $reservation->fresh()->playback_id);
        $this->assertSame('relay', $reservation->fresh()->source);
    }

    public function test_track_and_rendition_events_do_not_create_assets(): void
    {
        foreach (['video.asset.track.ready', 'video.asset.static_rendition.ready'] as $index => $type) {
            $this->postSigned(json_encode([
                'id' => 'evt-subevent-' . $index,
                'type' => $type,
                'data' => ['id' => 'child-' . $index, 'asset_id' => 'parent-asset', 'status' => 'ready'],
            ]))->assertStatus(200);
        }

        $this->assertSame(0, MuxAsset::count());
    }

    public function test_asset_updated_clears_revoked_playback_ids(): void
    {
        $asset = MuxAsset::create([
            'asset_id' => 'asset-revoked', 'status' => 'ready', 'playback_id' => 'playback-revoked',
            'playback_ids' => [['id' => 'playback-revoked', 'policy' => 'signed']],
        ]);

        $this->postSigned(json_encode([
            'id' => 'evt-revoked', 'type' => 'video.asset.updated',
            'data' => ['id' => 'asset-revoked', 'status' => 'ready', 'playback_ids' => []],
        ]))->assertStatus(200);

        $this->assertNull($asset->fresh()->playback_id);
        $this->assertSame([], $asset->fresh()->playback_ids);
    }

    public function test_upload_asset_created_reconciles_an_earlier_deletion(): void
    {
        $reservation = MuxAsset::create(['upload_id' => 'up-del', 'status' => 'waiting']);

        $this->postSigned(json_encode([
            'id' => 'evt-deleted-before-upload', 'type' => 'video.asset.deleted',
            'data' => ['id' => 'asset-del'],
        ]))->assertStatus(200);
        $this->postSigned(json_encode([
            'id' => 'evt-upload-created-late', 'type' => 'video.upload.asset_created',
            'data' => ['id' => 'up-del', 'asset_id' => 'asset-del', 'status' => 'asset_created'],
        ]))->assertStatus(200);

        $this->assertSame(1, MuxAsset::count());
        $this->assertSame('deleted', $reservation->fresh()->status);
        $this->assertSame('asset-del', $reservation->fresh()->asset_id);
    }

    private function postSigned(string $body)
    {
        $ts = (string) time();
        $sig = 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $body, self::SECRET);

        return $this->call(
            'POST',
            '/api/v1/mux/webhook',
            [],
            [],
            [],
            ['HTTP_MUX_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'],
            $body
        );
    }

    public function test_direct_upload_endpoint_is_disabled(): void
    {
        $this->postJson('/api/v1/mux/uploads')->assertUnprocessable();
    }
}
