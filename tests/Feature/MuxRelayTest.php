<?php

namespace Tests\Feature;

use App\Models\MuxAsset;
use App\Services\Mux\MuxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Mockery;
use MuxPhp\Models\Upload;
use Tests\TestCase;

class MuxRelayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mux.api_auth' => 'none']);
    }

    public function test_relay_validates_playback_policy(): void
    {
        $this->post('/api/v1/mux/videos', [
            'video' => UploadedFile::fake()->create('clase.mp4', 10, 'video/mp4'),
            'playback_policy' => 'invalid-policy',
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_relay_rejects_a_pdf_before_contacting_mux(): void
    {
        $mux = Mockery::mock(MuxService::class);
        $mux->shouldNotReceive('createDirectUpload');
        $this->app->instance(MuxService::class, $mux);

        $this->post('/api/v1/mux/videos', [
            'video' => UploadedFile::fake()->create('document.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('video');
        $this->assertDatabaseCount('mux_assets', 0);
    }

    public function test_relay_rejects_external_metadata_longer_than_mux_supports(): void
    {
        $mux = Mockery::mock(MuxService::class);
        $mux->shouldNotReceive('createDirectUpload');
        $this->app->instance(MuxService::class, $mux);

        $this->post('/api/v1/mux/videos', [
            'video' => UploadedFile::fake()->create('clase.mp4', 10, 'video/mp4'),
            'external_id' => str_repeat('ñ', 129),
            'playback_policy' => 'signed',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('external_id');
    }

    public function test_relay_preserves_long_passthrough_without_sending_invalid_mux_metadata(): void
    {
        $passthrough = str_repeat('ñ', 200);
        $mux = Mockery::mock(MuxService::class, [[]])->makePartial();
        $mux->shouldReceive('createDirectUpload')->once()->with(Mockery::on(function ($options) use ($passthrough) {
            return $options['passthrough'] === $passthrough
                && $options['meta'] === ['title' => 'Mi clase', 'creator_id' => 'crm:user:123'];
        }))->andReturn(new Upload([
            'id' => 'upload-long-passthrough', 'url' => 'https://mux.example/upload', 'status' => 'waiting',
        ]));
        $mux->shouldReceive('pushToUploadUrl')->once();
        $this->app->instance(MuxService::class, $mux);

        $this->post('/api/v1/mux/videos', [
            'video' => UploadedFile::fake()->create('clase.mp4', 10, 'video/mp4'),
            'title' => 'Mi clase',
            'creator_id' => 'crm:user:123',
            'source_app' => 'crm_promolider_backend',
            'passthrough' => $passthrough,
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertDatabaseHas('mux_assets', [
            'upload_id' => 'upload-long-passthrough', 'passthrough' => $passthrough,
            'external_id' => $passthrough, 'source_app' => 'crm_promolider_backend',
        ]);
    }

    public function test_relay_persists_reservation_before_pushing_bytes(): void
    {
        $upload = new Upload([
            'id' => 'up-relay-1',
            'url' => 'https://mux.example/upload/up-relay-1',
            'status' => 'waiting',
            'timeout' => 3600,
            'cors_origin' => '*',
            'test' => false,
        ]);

        $mux = Mockery::mock(MuxService::class);
        $mux->shouldReceive('defaultPlaybackPolicy')->andReturn('signed');
        $mux->shouldReceive('createDirectUpload')->once()->andReturn($upload);
        $mux->shouldReceive('normalizeUpload')->once()->andReturn([
            'id' => 'up-relay-1',
            'status' => 'waiting',
            'url' => 'https://mux.example/upload/up-relay-1',
            'timeout' => 3600,
            'cors_origin' => '*',
            'asset_id' => null,
            'test' => false,
            'error' => null,
        ]);
        $mux->shouldReceive('pushToUploadUrl')->once()->andReturnUsing(function () {
            if (!MuxAsset::query()->where('upload_id', 'up-relay-1')->exists()) {
                throw new \RuntimeException('La reserva debe existir antes del PUT a Mux');
            }
        });
        $this->app->instance(MuxService::class, $mux);

        $this->post('/api/v1/mux/videos', [
            'video' => UploadedFile::fake()->create('clase.mp4', 10, 'video/mp4'),
            'title' => 'Clase de prueba',
            'playback_policy' => 'public',
        ], ['Accept' => 'application/json'])
            ->assertStatus(201)
            ->assertJsonPath('data.id', 'up-relay-1');

        $local = MuxAsset::query()->where('upload_id', 'up-relay-1')->first();
        $this->assertNotNull($local);
        $this->assertSame('relay', $local->source);
        $this->assertSame('public', $local->playback_policy);
        $this->assertSame('waiting', $local->status);
    }
}
