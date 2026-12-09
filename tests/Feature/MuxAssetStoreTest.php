<?php

namespace Tests\Feature;

use App\Models\MuxAsset;
use App\Services\Mux\MuxAssetStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MuxAssetStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_reused_passthrough_does_not_replace_another_asset(): void
    {
        $store = app(MuxAssetStore::class);
        $first = $store->recordAsset([
            'id' => 'asset-a', 'upload_id' => 'upload-a', 'passthrough' => 'lesson-1', 'status' => 'ready',
            'playback_ids' => [['id' => 'playback-a', 'policy' => 'signed']],
        ]);
        $second = $store->recordAsset([
            'id' => 'asset-b', 'upload_id' => 'upload-b', 'passthrough' => 'lesson-1', 'status' => 'ready',
            'playback_ids' => [['id' => 'playback-b', 'policy' => 'signed']],
        ]);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('asset-a', $first->fresh()->asset_id);
        $this->assertSame('playback-a', $first->fresh()->playback_id);
        $this->assertSame(2, MuxAsset::count());
    }

    public function test_passthrough_cannot_take_another_uploads_reservation(): void
    {
        $reservation = MuxAsset::create(['upload_id' => 'upload-a', 'passthrough' => 'lesson-1']);

        $asset = app(MuxAssetStore::class)->recordAsset([
            'id' => 'asset-b', 'upload_id' => 'upload-b', 'passthrough' => 'lesson-1', 'status' => 'ready',
        ]);

        $this->assertNotSame($reservation->id, $asset->id);
        $this->assertNull($reservation->fresh()->asset_id);
        $this->assertSame('upload-a', $reservation->fresh()->upload_id);
    }

    public function test_unique_pending_reservation_can_be_correlated_by_passthrough(): void
    {
        $reservation = MuxAsset::create(['upload_id' => 'upload-a', 'passthrough' => 'lesson-1']);

        $asset = app(MuxAssetStore::class)->recordAsset([
            'id' => 'asset-a', 'passthrough' => 'lesson-1', 'status' => 'ready',
        ]);

        $this->assertSame($reservation->id, $asset->id);
        $this->assertSame('upload-a', $asset->upload_id);
    }

    public function test_ambiguous_passthrough_does_not_choose_an_arbitrary_reservation(): void
    {
        MuxAsset::create(['upload_id' => 'upload-a', 'passthrough' => 'lesson-1']);
        MuxAsset::create(['upload_id' => 'upload-b', 'passthrough' => 'lesson-1']);

        $asset = app(MuxAssetStore::class)->recordAsset([
            'id' => 'asset-c', 'passthrough' => 'lesson-1', 'status' => 'ready',
        ]);

        $this->assertNull($asset->upload_id);
        $this->assertSame(3, MuxAsset::count());
    }

    public function test_fresh_empty_playback_ids_clears_a_revoked_playback_id(): void
    {
        $store = app(MuxAssetStore::class);
        $asset = $store->recordAsset([
            'id' => 'asset-a', 'status' => 'ready',
            'playback_ids' => [['id' => 'playback-a', 'policy' => 'signed']],
        ]);

        $store->recordAsset(['id' => 'asset-a', 'status' => 'ready', 'playback_ids' => []]);

        $this->assertNull($asset->fresh()->playback_id);
        $this->assertSame([], $asset->fresh()->playback_ids);
    }

    public function test_late_created_event_does_not_erase_ready_playback_metadata(): void
    {
        $store = app(MuxAssetStore::class);
        $ids = [['id' => 'playback-a', 'policy' => 'signed']];
        $asset = $store->recordAsset(['id' => 'asset-a', 'status' => 'ready', 'playback_ids' => $ids]);

        $store->recordAsset(['id' => 'asset-a', 'status' => 'preparing', 'playback_ids' => []]);

        $this->assertSame('ready', $asset->fresh()->status);
        $this->assertSame('playback-a', $asset->fresh()->playback_id);
        $this->assertSame($ids, $asset->fresh()->playback_ids);
    }

    public function test_partial_asset_payload_preserves_playback_id(): void
    {
        $store = app(MuxAssetStore::class);
        $asset = $store->recordAsset([
            'id' => 'asset-a', 'status' => 'ready',
            'playback_ids' => [['id' => 'playback-a', 'policy' => 'signed']],
        ]);

        $store->recordAsset(['id' => 'asset-a', 'status' => 'ready', 'duration' => 15]);

        $this->assertSame('playback-a', $asset->fresh()->playback_id);
    }
}
