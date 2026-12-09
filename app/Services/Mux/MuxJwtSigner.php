<?php

namespace App\Services\Mux;

use App\Exceptions\MuxNotConfiguredException;

/**
 * Genera JWT RS256 firmados con la "signing key" de Mux para reproducción
 * con política "signed". No requiere paquetes extra: usa ext-openssl.
 *
 * Claims mínimos según la documentación oficial de Mux:
 *   sub -> Playback ID
 *   aud -> v (vídeo/subtítulos) | t (thumbnail) | g (gif) | s (storyboard) | d (DRM)
 *   exp -> UNIX epoch seconds (debe superar now + duración del vídeo)
 *   kid -> Key ID de la signing key (cabecera JWT y también claim por compatibilidad)
 *
 * Clave privada: PEM RSA en base64 (tal cual la entrega Mux). Se acepta
 * también PEM en claro. Nunca se registra ni se expone.
 */
class MuxJwtSigner
{
    public const AUD_VIDEO     = 'v';
    public const AUD_THUMBNAIL = 't';
    public const AUD_GIF       = 'g';
    public const AUD_STORYBOARD= 's';
    public const AUD_DRM       = 'd';

    /** @var string */
    private $keyId;

    /** @var string */
    private $privateKeyPem;

    public function __construct(?string $keyId, ?string $privateKeyBase64OrPem)
    {
        $keyId = trim((string) $keyId);
        $pem   = trim((string) $privateKeyBase64OrPem);

        if ($keyId === '' || $pem === '') {
            throw MuxNotConfiguredException::mux(
                'Mux no está configurado: faltan MUX_SIGNING_KEY_ID y/o '
                . 'MUX_SIGNING_KEY_PRIVATE_KEY para reproducción firmada (signed).'
            );
        }

        // Tolerar `\n` literales (p.ej. en .env de una sola línea).
        $pem = str_replace(['\n', '\r'], ["\n", "\r"], $pem);

        // Mux entrega la clave privada en base64 (PEM RSA). Aceptar ambos formatos.
        if (strpos($pem, '-----BEGIN') === false) {
            // Algunos gestores de secretos parten el base64 en varias líneas.
            $base64 = preg_replace('/\s+/', '', $pem);
            $decoded = $base64 !== null ? base64_decode($base64, true) : false;
            if ($decoded !== false && strpos($decoded, '-----BEGIN') !== false) {
                $pem = trim($decoded);
            }
        }

        $resource = @openssl_pkey_get_private($pem);
        if ($resource === false) {
            throw MuxNotConfiguredException::mux(
                'Mux no está configurado: MUX_SIGNING_KEY_PRIVATE_KEY no es una '
                . 'clave privada RSA válida (PEM base64).'
            );
        }

        $details = @openssl_pkey_get_details($resource);
        if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw MuxNotConfiguredException::mux(
                'Mux no está configurado: MUX_SIGNING_KEY_PRIVATE_KEY debe ser una clave RSA '
                . '(RS256).'
            );
        }
        // No conservamos la key en logs; solo el PEM en memoria. No hace falta
        // liberar recursos en PHP 8 (openssl_free_key está deprecado desde 8.0).
        unset($resource, $details);

        $this->keyId        = $keyId;
        $this->privateKeyPem = $pem;
    }

    /**
     * @param array<string,mixed> $extraClaims  p.ej. time,width,fit_mode,playback_restriction_id,custom
     */
    public function sign(string $playbackId, string $aud, int $expiresInSeconds = 3600, array $extraClaims = []): string
    {
        $now = time();

        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => $this->keyId,
        ];

        $claims = array_merge([
            'sub' => $playbackId,
            'aud' => $aud,
            'exp' => $now + max(1, $expiresInSeconds),
            'kid' => $this->keyId, // documentación PHP de Mux incluye kid como claim
            'iat' => $now,
        ], $extraClaims);

        $signingInput = self::base64UrlEncode(self::json($header))
            . '.' . self::base64UrlEncode(self::json($claims));

        $keyResource = openssl_pkey_get_private($this->privateKeyPem);
        if ($keyResource === false) {
            throw MuxNotConfiguredException::mux('Mux no está configurado: no se pudo cargar la clave privada de firma.');
        }

        $signature = '';
        $ok = openssl_sign($signingInput, $signature, $keyResource, OPENSSL_ALGO_SHA256);

        // openssl_free_key()/openssl_pkey_free() están deprecados desde PHP 8.0
        // y emitían un E_DEPRECATED en cada firma. PHP 8 libera el objeto solo.
        if (PHP_VERSION_ID < 80000 && is_resource($keyResource)) {
            openssl_free_key($keyResource);
        }

        if (!$ok) {
            throw new \RuntimeException('No se pudo firmar el JWT de reproducción Mux (RS256).');
        }

        return $signingInput . '.' . self::base64UrlEncode($signature);
    }

    private static function json(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        return $json === false ? '{}' : $json;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
