<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MuxApiAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_token_mode_requires_token(): void
    {
        config(['mux.api_auth' => 'token', 'mux.api_token' => 'secret-token']);

        // sin token -> 401
        $this->getJson('/api/v1/mux/assets')->assertStatus(401);

        // token malo -> 401
        $this->getJson('/api/v1/mux/assets', ['Authorization' => 'Bearer nope'])->assertStatus(401);

        // token correcto -> NO 401 (aquí 200; mux no hace falta para listar local)
        $this->getJson('/api/v1/mux/assets', ['Authorization' => 'Bearer secret-token'])->assertStatus(200);

        // cabecera alternativa
        $this->getJson('/api/v1/mux/assets', ['X-Mux-Token' => 'secret-token'])->assertStatus(200);
    }

    public function test_token_mode_503_when_token_missing(): void
    {
        config(['mux.api_auth' => 'token', 'mux.api_token' => '']);
        $this->getJson('/api/v1/mux/assets')->assertStatus(503);
    }

    public function test_none_mode_disables_auth(): void
    {
        config(['mux.api_auth' => 'none']);
        $this->getJson('/api/v1/mux/assets')->assertStatus(200);
    }

    public function test_empty_auth_mode_does_not_disable_authentication(): void
    {
        config(['mux.api_auth' => '', 'mux.api_token' => 'secret-token']);
        $this->getJson('/api/v1/mux/assets')->assertStatus(401);
        $this->getJson('/api/v1/mux/assets', ['Authorization' => 'Bearer secret-token'])->assertOk();

        config(['mux.api_token' => '']);
        $this->getJson('/api/v1/mux/assets')->assertStatus(503);
    }

    public function test_webhook_is_not_behind_token_auth(): void
    {
        // El webhook no requiere token propio; sin secreto de webhook -> 503 (no 401 token).
        config(['mux.api_auth' => 'token', 'mux.api_token' => 'x', 'mux.webhook_secret' => '']);
        $this->postJson('/api/v1/mux/webhook', ['type' => 'x'])->assertStatus(503);
    }

    public function test_health_is_public_and_hides_secrets(): void
    {
        config(['mux.api_auth' => 'token', 'mux.api_token' => 'x']);
        $res = $this->getJson('/api/v1/mux/health')->assertStatus(200);
        $res->assertJson(['stores_video' => false]);
        $this->assertStringNotContainsString('secret', strtolower($res->getContent()));
        $this->assertStringNotContainsString('token_secret', $res->getContent());
    }
}
