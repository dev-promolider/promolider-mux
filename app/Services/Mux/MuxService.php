<?php

namespace App\Services\Mux;

use App\Exceptions\MuxNotConfiguredException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\Utils;
use MuxPhp\Api\AssetsApi;
use MuxPhp\Api\DirectUploadsApi;
use MuxPhp\Models\Asset;
use MuxPhp\Models\CreateAssetRequest;
use MuxPhp\Models\CreateUploadRequest;
use MuxPhp\Models\Upload;

/**
 * Envoltura del SDK oficial muxinc/mux-php (PHP SDK de Mux).
 *
 * Filosofía del microservicio:
 *  - NO se almacena el vídeo. Ni en disco, ni en BD, ni en ningún servidor propio.
 *  - Los bytes van directos a Mux (subida directa / relay sin persistencia).
 *  - Aquí solo se guardan referencias (asset_id, playback_id, estado...), nunca el fichero.
 */
class MuxService
{
    /** @var \MuxPhp\Configuration */
    private $config;

    /** @var \GuzzleHttp\Client */
    private $http;

    /** @var DirectUploadsApi|null */
    private $uploadsApi;

    /** @var AssetsApi|null */
    private $assetsApi;

    /** @var array<string,mixed> */
    private $settings;

    public function __construct(array $settings)
    {
        // NO lanza aquí: se construye barato; se valida al usar la API (503).
        $this->settings = $settings;
    }

    /** Mux no está configurado -> 503. */
    public function ensureConfigured(): void
    {
        $tokenId     = trim((string) ($this->settings['token_id'] ?? ''));
        $tokenSecret = trim((string) ($this->settings['token_secret'] ?? ''));

        if ($tokenId === '' || $tokenSecret === '') {
            throw MuxNotConfiguredException::mux(
                'Mux no está configurado: faltan MUX_TOKEN_ID y/o MUX_TOKEN_SECRET.'
            );
        }
    }

    public function isConfigured(): bool
    {
        return trim((string) ($this->settings['token_id'] ?? '')) !== ''
            && trim((string) ($this->settings['token_secret'] ?? '')) !== '';
    }

    private function uploadsApi(): DirectUploadsApi
    {
        $this->bootstrap();
        return $this->uploadsApi;
    }

    private function assetsApi(): AssetsApi
    {
        $this->bootstrap();
        return $this->assetsApi;
    }

    private function bootstrap(): void
    {
        if ($this->uploadsApi !== null && $this->assetsApi !== null) {
            return;
        }

        $this->ensureConfigured();

        $tokenId     = trim((string) $this->settings['token_id']);
        $tokenSecret = trim((string) $this->settings['token_secret']);
        $baseUrl     = rtrim((string) ($this->settings['base_url'] ?? 'https://api.mux.com'), '/');
        $timeout     = max(1, (int) ($this->settings['timeout'] ?? 300));

        // Instancia NUEVA de Configuration (no el singleton global).
        $config = new \MuxPhp\Configuration();
        $config->setUsername($tokenId);
        $config->setPassword($tokenSecret);
        $config->setHost($baseUrl);
        $config->setUserAgent('promolider-video-microservice/1.0 (Laravel)');

        $this->config = $config;
        $this->http   = new GuzzleClient([
            'timeout'         => $timeout,
            'connect_timeout' => min(30, $timeout),
            'http_errors'     => true, // dejar que MuxPhp\ApiException se lance
        ]);

        $this->uploadsApi = new DirectUploadsApi($this->http, $this->config);
        $this->assetsApi  = new AssetsApi($this->http, $this->config);
    }

    /* ============================ Subidas directas ============================ */

    /**
     * Crea una Direct Upload en Mux. Devuelve el modelo Upload crudo.
     *
     * @param array<string,mixed> $opts
     */
    public function createDirectUpload(array $opts = []): Upload
    {
        $policies = $opts['playback_policies'] ?? [$this->defaultPlaybackPolicy()];
        if (is_string($policies)) {
            $policies = [$policies];
        }

        $asset = new CreateAssetRequest();
        $asset->setPlaybackPolicies(array_values($policies));
        $asset->setVideoQuality($opts['video_quality'] ?? $this->settings['video_quality'] ?? 'basic');

        if (!empty($opts['passthrough'])) {
            $asset->setPassthrough(mb_substr((string) $opts['passthrough'], 0, 255, 'UTF-8'));
        }
        if (!empty($opts['meta']) && is_array($opts['meta'])) {
            // No incluir PII ni datos sensibles: pueden ser visibles públicamente.
            $asset->setMeta($opts['meta']);
        }
        $test = (bool) ($opts['test'] ?? $this->settings['test_mode'] ?? false);
        $asset->setTest($test);

        $request = new CreateUploadRequest();
        $request->setCorsOrigin((string) ($opts['cors_origin'] ?? $this->settings['cors_origin'] ?? '*'));
        $request->setTimeout($this->clampUploadTimeout((int) ($opts['timeout'] ?? $this->settings['upload_timeout'] ?? 3600)));
        $request->setNewAssetSettings($asset);
        $request->setTest($test);

        $resp = $this->uploadsApi()->createDirectUpload($request);
        // mux-php devuelve UploadResponse; los datos están en ->getData().
        return $resp instanceof \MuxPhp\Models\UploadResponse ? $resp->getData() : $resp;
    }

