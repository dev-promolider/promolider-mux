<?php

namespace Tests\Feature;

use App\Models\MuxAsset;
use App\Services\Mux\MuxPlaybackService;
use App\Services\Mux\MuxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use MuxPhp\Models\Asset;
use MuxPhp\Models\PlaybackID;
use Tests\TestCase;

/**
 * La política de reproducción SIEMPRE debe ser la del asset (public/signed),
 * no la global. Mux falla si se envía ?token= a un playback ID público y
 * rechaza un playback ID firmado sin token.
 */
class MuxPlaybackPolicyTest extends TestCase
{
    use RefreshDatabase;

    /** @var string */
    private $privateKeyPem;

    protected function setUp(): void
    {
        parent::setUp();

        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($resource, $this->privateKeyPem);

        config([
            'mux.api_auth' => 'none',
            'mux.playback_policy' => 'signed',
            'mux.signing_key_id' => 'kid-test',
            'mux.signing_key_private_key' => base64_encode($this->privateKeyPem),
        ]);
    }

    public function test_public_asset_never_gets_token_even_if_env_is_signed(): void
    {
        MuxAsset::create([
            'upload_id' => 'up-public',
            'asset_id' => 'asset-public',
            'playback_id' => 'pb-public',
            'playback_policy' => 'public',
            'status' => 'ready',
        ]);

        $response = $this->getJson('/api/v1/mux/playback/pb-public')
            ->assertStatus(200)
            ->assertJsonPath('data.policy', 'public')
            ->assertJsonPath('data.tokens.video', null);

        $this->assertSame('https://stream.mux.com/pb-public.m3u8', $response->json('data.hls'));
        $this->assertStringNotContainsString('token=', $response->json('data.hls'));
        $this->assertStringNotContainsString('playback-token', $response->json('data.mux_player'));
        $this->assertStringContainsString('<mux-player', $response->json('data.embed_html'));
    }

    public function test_signed_asset_gets_token_even_if_env_is_public(): void
    {
        config(['mux.playback_policy' => 'public']);

        MuxAsset::create([
            'upload_id' => 'up-signed',
            'asset_id' => 'asset-signed',
            'playback_id' => 'pb-signed',
            'playback_policy' => 'signed',
            'status' => 'ready',
        ]);

        $response = $this->getJson('/api/v1/mux/playback/pb-signed')
            ->assertStatus(200)
            ->assertJsonPath('data.policy', 'signed');

        $this->assertNotNull($response->json('data.tokens.video'));
        $this->assertStringContainsString('?token=', $response->json('data.hls'));
    }

    public function test_token_endpoint_uses_asset_policy(): void
    {
        MuxAsset::create([
            'upload_id' => 'up-public-token',
            'asset_id' => 'asset-public-token',
            'playback_id' => 'pb-public-token',
            'playback_policy' => 'public',
            'status' => 'ready',
        ]);

        $this->getJson('/api/v1/mux/playback/pb-public-token/token')
            ->assertStatus(200)
            ->assertJsonPath('error', 'not_signed_policy');

        MuxAsset::create([
            'upload_id' => 'up-signed-token',
            'asset_id' => 'asset-signed-token',
            'playback_id' => 'pb-signed-token',
            'playback_policy' => 'signed',
            'status' => 'ready',
        ]);

        $this->getJson('/api/v1/mux/playback/pb-signed-token/token')
            ->assertStatus(200)
            ->assertJsonPath('data.aud', 'v');

        $this->assertNotNull($this->getJson('/api/v1/mux/playback/pb-signed-token/token')->json('data.token'));
    }

    public function test_deleted_asset_returns_410(): void
    {
        MuxAsset::create([
            'upload_id' => 'up-deleted',
            'asset_id' => 'asset-deleted',
            'playback_id' => 'pb-deleted',
            'playback_policy' => 'signed',
            'status' => 'deleted',
        ]);

        $this->getJson('/api/v1/mux/playback/pb-deleted')
            ->assertStatus(410)
            ->assertJsonPath('error', 'asset_deleted');

        $this->getJson('/api/v1/mux/playback/pb-deleted/token')
            ->assertStatus(410)
            ->assertJsonPath('error', 'asset_deleted');
    }

    public function test_image_claims_are_typed_and_restriction_applies_to_all_audiences(): void
    {
        $service = new MuxPlaybackService([
            'stream_base_url' => 'https://stream.mux.com',
            'image_base_url' => 'https://image.mux.com',
            'playback_policy' => 'signed',
            'signing_key_id' => 'kid-test',
            'signing_key_private_key' => base64_encode($this->privateKeyPem),
        ], 'signed');

        $urls = $service->urlsFor('pb-claims', 3600, [
            'time' => '5',
            'width' => '640',
            'height' => '360',
            'fit_mode' => 'smartcrop',
            'playback_restriction_id' => 'pr-1',
        ]);

        $video = $this->decodeClaims($urls['tokens']['video']);
        $thumb = $this->decodeClaims($urls['tokens']['thumbnail']);
        $gif = $this->decodeClaims($urls['tokens']['gif']);
        $storyboard = $this->decodeClaims($urls['tokens']['storyboard']);

        $this->assertSame('pr-1', $video['playback_restriction_id']);
        $this->assertArrayNotHasKey('time', $video);

        foreach ([$thumb, $gif] as $imageClaims) {
            $this->assertSame(5, $imageClaims['time']);
            $this->assertSame(640, $imageClaims['width']);
            $this->assertSame(360, $imageClaims['height']);
            $this->assertSame('smartcrop', $imageClaims['fit_mode']);
            $this->assertSame('pr-1', $imageClaims['playback_restriction_id']);
        }

        $this->assertSame('pr-1', $storyboard['playback_restriction_id']);
        $this->assertArrayNotHasKey('time', $storyboard);
    }

