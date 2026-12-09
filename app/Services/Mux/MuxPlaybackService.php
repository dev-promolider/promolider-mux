<?php

namespace App\Services\Mux;

/**
 * Construye las URLs de reproducción de Mux (HLS, DASH, MP4, thumbnails,
 * storyboard, GIF) y, si la política es "signed", adjunta los JWT por
 * audiencia. NUNCA se guarda el vídeo; solo se referencia por Playback ID.
 */
class MuxPlaybackService
{
    /** @var string */
    private $streamBase;

    /** @var string */
    private $imageBase;

    /** @var MuxJwtSigner|null */
    private $signer;

    /** @var bool */
    private $signed;

    /**
     * @param array<string,mixed> $settings
     * @param string|null         $playbackPolicy  Política REAL del asset (public|signed).
     *                                              Si es null se usa MUX_PLAYBACK_POLICY.
     *                                              Es imprescindible respetar la del asset:
     *                                              Mux falla si se añade ?token= a un
     *                                              playback ID público, y rechaza un ID
     *                                              firmado si no lleva token.
     */
    public function __construct(array $settings, ?string $playbackPolicy = null)
    {
        $this->streamBase = rtrim((string) ($settings['stream_base_url'] ?? 'https://stream.mux.com'), '/');
        $this->imageBase  = rtrim((string) ($settings['image_base_url'] ?? 'https://image.mux.com'), '/');

        $policy = $playbackPolicy !== null && trim($playbackPolicy) !== ''
            ? strtolower(trim($playbackPolicy))
            : strtolower(trim((string) ($settings['playback_policy'] ?? 'signed')));

        $this->signed = $policy !== 'public';

        $this->signer = null;
        if ($this->signed) {
            // Lanza MuxNotConfiguredException (503) si faltan claves de firma.
            $this->signer = new MuxJwtSigner(
                $settings['signing_key_id'] ?? null,
                $settings['signing_key_private_key'] ?? null
            );
        }
    }

    public function isSigned(): bool
    {
        return $this->signed;
    }

    /**
     * @param array<string,mixed> $imageParams  p.ej. time,width,height,fit_mode (sin PII)
     * @return array<string,mixed>
     */
    public function urlsFor(string $playbackId, int $expiresIn = 3600, array $imageParams = [], ?string $mp4Filename = null): array
    {
        $playbackId = trim($playbackId);

        // `playback_restriction_id` es válido para TODAS las audiencias.
        // time/width/height/fit_mode solo tienen sentido en imágenes (t y g).
        $restriction = $this->restrictionClaims($imageParams);
        $imageClaims = $this->imageClaims($imageParams);

        $videoToken = $this->token($playbackId, MuxJwtSigner::AUD_VIDEO, $expiresIn, $restriction);
        $thumbToken = $this->token($playbackId, MuxJwtSigner::AUD_THUMBNAIL, $expiresIn, array_merge($restriction, $imageClaims));
        $gifToken   = $this->token($playbackId, MuxJwtSigner::AUD_GIF, $expiresIn, array_merge($restriction, $imageClaims));
        $storyToken = $this->token($playbackId, MuxJwtSigner::AUD_STORYBOARD, $expiresIn, $restriction);

        $hls   = $this->streamBase . '/' . $playbackId . '.m3u8' . $this->q($videoToken);
        $dash  = $this->streamBase . '/' . $playbackId . '.mpd' . $this->q($videoToken);
        $mp4   = $mp4Filename !== null && preg_match('/\A[A-Za-z0-9_-]+\.mp4\z/', $mp4Filename)
            ? $this->streamBase . '/' . $playbackId . '/' . $mp4Filename . $this->q($videoToken)
            : null;
        $thumb = $this->imageBase . '/' . $playbackId . '/thumbnail.jpg' . $this->q($thumbToken, $imageClaims);
        $thumbPng = $this->imageBase . '/' . $playbackId . '/thumbnail.png' . $this->q($thumbToken, $imageClaims);
        $gif   = $this->imageBase . '/' . $playbackId . '/animated.gif' . $this->q($gifToken, array_intersect_key($imageClaims, array_flip(['width', 'height'])));
        $story = $this->imageBase . '/' . $playbackId . '/storyboard.vtt' . $this->q($storyToken);

        // Mux Player (web component): un <video src="...m3u8"> NO se reproduce
        // de forma nativa en Chrome/Edge; Mux Player sí (usa HLS.js).
        $playerTag = $this->muxPlayerTag($playbackId, $videoToken, $thumbToken, $storyToken,
            !$this->signed && $imageClaims ? $thumb : null);

        return [
            'playback_id' => $playbackId,
            'policy'      => $this->signed ? 'signed' : 'public',
            'hls'         => $hls,
            'dash'        => $dash,
            // Solo ofrecer un MP4 confirmado como disponible por Mux.
            'mp4'         => $mp4,
            'thumbnail'   => $thumb,
            'thumbnail_png' => $thumbPng,
            'gif'         => $gif,
            'storyboard'  => $story,
            'embed_html'  => $playerTag,
            // Tokens individuales por audiencia (para construir URLs propias).
            'tokens' => [
                'video'     => $videoToken,
                'thumbnail' => $thumbToken,
                'gif'       => $gifToken,
                'storyboard'=> $storyToken,
            ],
            'expires_in' => $this->signed ? $expiresIn : null,
            // Mux Player (web component) con tokens:
            'mux_player' => $playerTag,
        ];
    }

