<?php

namespace App\Services\Mux;

/**
 * Verificación de firma de webhooks de Mux.
 *
 * Cabecera: `Mux-Signature: t=1565220904,v1=20c75c1180...`
 * Firma = HMAC-SHA256 hex de `{t}.{raw_body}` con el "Signing secret"
 * del webhook (MUX_WEBHOOK_SECRET). Comparación timing-safe.
 * Se rechaza si |now - t| > tolerancia (por defecto 300s).
 *
 * Referencia oficial: https://www.mux.com/docs/core/verify-webhook-signatures
 */
class MuxWebhookVerifier
{
    /** @var string */
    private $secret;

    /** @var int */
    private $tolerance;

    public function __construct(string $secret, int $tolerance = 300)
    {
        // El secreto de Mux es base64 sin espacios; tolerar .env con espacios.
        $this->secret    = trim($secret);
        $this->tolerance = $tolerance > 0 ? $tolerance : 300;
    }

    public function isConfigured(): bool
    {
        return trim($this->secret) !== '';
    }

    /**
     * @param string $rawBody     Cuerpo crudo EXACTO de la petición.
     * @param string $signatureHeader Valor de la cabecera Mux-Signature.
     */
    public function verify(string $rawBody, string $signatureHeader): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $signatureHeader = trim($signatureHeader);
        if ($signatureHeader === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $signatureHeader) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $kv = explode('=', $part, 2);
            if (count($kv) !== 2) {
                continue;
            }
            list($key, $value) = $kv;
            if ($key === 't') {
                $timestamp = $value;
            } elseif (strpos($key, 'v') === 0) { // v1 (y futuros esquemas vN)
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || !ctype_digit((string) $timestamp) || empty($signatures)) {
            return false;
        }

        // Tolerancia temporal (evita replays viejos).
        if (abs(time() - (int) $timestamp) > $this->tolerance) {
            return false;
        }

        $signedPayload  = $timestamp . '.' . $rawBody;
        $expected       = hash_hmac('sha256', $signedPayload, $this->secret);

        foreach ($signatures as $provided) {
            if (hash_equals($expected, trim($provided))) { // timing-safe
                return true;
            }
        }

        return false;
    }
}