    public function test_public_image_parameters_are_preserved_in_urls_and_player(): void
    {
        MuxAsset::create([
            'playback_id' => 'pb-public-images',
            'playback_policy' => 'public',
            'status' => 'ready',
        ]);

        $response = $this->getJson('/api/v1/mux/playback/pb-public-images?time=0&width=640&height=360&fit_mode=smartcrop')
            ->assertOk();

        foreach (['thumbnail', 'thumbnail_png'] as $key) {
            parse_str(parse_url($response->json('data.' . $key), PHP_URL_QUERY), $params);
            $this->assertSame(['time' => '0', 'width' => '640', 'height' => '360', 'fit_mode' => 'smartcrop'], $params);
        }
        $this->assertSame('https://image.mux.com/pb-public-images/animated.gif?width=640&height=360', $response->json('data.gif'));
        $this->assertSame('https://stream.mux.com/pb-public-images.m3u8', $response->json('data.hls'));
        $this->assertStringContainsString('poster="' . e($response->json('data.thumbnail')) . '"', $response->json('data.mux_player'));
        $response->assertJsonPath('data.tokens.thumbnail', null);
    }

    public function test_local_asset_must_be_ready_even_when_it_has_a_playback_id(): void
    {
        $asset = MuxAsset::create([
            'playback_id' => 'pb-pending',
            'playback_policy' => 'signed',
            'status' => 'preparing',
        ]);

        foreach (['waiting', 'asset_created', 'preparing', 'errored', 'cancelled', 'timed_out'] as $status) {
            $asset->update(['status' => $status]);
            foreach (['', '/token'] as $suffix) {
                $this->getJson('/api/v1/mux/playback/pb-pending' . $suffix)
                    ->assertStatus(409)
                    ->assertJsonPath('error', 'playback_not_ready');
            }
        }
    }

    public function test_stale_preparing_asset_is_refreshed_from_mux_before_playback(): void
    {
        MuxAsset::create([
            'upload_id' => 'up-stale',
            'asset_id' => 'asset-stale',
            'playback_id' => 'pb-stale',
            'playback_policy' => 'signed',
            'status' => 'preparing',
        ]);

        $asset = new Asset([
            'id' => 'asset-stale',
            'status' => 'ready',
            'upload_id' => 'up-stale',
            'duration' => 10,
            'playback_ids' => [
                new PlaybackID(['id' => 'pb-stale', 'policy' => 'signed']),
            ],
        ]);

        $mux = Mockery::mock(MuxService::class);
        $mux->shouldReceive('getAsset')->once()->with('asset-stale')->andReturn($asset);
        $mux->shouldReceive('assetToFullArray')->once()->andReturn([
            'id' => 'asset-stale',
            'status' => 'ready',
            'upload_id' => 'up-stale',
            'duration' => 10,
            'playback_ids' => [['id' => 'pb-stale', 'policy' => 'signed']],
        ]);
        $this->app->instance(MuxService::class, $mux);

        $this->getJson('/api/v1/mux/playback/pb-stale')
            ->assertOk()
            ->assertJsonPath('data.policy', 'signed');

        $this->assertSame('ready', MuxAsset::query()->first()->fresh()->status);
    }

    public function test_default_token_expiration_covers_long_videos_and_explicit_ttl_is_preserved(): void
    {
        MuxAsset::create([
            'playback_id' => 'pb-long',
            'playback_policy' => 'signed',
            'status' => 'ready',
            'duration' => 7200.5,
        ]);

        foreach (['', '/token'] as $suffix) {
            $response = $this->getJson('/api/v1/mux/playback/pb-long' . $suffix)
                ->assertOk()
                ->assertJsonPath('data.expires_in', 7261);
            $claims = $this->decodeClaims($response->json($suffix === '' ? 'data.tokens.video' : 'data.token'));
            $this->assertSame(7261, $claims['exp'] - $claims['iat']);

            $response = $this->getJson('/api/v1/mux/playback/pb-long' . $suffix . '?expires_in=1800')
                ->assertOk()
                ->assertJsonPath('data.expires_in', 1800);
            $claims = $this->decodeClaims($response->json($suffix === '' ? 'data.tokens.video' : 'data.token'));
            $this->assertSame(1800, $claims['exp'] - $claims['iat']);
        }
    }