    /**
     * Selecciona un archivo MP4 confirmado, tanto de la API actual como del
     * formato legacy, que usa un estado compartido para todas las renditions.
     */
    public function staticMp4Filename(array $asset): ?string
    {
        $renditions = $asset['static_renditions'] ?? null;
        if (!is_array($renditions) || !is_array($renditions['files'] ?? null)) {
            return null;
        }

        foreach ($renditions['files'] as $file) {
            if (!is_array($file)) {
                continue;
            }
            $status = $file['status'] ?? ($renditions['status'] ?? null);
            $name = $file['name'] ?? null;
            if ($status === 'ready' && is_string($name) && preg_match('/\A[A-Za-z0-9_-]+\.mp4\z/', $name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Token JWT suelto para una audiencia concreta.
     *
     * @param array<string,mixed> $extraClaims
     */
    public function token(string $playbackId, string $aud, int $expiresIn = 3600, array $extraClaims = []): ?string
    {
        if (!$this->signed || $this->signer === null) {
            return null;
        }
        return $this->signer->sign($playbackId, $aud, $expiresIn, $extraClaims);
    }

    /**
     * Convierte los parámetros de imagen a los tipos que espera Mux
     * (time/width/height numéricos; fit_mode string). Evita enviar "640" como
     * string dentro del JWT.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function imageClaims(array $params): array
    {
        $claims = [];

        foreach (['time', 'width', 'height'] as $key) {
            if (isset($params[$key]) && $params[$key] !== '') {
                $value = $params[$key];
                $claims[$key] = is_numeric($value) ? ($value + 0) : $value;
            }
        }

        if (isset($params['fit_mode']) && $params['fit_mode'] !== '') {
            $claims['fit_mode'] = (string) $params['fit_mode'];
        }

        return $claims;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,string>
     */
    private function restrictionClaims(array $params): array
    {
        if (isset($params['playback_restriction_id']) && $params['playback_restriction_id'] !== '') {
            return ['playback_restriction_id' => (string) $params['playback_restriction_id']];
        }

        return [];
    }

    private function q(?string $token, array $publicParams = []): string
    {
        $params = $token !== null && $token !== '' ? ['token' => $token] : $publicParams;
        return $params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '';
    }

    private function muxPlayerTag(string $playbackId, ?string $v, ?string $t, ?string $s, ?string $poster = null): string
    {
        $attrs = ' playback-id="' . e($playbackId) . '"';
        if ($poster !== null) { $attrs .= ' poster="' . e($poster) . '"'; }
        if ($v !== null) { $attrs .= ' playback-token="' . e($v) . '"'; }
        if ($t !== null) { $attrs .= ' thumbnail-token="' . e($t) . '"'; }
        if ($s !== null) { $attrs .= ' storyboard-token="' . e($s) . '"'; }
        return '<script src="https://cdn.jsdelivr.net/npm/@mux/mux-player"></script><mux-player' . $attrs . '></mux-player>';
    }
}
