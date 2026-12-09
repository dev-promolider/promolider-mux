<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MuxDatabaseQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_webhook_is_persisted_and_processed_by_database_queue(): void
    {
        config([
            'queue.default' => 'database',
            'mux.webhook_secret' => 'queue-test-secret',
            'mux.webhook_queue' => true,
            'mux.delete_after_ready' => false,
        ]);

        $body = json_encode([
            'id' => 'evt-database-queue',
            'type' => 'video.asset.ready',
            'data' => [
                'id' => 'asset-database-queue',
                'status' => 'ready',
                'playback_ids' => [['id' => 'pb-database-queue', 'policy' => 'public']],
            ],
        ]);
        $timestamp = (string) time();
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac(
            'sha256', $timestamp . '.' . $body, 'queue-test-secret'
        );

        $this->call('POST', '/api/v1/mux/webhook', [], [], [], [
            'HTTP_MUX_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk()->assertJson(['received' => true, 'queued' => true]);

        $this->assertDatabaseHas('jobs', ['queue' => 'default', 'attempts' => 0]);
        $this->assertDatabaseMissing('mux_assets', ['asset_id' => 'asset-database-queue']);

        $job = Queue::connection('database')->pop();
        $this->assertNotNull($job);
        $job->fire();

        $this->assertDatabaseHas('mux_assets', [
            'asset_id' => 'asset-database-queue',
            'playback_id' => 'pb-database-queue',
            'status' => 'ready',
        ]);
        $this->assertDatabaseHas('mux_webhook_events', ['id' => 'evt-database-queue']);
        $this->assertDatabaseCount('jobs', 0);
    }
}