    public function test_invalid_playback_parameters_are_rejected_before_signing(): void
    {
        foreach (['time=abc', 'time=-1', 'width[]=640', 'height=0', 'width=1.5', 'fit_mode[]=crop', 'fit_mode=invalid', 'playback_restriction_id[]=id', 'expires_in[]=60'] as $query) {
            foreach (['', '/token'] as $suffix) {
                $this->getJson('/api/v1/mux/playback/pb-validation' . $suffix . '?' . $query)
                    ->assertStatus(422);
            }
        }

        $this->getJson('/api/v1/mux/playback/pb-validation/token?aud[]=v')
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_aud');
    }

    public function test_mp4_url_requires_a_ready_rendition_and_uses_its_real_name(): void
    {
        $asset = MuxAsset::create([
            'playback_id' => 'pb-mp4',
            'playback_policy' => 'signed',
            'status' => 'ready',
        ]);

        $this->getJson('/api/v1/mux/playback/pb-mp4')
            ->assertOk()->assertJsonPath('data.mp4', null);

        $asset->update(['static_renditions' => ['files' => [
            ['name' => 'highest.mp4', 'status' => 'preparing'],
        ]]]);
        $this->getJson('/api/v1/mux/playback/pb-mp4')
            ->assertOk()->assertJsonPath('data.mp4', null);

        $asset->update(['static_renditions' => ['files' => [
            ['name' => 'highest.mp4', 'status' => 'preparing'],
            ['name' => '720p.mp4', 'status' => 'ready'],
        ]]]);
        $response = $this->getJson('/api/v1/mux/playback/pb-mp4')->assertOk();
        $this->assertSame('https://stream.mux.com/pb-mp4/720p.mp4?token=' . $response->json('data.tokens.video'), $response->json('data.mp4'));
        $this->assertStringContainsString('/pb-mp4.m3u8?token=', $response->json('data.hls'));

        $asset->update([
            'playback_policy' => 'public',
            'mp4_support' => 'standard',
            'static_renditions' => ['status' => 'ready', 'files' => [['name' => 'high.mp4']]],
        ]);
        $this->getJson('/api/v1/mux/playback/pb-mp4')->assertOk()
            ->assertJsonPath('data.mp4', 'https://stream.mux.com/pb-mp4/high.mp4');
    }

    public function test_mp4_selection_rejects_non_ready_audio_and_unsafe_filenames(): void
    {
        $service = new MuxPlaybackService(config('mux'), 'public');
        $this->assertNull($service->staticMp4Filename(['mp4_support' => 'capped-1080p']));
        $this->assertNull($service->staticMp4Filename(['static_renditions' => ['status' => 'ready', 'files' => [
            ['name' => 'audio.m4a'],
            ['name' => '../highest.mp4'],
            ['name' => 'highest.mp4?download=1'],
            ['name' => '1080p.mp4', 'status' => 'preparing'],
        ]]]));
        $this->assertNull($service->staticMp4Filename(['static_renditions' => ['status' => 'preparing', 'files' => [
            ['name' => 'capped-1080p.mp4'],
        ]]]));
    }

    public function test_upload_id_without_asset_id_refreshes_from_mux_and_returns_playback(): void
    {
        MuxAsset::create([
            'upload_id' => 'up-no-asset-yet',
            'status' => 'waiting',
            'playback_policy' => 'public',
        ]);

        $mux = Mockery::mock(MuxService::class, [[]])->makePartial();
        $mux->shouldReceive('getDirectUpload')->once()->with('up-no-asset-yet')
            ->andReturn(new \MuxPhp\Models\Upload(['id' => 'up-no-asset-yet', 'status' => 'asset_created', 'asset_id' => 'asset-from-up']));
        $mux->shouldReceive('getAsset')->once()->with('asset-from-up')
            ->andReturn(new Asset([
                'id' => 'asset-from-up',
                'status' => 'ready',
                'playback_ids' => [new PlaybackID(['id' => 'pb-from-up', 'policy' => 'public'])],
            ]));
        $this->app->instance(MuxService::class, $mux);

        $this->getJson('/api/v1/mux/playback/up-no-asset-yet')
            ->assertOk()
            ->assertJsonPath('data.hls', 'https://stream.mux.com/pb-from-up.m3u8');
    }

    public function test_reused_passthrough_selects_latest_asset(): void
    {
        MuxAsset::create([
            'upload_id' => 'up-old',
            'asset_id' => 'asset-old',
            'playback_id' => 'pb-old',
            'playback_policy' => 'public',
            'passthrough' => 'shared-ref',
            'status' => 'deleted',
        ]);
        MuxAsset::create([
            'upload_id' => 'up-new',
            'asset_id' => 'asset-new',
            'playback_id' => 'pb-new',
            'playback_policy' => 'public',
            'passthrough' => 'shared-ref',
            'status' => 'ready',
        ]);

        $this->getJson('/api/v1/mux/playback/shared-ref')
            ->assertOk()
            ->assertJsonPath('data.hls', 'https://stream.mux.com/pb-new.m3u8');
    }

    private function decodeClaims(string $jwt): array
    {
        $payload = explode('.', $jwt)[1];
        $payload = strtr($payload, '-_', '+/');
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);

        return json_decode(base64_decode($payload), true);
    }
}
