<?php

namespace Tests\Unit;

use App\Services\Mux\MuxWebhookVerifier;
use PHPUnit\Framework\TestCase;

class MuxWebhookVerifierTest extends TestCase
{
    private const SECRET = 'whsec_test';

    private function sign(string $ts, string $body, string $secret): string
    {
        return 't=' . $ts . ',v1=' . hash_hmac('sha256', $ts . '.' . $body, $secret);
    }

    public function test_accepts_valid_signature(): void
    {
        $body = '{"type":"video.asset.ready","data":{}}';
        $ts   = (string) time();
        $v = new MuxWebhookVerifier(self::SECRET, 300);
        $this->assertTrue($v->verify($body, $this->sign($ts, $body, self::SECRET)));
    }

    public function test_rejects_invalid_signature(): void
    {
        $body = '{"type":"x"}';
        $v = new MuxWebhookVerifier(self::SECRET, 300);
        $this->assertFalse($v->verify($body, 't=' . time() . ',v1=deadbeef'));
    }

    public function test_rejects_old_timestamp(): void
    {
        $body = '{}';
        $ts = (string) (time() - 9999);
        $v = new MuxWebhookVerifier(self::SECRET, 300);
        $this->assertFalse($v->verify($body, $this->sign($ts, $body, self::SECRET)));
    }

    public function test_rejects_tampered_body(): void
    {
        $ts = (string) time();
        $sig = $this->sign($ts, '{"a":1}', self::SECRET);
        $v = new MuxWebhookVerifier(self::SECRET, 300);
        $this->assertFalse($v->verify('{"a":2}', $sig));
    }

    public function test_unconfigured_secret_fails(): void
    {
        $v = new MuxWebhookVerifier('', 300);
        $this->assertFalse($v->isConfigured());
        $this->assertFalse($v->verify('{}', 't=1,v1=x'));
    }
}