    public function getDirectUpload(string $uploadId): Upload
    {
        $resp = $this->uploadsApi()->getDirectUpload($uploadId);
        return $resp instanceof \MuxPhp\Models\UploadResponse ? $resp->getData() : $resp;
    }

    public function cancelDirectUpload(string $uploadId): Upload
    {
        $resp = $this->uploadsApi()->cancelDirectUpload($uploadId);
        return $resp instanceof \MuxPhp\Models\UploadResponse ? $resp->getData() : $resp;
    }

    /**
     * Envía los bytes del vídeo DIRECTAMENTE a la URL de subida de Mux
     * (PUT, soporta resumable/chunked por Mux). No se guarda nada localmente.
     */
    public function pushToUploadUrl(string $uploadUrl, string $filePath, string $contentType): void
    {
        $stream = Utils::streamFor(fopen($filePath, 'rb'));
        try {
            // Cliente sin http_errors=false; queremos excepción en !=2xx.
            $client = new GuzzleClient(['timeout' => $this->settings['timeout'] ?? 300, 'http_errors' => true]);
            $client->request('PUT', $uploadUrl, [
                'body'    => $stream,
                'headers' => [
                    'Content-Type' => $contentType !== '' ? $contentType : 'application/octet-stream',
                ],
            ]);
        } finally {
            $stream->close();
        }
    }

    /* =============================== Assets =============================== */

    public function getAsset(string $assetId): Asset
    {
        $resp = $this->assetsApi()->getAsset($assetId);
        // mux-php devuelve AssetResponse; datos en ->getData().
        return $resp instanceof \MuxPhp\Models\AssetResponse ? $resp->getData() : $resp;
    }

    public function deleteAsset(string $assetId): void
    {
        $this->assetsApi()->deleteAsset($assetId);
    }

    /* ============================= Normalización ============================= */

    /**
     * Convierte un Asset de Mux a un array simple y sin datos sensibles.
     *
     * @return array<string,mixed>
     */
    public function normalizeAsset(Asset $asset): array
    {
        $playback = [];
        foreach (($asset->getPlaybackIds() ?? []) as $p) {
            /** @var PlaybackID $p */
            $playback[] = [
                'id'     => $p->getId(),
                'policy' => $p->getPolicy(),
            ];
        }

        $errors = null;
        if ($asset->getErrors() !== null) {
            $errors = [
                'type'    => $asset->getErrors()->getType(),
                'message' => $asset->getErrors()->getMessages(),
            ];
        }

        return [
            'id'                => $asset->getId(),
            'status'            => $asset->getStatus(),
            'created_at'        => $asset->getCreatedAt(),
            'duration'          => $asset->getDuration(),
            'aspect_ratio'      => $asset->getAspectRatio(),
            'max_stored_resolution' => $asset->getMaxStoredResolution(),
            'resolution_tier'   => $asset->getResolutionTier(),
            'max_resolution_tier'   => $asset->getMaxResolutionTier(),
            'video_quality'     => $asset->getVideoQuality(),
            'playback_ids'      => $playback,
            'upload_id'         => $asset->getUploadId(),
            'passthrough'       => $asset->getPassthrough(),
            'meta'              => $asset->getMeta() !== null ? [
                'title'       => $asset->getMeta()->getTitle(),
                'creator_id'  => $asset->getMeta()->getCreatorId(),
                'external_id' => $asset->getMeta()->getExternalId(),
            ] : null,
            'test'              => $asset->getTest(),
            'mp4_support'       => $asset->getMp4Support(),
            'errors'            => $errors,
        ];
    }

    /**
     * Asset COMPLETO tal cual lo entrega Mux (array), sin ningún dato de vídeo.
     * Se persiste íntegro en `mux_assets.mux_asset` para reproducción posterior.
     *
     * @return array<string,mixed>
     */
    public function assetToFullArray(Asset $asset): array
    {
        // Los modelos mux-php implementan JsonSerializable.
        $json = json_encode($asset, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $arr  = json_decode($json === false ? '{}' : $json, true);
        return is_array($arr) ? $arr : [];
    }

    /**
     * @return array<string,mixed>
     */
    public function normalizeUpload(Upload $upload): array
    {
        $error = null;
        if ($upload->getError() !== null) {
            $error = [
                'type'    => $upload->getError()->getType(),
                'message' => $upload->getError()->getMessage(),
            ];
        }

        return [
            'id'          => $upload->getId(),
            'status'      => $upload->getStatus(),
            'url'         => $upload->getUrl(),
            'timeout'     => $upload->getTimeout(),
            'cors_origin' => $upload->getCorsOrigin(),
            'asset_id'    => $upload->getAssetId(),
            'test'        => $upload->getTest(),
            'error'       => $error,
        ];
    }

    public function defaultPlaybackPolicy(): string
    {
        $policy = (string) ($this->settings['playback_policy'] ?? 'signed');
        return $policy === 'public' ? 'public' : 'signed';
    }

    private function clampUploadTimeout(int $timeout): int
    {
        return max(60, min(604800, $timeout === 0 ? 3600 : $timeout));
    }
}
