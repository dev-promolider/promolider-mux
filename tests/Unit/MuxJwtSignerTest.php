<?php

namespace Tests\Unit;

use App\Services\Mux\MuxJwtSigner;
use PHPUnit\Framework\TestCase;

class MuxJwtSignerTest extends TestCase
{
    /** @var string */
    private $pem;

    /** @var string */
    private $pubPem;

    protected function setUp(): void
    {
        parent::setUp();
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $this->pem);
        $details = openssl_pkey_get_details($res);
        $this->pubPem = $details['key'];
    }

    public function test_generates_verifiable_rs256_jwt_with_base64_pem_key(): void
    {
        // Mux entrega la clave en base64; probamos ese formato.
        $b64 = base64_encode($this->pem);

        $signer = new MuxJwtSigner('kid-1', $b64);
        $jwt = $signer->sign('playback-1', MuxJwtSigner::AUD_VIDEO, 3600, ['time' => 5]);

        $parts = explode('.', $jwt);
        $this->assertCount(3, $parts);

        $header = json_decode($this->b64urlDecode($parts[0]), true);
        $this->assertSame('RS256', $header['alg']);
        $this->assertSame('kid-1', $header['kid']);

        $claims = json_decode($this->b64urlDecode($parts[1]), true);
        $this->assertSame('playback-1', $claims['sub']);
        $this->assertSame('v', $claims['aud']);
        $this->assertSame('kid-1', $claims['kid']);
        $this->assertSame(5, $claims['time']);
        $this->assertGreaterThan(time(), $claims['exp']);

        // Verificar firma con la clave pública.
        $signature = base64_decode(strtr($parts[2], '-_', '+/'));
        $ok = openssl_verify($parts[0] . '.' . $parts[1], $signature, $this->pubPem, OPENSSL_ALGO_SHA256);
        $this->assertSame(1, $ok);
    }

    public function test_thumbnail_audience(): void
    {
        $signer = new MuxJwtSigner('kid', base64_encode($this->pem));
        $jwt = $signer->sign('pb', MuxJwtSigner::AUD_THUMBNAIL, 60, ['width' => 640]);
        $claims = json_decode($this->b64urlDecode(explode('.', $jwt)[1]), true);
        $this->assertSame('t', $claims['aud']);
        $this->assertSame(640, $claims['width']);
    }

    public function test_missing_key_throws(): void
    {
        $this->expectException(\App\Exceptions\MuxNotConfiguredException::class);
        new MuxJwtSigner('', '');
    }

    private function b64urlDecode(string $s): string
    {
        $s = strtr($s, '-_', '+/');
        $s .= str_repeat('=', (4 - strlen($s) % 4) % 4);
        return base64_decode($s);
    }
}
