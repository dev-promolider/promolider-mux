<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // Las pruebas deben ser independientes de credenciales y opciones
        // reales presentes en .env. Cada caso habilita sus propios fixtures.
        config([
            'mux.token_id' => '',
            'mux.token_secret' => '',
            'mux.signing_key_id' => '',
            'mux.signing_key_private_key' => '',
            'mux.webhook_secret' => '',
            'mux.api_auth' => 'token',
            'mux.api_token' => '',
            'mux.test_mode' => false,
            'mux.webhook_queue' => false,
            'mux.delete_after_ready' => false,
        ]);
    }
}
