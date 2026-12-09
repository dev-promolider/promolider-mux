# Microservicio de Vídeo — Mux + Laravel 8.83

Microservicio independiente para **enviar (subir)** y **reproducir** vídeos con
**[Mux Video](https://www.mux.com/docs/frameworks/laravel)**, construido sobre
**Laravel 8** (el lock fija `laravel/framework` **8.x-dev**, commit
`863d9289a5150e19ee8f6a09631a6ce441f701bc`; la versión interna es 8.83.29).
La instalación bloqueada requiere **PHP 8.2 o posterior dentro de PHP 8**.

**Revisión del 4 de diciembre de 2026:** se corrigieron errores del flujo y se
añadieron pruebas de regresión (§13). Queda pendiente actualizar dependencias:
Laravel 8 está fuera de soporte y `composer audit` reporta avisos de seguridad.

SDK oficial instalado: **`muxinc/mux-php`** (`MuxPhp`, v5.1, PHP ≥ 7.4, Guzzle 7).
API REST base: `https://api.mux.com/video/v1`. **Guzzle ya viene con Laravel**; el
paquete de Mux es la única dependencia extra y no es obligatoria (ver más abajo).

---

## 1. Requisito clave: ¿"enviar de frente" y "no almacenar" el vídeo? ¿Mux lo soporta?

**Sí. Mux lo soporta, y este microservicio está construido así.**

### 1.a. Enviar de frente / no guardar el vídeo **en nuestro lado** — SOPORTADO

El requisito —*validar el tipo y enviar los vídeos de inmediato sin conservar
una copia en nuestros servicios*— se cubre mediante relay:

1. **Server-side relay — flujo recomendado y obligatorio para archivos del CRM.**
   `POST /api/v1/mux/videos` recibe el fichero **una sola vez**, crea la Direct
   Upload en Mux, valida el formato por el contenido real, **reenvía los bytes
   de inmediato (`PUT`) a Mux** y elimina el temporal de PHP al terminar; no
   conserva copia.
2. **Subida directa deshabilitada.** Una URL prefirmada permite que Mux reciba
   bytes sin que nuestros servicios puedan inspeccionarlos primero; por eso
   `POST /api/v1/mux/uploads` responde `422`. Las rutas de estado/confirmación
   quedan disponibles para registros previos.

Lo único que persiste localmente es **metadata** (`mux_assets`): `upload_id`,
`asset_id`, `playback_id`, `playback_policy`, `status`, `duration`, `aspect_ratio`,
`passthrough`, `meta`, etc. **Nunca el vídeo.** Para reproducir bastan
`playback_id` + `playback_policy` (y `status` para no servir assets borrados).

### 1.b. ¿"No almacenar" también en **Mux** (no guardar el vídeo en Mux)? — VERIFICADO

Mux es una plataforma de **alojamiento de vídeo**: para poder **reproducirlo**,
Mux necesita **procesar (encoding) y almacenar** el asset en sus servidores.
**No existe un modo "ingerir y no almacenar / procesar y borrar automáticamente"
en la API de Mux Video.** Se verificó contra la **especificación oficial**
(`https://www.mux.com/api-spec.json`, `muxinc/mux-php` v5.1.0): en
`POST /video/v1/uploads` / `POST /video/v1/assets` **no hay** parámetro
`retention_days`, `retention`, ni `do_not_store`.

Lo que **SÍ** soporta Mux para minimizar/eliminar almacenamiento:

- Mux admite Direct Upload, pero nuestro endpoint está deshabilitado: no deja validar el contenido antes de que Mux lo reciba.
- **`test: true`** (`MUX_TEST_MODE=true` o por petición): **test asset** sin
  coste, con **marca de agua Mux**, **máx. 10 s**, y **se borra automáticamente a
  las 24 h**. No sirve para producción; útil para pruebas. (Oficial.)
- **Borrado del asset:** `DELETE /video/v1/assets/{ASSET_ID}` (aquí
  `DELETE /api/v1/mux/assets/{asset}`) elimina el vídeo almacenado y su
  playback; se emite webhook `video.asset.deleted`.
  La playback ID deja de reproducir. Nuestra BD conserva la referencia con
  `status=deleted` y los IDs de eventos para impedir que webhooks tardíos la reactiven.
- **Cancelar subida pendiente:** `PUT /video/v1/uploads/{UPLOAD_ID}/cancel`
  (aquí `DELETE /api/v1/mux/uploads/{upload}/cancel`); evento `video.upload.cancelled`.
- **`master_access: temporary`** opcional para descarga del master con expiración;
  aquí no se descarga. Por defecto Mux no expone el original.
- **Retención/limpieza automática por entorno** en dashboard: la documentación
  pública **no** la expone como parámetro de la API de Video en esta spec;
  depende del plan. **No podemos garantizarlo sin verificarlo en tu cuenta;**
  si necesitas *no conservar nada en Mux*, usa **`test:true`** o **borrado**
  (`DELETE`) tras `video.asset.ready`, o consulta a Mux Support tu plan.
  *No inventamos un flag inexistente.*

**Conclusión honesta:** *"no almacenar el vídeo **en nuestro microservicio**"*
→ **SÍ, soportado (relay sin persistencia; no guardamos copia).**
*"no almacenar el vídeo **en Mux**"* → Mux debe guardarlo para reproducirlo;
**no hay modo "no guardar"**; solo **test 24h**, **cancelar**, **borrar**, y
posible retención por plan no documentada en la API. Si la regla es literalmente
"no queda copia en ningún sitio", Mux **no** encaja para reproducirlo; en ese
caso no hay proveedor que reproduzca sin guardar.

---

## 2. Arquitectura

```
   Cliente ── multipart video ──► Microservicio (valida MIME/contenido)
                                             │  relay PUT
                                             ▼
                                         Mux Video API
                                             │ procesa/encoding
                                         Mux almacena el asset
      ◄────── webhook POST /api/v1/mux/webhook ─────────── (firma HMAC verificada)
      │
   GET /api/v1/mux/playback/{id}  ──► URLs HLS/DASH/MP4 + JWT RS256 (signed)
      └─ reproduce desde https://stream.mux.com  (nada se sirve desde este MS)
```

- **No se almacena vídeo.** Solo metadata en SQLite/MySQL (`mux_assets`, `mux_webhook_events`).
- Las reservas y confirmaciones de Direct Upload se conservan para consultar
  registros históricos; las nuevas subidas usan relay.

---

## 3. Requisito CLAVE de cache (leer)

> **Usa `CACHE_DRIVER` PERSISTENTE.** `CACHE_DRIVER=file` (por defecto aquí) o
> `CACHE_DRIVER=redis`. Si hay **varios servidores**, **redis compartido**.
> **NO uses `CACHE_DRIVER=array`**: se **perdería la reserva** entre *solicitar*
> la subida (`POST /api/v1/mux/uploads`) y *confirmarla*
> (`POST /api/v1/mux/uploads/{id}/confirm`), y la confirmación fallaría con
> `reservation_not_found` (aunque se puede reconstruir desde BD si no se perdió).

---

## 4. Instalación

```bash
cd video-microservice
composer install                 # instala laravel/framework 8.83.* + muxinc/mux-php + guzzle
cp .env.example .env             # y rellenar el bloque MUX_* (ver §5)
php artisan key:generate
touch database/database.sqlite   # solo si cambias DB_CONNECTION a sqlite
php artisan migrate              # crea mux_assets + mux_webhook_events
php artisan serve --host=127.0.0.1 --port=8001 # CRM backend usa el puerto 8000
```

**Paquetes instalados por este microservicio:** `muxinc/mux-php` (SDK oficial de
Mux). **Guzzle** (`guzzlehttp/guzzle` 7) ya viene con Laravel. **No** se usa AWS
S3 para vídeo. La instalación del `composer.lock` actual requiere **PHP ^8.2**;
`ext-openssl`, `ext-curl`, `ext-json`, `ext-mbstring`, `ext-fileinfo`.
*(Como señala tu `.env`, el SDK no es estrictamente necesario: `MuxService`
encapsula las llamadas y podría reescribirse con Guzzle; pero la guía oficial de
Laravel de Mux recomienda `muxinc/mux-php`, por eso está instalado.)*

### Opcional: producción
```bash
php artisan config:cache && php artisan route:cache && php artisan optimize
CACHE_DRIVER=redis DB_CONNECTION=mysql ...   # ajusta BD
```

---

## 5. Variables de entorno (`.env`) — tu bloque MUX

```dotenv
MUX_TOKEN_ID=                 # dashboard.mux.com > Settings > API access tokens (read/write Video). OBLIGATORIO
MUX_TOKEN_SECRET=             # secreto del token, se muestra 1 vez. OBLIGATORIO. No es tu contraseña.
MUX_WEBHOOK_SECRET=           # "Signing secret" del webhook. OBLIGATORIO para /webhook. NO es URL/dominio.
MUX_SIGNING_KEY_ID=           # dashboard.mux.com > Settings > Signing keys. Para reproducción firmada.
MUX_SIGNING_KEY_PRIVATE_KEY=  # clave privada RSA en base64 (PEM), tal cual. DISTINTA del token API.

# Opcionales
MUX_PLAYBACK_POLICY=signed    # 'signed' (por defecto) | 'public'
MUX_BASE_URL=https://api.mux.com
MUX_TIMEOUT=300               # seg.
MUX_VIDEO_QUALITY=basic       # basic|plus|premium
MUX_TEST_MODE=false           # test asset 24h (sin coste, máx10s, watermark)
MUX_UPLOAD_TIMEOUT=3600       # seg. URL de subida directa (60..604800)
MUX_CORS_ORIGIN=*             # origen CORS para subir desde navegador
MUX_MAX_UPLOAD_KB=0           # límite propio relay /videos (0=sin límite)
MUX_RESERVATION_TTL=86400
MUX_WEBHOOK_TOLERANCE=300
MUX_WEBHOOK_RATE_LIMIT=600    # peticiones/min por IP para /webhook
MUX_API_RATE_LIMIT=600        # peticiones/min para el resto de /api/v1/mux/* (lo consume el CRM)
CACHE_DRIVER=file             # PERSISTENTE (file/redis). NO array.
MUX_API_AUTH=token            # protección /v1/mux: token|sanctum|none (ver §10)
MUX_API_TOKEN=                # Bearer propio; openssl rand -hex 24
MUX_WEBHOOK_QUEUE=false       # webhook en cola ShouldQueue (ver §10)
MUX_DELETE_AFTER_READY=false  # borrar en Mux tras ready; NO reproducible (ver §10/§1.b)
```

### Mux (dashboard.mux.com)
1. **API access token:** Settings → API access tokens → Create → permisos
   *Mux Video read/write* → copiar `MUX_TOKEN_ID` + `MUX_TOKEN_SECRET`.
2. **Signing key** (para `MUX_PLAYBACK_POLICY=signed`): Settings → Signing keys →
   Create → `MUX_SIGNING_KEY_ID` + privada base64 → `MUX_SIGNING_KEY_PRIVATE_KEY`.
   *Distinta del token API.* Si `signed` y faltan estas, **reproducir responde 503**.
3. **Webhook:** Settings → Webhooks → Create. **URL pública**
   `https://TU_DOMINIO_PUBLICO/api/v1/mux/webhook`. Copiar *Signing secret* a
   `MUX_WEBHOOK_SECRET`. Eventos: `video.upload.*`, `video.asset.*` (mínimo
   `video.upload.*`, `video.asset.created`, `video.asset.ready`, `video.asset.errored`,
   `video.asset.deleted`). **Sin webhook no se actualiza solo a `ready`.**
   **Sin `MUX_WEBHOOK_SECRET`: 503. Firma inválida: 401.**
   **Local:** túnel `ngrok http 8001` / `cloudflared` → URL del túnel +
   `/api/v1/mux/webhook` **en Mux**; localhost no funciona. (El secreto va aparte.)

---

## 6. API del microservicio (`/api/v1/mux`)

**Protección:** salvo `GET /health` y `POST /webhook`, todo `/api/v1/mux/*`
va tras **`mux.auth`** (`MUX_API_AUTH`, §10). `GET /health` público sin secretos.
`POST /webhook` público + **firma HMAC**. `GET /health` no requiere `MUX_API_TOKEN`.

| Método | Ruta | Descripción |
|---|---|---|
| GET | `/health` | Estado; `stores_video:false`, `mux`, `webhook`, `signed_playback_ready`. |
| **POST** | **`/uploads`** | Direct Upload deshabilitado: responde `422`; usa `/videos` para validar el contenido antes de contactar Mux. |
| GET | `/uploads/{upload}` | Estado de la subida en Mux + local + (si hay) asset + reproducción. |
| **POST** | **`/uploads/{upload}/confirm`** | **Confirmar.** Lee **reserva**; consulta Mux; si `asset_created`, persiste asset + devuelve `playback`. `202` si `waiting`; `409` si `errored/cancelled/timed_out` o reserva perdida. |
| DELETE | `/uploads/{upload}/cancel` | Cancelar subida pendiente (Mux `PUT /uploads/{id}/cancel`) + local. |
| **POST** | **`/videos`** | Relay server-side: `multipart` `video`, `title`, `playback_policy`(public\|signed), `video_quality`, `test`. Valida contenido de video, reenvía a Mux y no almacena copia. `max` si `MUX_MAX_UPLOAD_KB`. |
| GET | `/assets` | Lista referencias locales (paginado). |
| GET | `/assets/{asset}` | Asset local + fresco de Mux (`asset_id`, `upload_id`, `passthrough`, `playback_id`). |
| DELETE | `/assets/{asset}` | **Borra en Mux** y marca la referencia local `deleted`; conserva deduplicación de eventos. Si todavía es una subida sin asset, responde 409: usa `/uploads/{upload}/cancel`. |
| **GET** | **`/playback/{id}`** | **URLs de reproducción.** `{id}` = Playback ID / Asset ID / Upload ID / passthrough. `?expires_in=`, `time`,`width`,`height`,`fit_mode`,`playback_restriction_id`. → `hls`,`dash`,`mp4`,`thumbnail`,`storyboard`,`gif`, `tokens{v,t,g,s}`, `mux_player`. Política real del asset (public/signed). **503** si `signed` sin signing key; **410** si el asset local está borrado. |
| GET | `/playback/{id}/token` | JWT suelto. `aud=v\|t\|g\|s\|d`, `expires_in`, extras. **503** si falta signing key. |
| **POST** | **`/webhook`** | **Webhook Mux.** Firma `Mux-Signature` HMAC-SHA256 `t.body`. **503** sin secreto; **401** inválida; 200 + idempotente (`id`). |

### Flujo de subida (lo que pides: "enviar de frente, no almacenar")

**Flujo vigente:** usa solo el relay multipart de abajo; los comandos Direct Upload
que siguen son históricos y ahora responden `422`.

```bash
# LEGACY (deshabilitado): crear Direct Upload
curl -X POST http://127.0.0.1:8001/api/v1/mux/uploads \
  -H 'Content-Type: application/json' \
  -H "Authorization: Bearer $MUX_API_TOKEN" \
  -d '{"cors_origin":"https://tu-frontend.com","passthrough":"clase-123","title":"Mi clase"}'
# → {"data":{"upload_id":"...","upload_url":"https://...","status":"waiting",...},
#    "upload":{"method":"PUT","url":"<UPLOAD_URL>"},
#    "next":{"confirm":".../api/v1/mux/uploads/<ID>/confirm","webhook":".../api/v1/mux/webhook"}}

# LEGACY (deshabilitado): PUT directo a Mux
curl -X PUT -T clase.mp4 "<UPLOAD_URL>" -H "Content-Type: video/mp4"
#   (Este método no está disponible para nuevas cargas.)

# LEGACY: confirmar una subida Direct Upload preexistente
curl -X POST http://127.0.0.1:8001/api/v1/mux/uploads/<ID>/confirm \
  -H "Authorization: Bearer $MUX_API_TOKEN"

# Flujo vigente: relay server-side, valida el contenido y no conserva copia:
curl -X POST http://127.0.0.1:8001/api/v1/mux/videos \
  -H "Authorization: Bearer $MUX_API_TOKEN" -F "video=@clase.mp4" -F "title=Mi clase"
```

### Frontend con Mux Player (reproducción)

```html
<script src="https://cdn.jsdelivr.net/npm/@mux/mux-player"></script>
<mux-player playback-id="PLAYBACK_ID"
            playback-token="JWT_AUD_V" thumbnail-token="JWT_AUD_T" storyboard-token="JWT_AUD_S"></mux-player>
```
Obtén URLs/tokens con `GET /api/v1/mux/playback/{id}`. HLS:
`https://stream.mux.com/{PLAYBACK_ID}.m3u8?token={JWT}`. Con política **public**,
**no** pases `token=` (la URL fallaría). El endpoint también devuelve `mux_player`
listo. Las nuevas subidas deben usar el endpoint relay `/api/v1/mux/videos`.

### Reproducción FIRMADA (`MUX_PLAYBACK_POLICY=signed`, por defecto)
`MUX_PLAYBACK_POLICY` es solo el valor por defecto al CREAR el asset. La política
real se guarda en `mux_assets.playback_policy` y es la que manda al reproducir:
un asset `public` nunca recibe `?token=` (fallaría), y uno `signed` siempre se
firma (aunque el `.env` diga `public`). Assets locales con `status=deleted`
responden **410**; los que no están `ready` o no tienen `playback_id`, **409**.
Si no se indica `expires_in`, se usa el mayor entre 3600 segundos y la duración
del vídeo más 60 segundos, con un máximo de 7 días. Un valor explícito debe
estar entre 60 y 604800; quien lo solicita debe prever la duración y las pausas.
JWT **RS256** con la signing key de Mux. `kid` (cabecera + claim), `sub`=Playback
ID, `aud`, `exp`. **`aud`:** `v` vídeo/subtítulos, `t` thumbnail, `g` GIF, `s`
storyboard, `d` DRM. `exp` debe superar *now + duración del vídeo* (si no, cortes).
Parámetros extra (`time`,`width`,`fit_mode`,`playback_restriction_id`,…) van
**dentro del JWT**, no como query (`?token=` solo). No pongas PII. Firma en
servidor protegido, nunca en cliente. Tokens por audiencia. `playback_restriction_id`
opcional (referrer/user-agent allowlist en Mux). Regenera token al reabrir.
Con `public`, no se firma ni se exige signing key.
**Si `signed` y faltan `MUX_SIGNING_KEY_ID`/`MUX_SIGNING_KEY_PRIVATE_KEY` → 503.**
Sin `MUX_TOKEN_ID`/`MUX_TOKEN_SECRET` → **503 "Mux no está configurado"**.

---

## 7. Webhook Mux

`POST /api/v1/mux/webhook`. Cuerpo crudo. Cabecera
`Mux-Signature: t=<unix>,v1=<hex>`. Verificación **timing-safe**
`hash_equals(HMAC_SHA256("{t}.{raw_body}", MUX_WEBHOOK_SECRET), v1)` +
`|now - t| <= 300`. **503** sin `MUX_WEBHOOK_SECRET`; **401** inválida; **200**
rápido (Mux timeout 5s; reintenta 24h; **duplicados** posibles → idempotente por
`id`; **desorden** posible → no pisar `ready` con estados anteriores; usa
`passthrough`/`upload_id` para correlacionar). Eventos manejados:
`video.upload.created|asset_created|errored|cancelled`, `video.asset.created|
ready|errored|deleted|updated`, `video.asset.static_rendition.*`,
`video.asset.master.*`, `video.asset.track.*`. Los subeventos de tracks, master
y static renditions se reconocen con 200; su metadata se refresca mediante
`GET /assets/{id}`. `video.asset.updated` sí actualiza el snapshot local.
Persiste asset + playback + `passthrough`. (Local: túnel; `mux webhooks listen
--forward-to`, ver docs oficiales.)

---

## 8. "No almacenar" — garantías técnicas

- Ningún `$file->store()`, ni `Storage::put`, ni `fopen` de escritura, ni copia a
  `storage/`, ni blob en BD. Verificado en `MuxVideoController`, `MuxUploadController`.
- Direct Upload está deshabilitado para nuevas subidas; no genera una URL para el cliente.
- Relay: el archivo se valida y se procesa temporalmente por PHP,
  `streamFor(fopen(...,'rb'))`, reenvío, `finally close`,
  sin `unlink` propio (PHP limpia); nada persistido.
- BD `mux_assets` (**MySQL 8.4 / `test_video`, migrado; JSON nativo**): metadata,
  **sin vídeo**. Para **reproducir** lo imprescindible es:
  `playback_id` (URL/JWT `sub`) y `playback_policy` (`public`/`signed`); `status`
  evita servir un asset `deleted`/no listo. **Útiles de gestión/UI, no de
  reproducción:** `asset_id`, `upload_id`, `passthrough`, `source`, `test`,
  `aspect_ratio`, `meta`, `error`, `confirmed`, `reserved_until`,
  timestamps. **Redundantes para playback:** `mux_payload` y `mux_asset`
  (dos copias del JSON completo de Mux), `playback_ids` (duplica
  `playback_id`/`playback_policy` salvo que uses varios IDs), `tracks` (ya va
  en el HLS), `static_renditions`/`mp4_support` (solo para descargar MP4),
  `video_quality`, `resolution_tier`, `max_resolution_tier`,
  `max_stored_resolution` y `max_stored_frame_rate` (estadísticas de encoding).
  `duration` no construye la URL, pero se usa para calcular la expiración
  predeterminada del JWT y evitar cortar vídeos largos. Ver propuesta de §13.
  `mux_webhook_events`: para idempotencia basta `id` (+ `type`/`received_at`);
  `payload` completo es solo auditoría/debug. Migración
  `add_full_metadata_to_mux_assets_table`.
- **Registro histórico de instalación:** se documentó MySQL **8.4.10** con
  `DB_DATABASE=test_video`. La revisión actual usa SQLite en memoria; no vuelve
  a certificar la conexión MySQL ni ejecuta migraciones sobre esa base.
- No se loguean secretos ni vídeos. `.env` (claves Mux) ignorado por git.

---

## 9. Estructura

```
app/Services/Mux/MuxService.php            SDK muxinc/mux-php; crear subida, push, assets, normalizar
app/Services/Mux/MuxPlaybackService.php    URLs + JWT RS256 por audiencia
app/Services/Mux/MuxJwtSigner.php          RS256 con ext-openssl; clave base64/PEM; kid
app/Services/Mux/MuxWebhookVerifier.php    firma webhook HMAC-SHA256 timing-safe + tolerancia
app/Services/Mux/MuxAssetStore.php         persistencia local de referencias (nunca vídeo)
app/Http/Controllers/Api/V1/Mux/*          Upload / Video(relay) / Asset / Playback / Webhook
app/Models/MuxAsset.php, MuxWebhookEvent.php
app/Exceptions/MuxNotConfiguredException.php  -> 503
config/mux.php                             todo desde env
routes/api.php                             /api/v1/mux/*
database/migrations/2026_12_04_00000{1,2}* mux_assets, mux_webhook_events
```

---

## 10. Protección, cola y borrado automático (añadido)

### 10.a. Autenticación delante de `/api/v1/mux/*` — **`mux.auth`** (SANCTUM o TOKEN)

`MUX_API_AUTH` (defecto **`token`**):

- **`token`**: exige **`Authorization: Bearer <MUX_API_TOKEN>`** o cabecera
  **`X-Mux-Token: <MUX_API_TOKEN>`**. Comparación **timing-safe (`hash_equals`)**.
  **401** si falta/es incorrecto. **503** si `MUX_API_AUTH=token` pero
  `MUX_API_TOKEN` vacío. Se generó un token aleatorio en tu `.env`
  (**`openssl rand -hex 24`** para rotar; no se imprime). Compártelo con quien
  llame al MS. El `MUX_API_TOKEN` propio **no** sustituye `MUX_TOKEN_*` de Mux.
- **`sanctum`**: **Laravel Sanctum** (`laravel/sanctum`, ya en Laravel 8).
  Requiere usuario autenticado + token Sanctum; **401** si no. Emite token con
  `php artisan tinker` → `$user->createToken('ms')->plainTextToken`. Migración
  `personal_access_tokens` ya presente.
- **`none`**: sin protección (**no recomendado en producción**).

**Exclusiones IMPORTANTES (no pasan por este middleware):**
- **`POST /api/v1/mux/webhook`**: **Mux no envía ningún token propio**; se
  autentica con **firma HMAC-SHA256 `Mux-Signature` + `MUX_WEBHOOK_SECRET`**
  (503/401). Ponlo en una URL pública; no lo metas tras `MUX_API_AUTH`.
- **`GET /api/v1/mux/health`**: público; **no expone secretos** (solo booleanos).
El endpoint `PUT` directo no forma parte del flujo vigente; solo registros
Direct Upload preexistentes pueden usar la confirmación legacy.
Además sigue el `throttle:api` de Laravel (`MUX_API_RATE_LIMIT`, 600/min por
defecto); puedes poner delante más capas (proxy/gateway, `auth`, etc.).

### 10.b. Cola (`ShouldQueue`) para webhooks — **`MUX_WEBHOOK_QUEUE`**

- Defecto **`false`**: procesa **inline** dentro de transacción y responde 200.
- **`MUX_WEBHOOK_QUEUE=true`**: **verifica la firma**, responde **200 rápido**
  (Mux timeout 5s; reintenta 24h) y despacha **`App\Jobs\ProcessMuxWebhook`**
  (`implements ShouldQueue`, `tries=3`, `backoff=[5,30,120]`, `failed()`).
  Requiere **`QUEUE_CONNECTION` != `sync`** (`redis`/`database`/`sqs`...) +
  **`php artisan queue:work`**. Para `database`, ejecuta `php artisan migrate`
  antes de activar la cola: la migración `2026_12_04_030000_create_jobs_table`
  crea `jobs`. Para Redis, instala/configura `ext-redis` o Predis.
  El job re-verifica **idempotencia por `id`**
  (`MuxWebhookEvent` + `firstOrCreate`). Con `QUEUE_CONNECTION=sync`, "cola" se
  ejecuta inline igualmente.
- Webhook **5 s timeout**, **2xx** necesario, **duplicados** posibles,
  **desorden** posible. En cola no se pierde por lentitud; ante error el job
  reintenta y Mux reintenta si no hubo 2xx.

### 10.c. Borrado automático tras `video.asset.ready` — **`MUX_DELETE_AFTER_READY`**

- Defecto **`false`**. `MUX_DELETE_AFTER_READY=true`: al recibir
  **`video.asset.ready`** se persiste y **se borra el asset EN MUX**
  (`DELETE /video/v1/assets/{id}`) y marca la referencia local `deleted`;
  evento `video.asset.deleted`.
- **AVISO HONESTO:** con esto **NO se podrá REPRODUCIR después**. Mux **no
  permite reproducir sin almacenar** (§1.b). **Incompatible** con la
  reproducción posterior; úsalo solo si el objetivo es no conservar nada.
  **No se borra `test`** (Mux los autoborra a las 24h). Best-effort (no rompe
  el webhook; se loguea sin secretos). Requiere `MUX_TOKEN_*`.
- **Alternativas "no conservar" menos agresivas:** **`MUX_TEST_MODE=true`**
  (test asset 24h, sin coste, watermark 10s) o **`DELETE /api/v1/mux/assets/{id}`
  manual**. Ver §1.b. **`test` + `MUX_DELETE_AFTER_READY`** son combinables
  (test no se toca).

### Variables nuevas
```dotenv
MUX_API_AUTH=token            # token (defecto) | sanctum | none
MUX_API_TOKEN=                # token propio (Bearer/X-Mux-Token); openssl rand -hex 24
MUX_WEBHOOK_QUEUE=false       # cola ShouldQueue; QUEUE_CONNECTION!=sync + queue:work
MUX_DELETE_AFTER_READY=false  # borra en Mux tras ready; NO reproducible después
```

---

## 11. Notas / límites honestos

- **Registro histórico de prueba end-to-end contra `api.mux.com`** (la ruta
  Direct Upload usada entonces ahora está deshabilitada). Con `MUX_TOKEN_*`
  configurados se probó con un vídeo real (`programacion.mp4`, ~960 KB):
  `POST /api/v1/mux/uploads` (`test=true`) → **Direct Upload `waiting`**;
  **`PUT` del fichero DIRECTO a `upload_url`** (HTTP 200, no pasa por el MS);
  `POST /api/v1/mux/uploads/{id}/confirm` → `asset_created` + **asset `ready`** +
  `playback_id`; **reproducción firmada**: `GET /api/v1/mux/playback/{id}` y
  `/token`, **JWT RS256 v/t/g/s**; **HLS master `https://stream.mux.com/{id}.m3u8
  ?token=...` HTTP 200 + `#EXTM3U`**; **no se almacena vídeo** (solo metadata;
  nada nuevo en `storage/`; único `.mp4` es el original tuyo); `DELETE
  /api/v1/mux/assets/{id}` → borrado en Mux + local. **`muxinc/mux-php`
  devuelve `*Response`; se desempaqueta `->getData()`.** `php artisan test`:
  **19 passed**.
- **Webhook contra entrega REAL de Mux NO probado aquí** (requiere URL pública +
  túnel): la **firma HMAC-SHA256** y los manejadores se probaron **sintéticamente**
  con OpenSSL y tests; **503/401** verificados. `MUX_DELETE_AFTER_READY` (webhook→borrado automático) no probado contra entrega
  webhook real, aunque `DELETE /video/v1/assets/{id}` sí lo está. **No inventamos resultados.**
- **JWT RS256 probado y verificado con OpenSSL** contra clave generada y la clave
  base64 de Mux; **firma webhook probada con OpenSSL**. Laravel 8.83.29/PHP 8.2.
- **`mp4`**: devuelve `null` hasta que la metadata contenga un archivo MP4
  estático listo. Se usa el nombre real de `static_renditions.files`, sin
  asumir `capped-1080p.mp4`. Refresca con `GET /assets/{id}` si Mux acaba de
  generar la rendition. La reproducción principal utiliza HLS.
- **`test:true`**: no producción (watermark, 10s, 24h).
- **Retención en Mux** no está expuesta como API en la spec; verifica tu plan.
- **PHP 8.2 + Laravel 8.83**: funciona; pueden aparecer *deprecations* de PHP 8.2
  en `vendor`; recomendado `APP_DEBUG=false` en producción. (`openssl_free_key`
  no-op en PHP 8.) Laravel 8 no recibe soporte oficial actual; hay que planificar
  una migración a una versión con soporte y revisar las dependencias (§13).
- Sanctum `/user` sigue existiendo. `/api/v1/mux/*` (salvo `/webhook` y `/health`)
  va protegido por **`mux.auth`** (`MUX_API_AUTH=token|sanctum|none`, ver §10).
  **`POST /api/v1/mux/webhook` sigue PÚBLICO** para Mux y se autentica con
  **firma HMAC-SHA256**; no lo metas tras token. `Mux solo alcanza /webhook`.

---

## 12. Referencias oficiales verificadas

- Laravel + Mux: https://www.mux.com/docs/frameworks/laravel
- Subida directa: https://www.mux.com/docs/guides/upload-files-directly
- API create-direct-upload: https://www.mux.com/docs/api-reference/video/direct-uploads/create-direct-upload
- Reproducción firmada: https://www.mux.com/docs/guides/secure-video-playback
- Webhooks: https://www.mux.com/docs/core/listen-for-webhooks
- Verificar firma webhook (ejemplo Laravel): https://www.mux.com/docs/core/verify-webhook-signatures
- Especificación OpenAPI: https://www.mux.com/api-spec.json
- SDK PHP: https://github.com/muxinc/mux-php (`muxinc/mux-php`)
- Mux Player / Uploader / UpChunk: `@mux/mux-player`, `@mux/mux-uploader`, `@mux/upchunk`

*Revisadas contra la documentación oficial actual al construir este microservicio.*

---

## 13. Revisión de código y metadatos — 4 de diciembre de 2026

### Correcciones y validación

- Se conserva `deleted` aunque los webhooks lleguen antes de la reserva o fuera
  de orden. El borrado manual mantiene la referencia y los IDs de eventos para
  deduplicación, y rechaza borrar una subida que todavía no tiene asset.
- Reutilizar `passthrough` no sobrescribe otro vídeo. Los snapshots vigentes con
  `playback_ids=[]` limpian el ID revocado; `video.asset.updated` se procesa.
- Se rechaza reproducción local que no esté `ready`; se respetan opciones de
  miniaturas públicas, se validan parámetros y el TTL predeterminado contempla
  la duración. MP4 solo se ofrece cuando hay un archivo estático listo.
- `MUX_API_AUTH` vacío ya no desactiva autenticación: solo `none` lo hace.
- Confirmar conserva `asset_id` aunque la consulta posterior a Mux falle.
  Consultar el asset devuelve también la referencia local ya actualizada.
  Se valida y usa `meta`, respetando los distintos límites de `passthrough`
  (255 caracteres) y `meta.external_id` (128), incluidos textos UTF-8.
- Se añadió la migración `jobs` para la cola `database`; se corrigió la
  coherencia entre `composer.json` y `composer.lock` sin cambiar las versiones
  ni referencias de los 107 paquetes. El requisito PHP coincide con el lock.

**Resultado local:** 58 pruebas / 264 aserciones correctas con SQLite en memoria;
77 archivos PHP sin errores de sintaxis; `composer validate` y
`composer check-platform-reqs` correctos. Las pruebas vacían credenciales Mux
heredadas y utilizan dobles de prueba. No se ejecutaron migraciones en la BD
real ni cargas, borrados o entregas de webhook reales contra Mux en esta revisión.
No se realizaron pruebas de carga ni de concurrencia sobre MySQL.

### Columnas que conservar y columnas que pueden reducirse

| Uso | Columnas | Recomendación |
|---|---|---|
| Construir reproducción HLS pública/firmada | `playback_id`, `playback_policy` | Imprescindibles para este servicio. Las claves de firma son configuración del servidor, no columnas por vídeo. |
| Disponibilidad y expiración | `status`, `duration` | Conservar: estado para impedir reproducción no disponible y duración para calcular el TTL predeterminado. |
| Gestionar vídeos y correlacionar subidas | `id`, `asset_id`, `upload_id`, `passthrough`, `created_at`, `updated_at` | Conservar en un servicio que también sube, confirma y borra. Usar IDs de Mux para búsquedas inequívocas; `passthrough` no es único. |
| Interfaz y operación | `meta`, `aspect_ratio`, `test`, `error`, `source`, `confirmed`, `reserved_until` | Opcionales para HLS; algunas participan en confirmación, diagnóstico o borrado automático. No quitarlas sin adaptar esas funciones. |
| Copias completas de respuesta | `mux_payload`, `mux_asset` | No hacen falta para HLS. Se puede conservar una sola para diagnóstico, o ninguna si no se necesita auditoría de snapshots. Actualmente el código escribe ambas. |
| Varios IDs de reproducción | `playback_ids` | Prescindible si solo gestionas un ID por vídeo; conservar para políticas/IDs múltiples. |
| Pistas y estadísticas de codificación | `tracks`, `mp4_support`, `video_quality`, `resolution_tier`, `max_resolution_tier`, `max_stored_resolution`, `max_stored_frame_rate` | Candidatas a eliminar si no se muestran ni administran; HLS obtiene las pistas desde Mux. `mp4_support` es una opción antigua. |
| Archivo MP4 descargable | `static_renditions` | Conservar si se ofrece MP4: el código consulta el nombre y estado real del archivo. No hace falta para HLS. |

En `mux_webhook_events`, **conservar `id`** para deduplicación y preferiblemente
`type`/`received_at` para seguimiento. El JSON `payload` es auditoría opcional,
no un requisito de reproducción. Evitar borrar los IDs mientras aún pueden
llegar reintentos. No se eliminaron columnas: cualquier reducción necesita una
migración nueva y retirar sus escrituras/casts del modelo y servicios.

Mux documenta que la reproducción usa el Playback ID y, para política firmada,
un JWT cuya expiración cubra la duración: [reproducción segura](https://www.mux.com/docs/guides/secure-video-playback).
Las rendiciones estáticas son una función adicional a HLS:
[MP4 estático](https://www.mux.com/docs/guides/enable-static-mp4-renditions).

### Pendientes antes de producción

- `composer audit` reporta **29 avisos**: 28 en `laravel/framework` y uno en
  `league/flysystem`. Son coincidencias por versión, no 29 vulnerabilidades
  explotables demostradas en estas rutas. También marca abandonados
  `fruitcake/laravel-cors` y `swiftmailer/swiftmailer`. No se actualizaron los
  paquetes durante esta revisión.
- Laravel 8 terminó soporte de seguridad el 24 de enero de 2023; planificar
  migración a una versión soportada y dependencias estables. El lock actual
  usa ramas `8.x-dev` de Laravel y `1.x-dev` de Flysystem.
  [Soporte oficial de Laravel 8](https://laravel.com/docs/8.x/releases).
- Repetir la validación del flujo con un webhook real en un entorno de pruebas
  y comprobar configuración de MySQL, worker y firma en el despliegue.
- Los Playback IDs sin referencia local conservan el comportamiento anterior:
  se usa la política global sin verificar su existencia/política en Mux. Para
  controlar estado, duración y política real, usar assets registrados localmente.

## 14. Alineación con el CRM y mitigación de entrada — 8 de diciembre de 2026

El microservicio local usa `http://127.0.0.1:8001`; el backend CRM usa el puerto
8000. `VIDEO_MICROSERVICE_TOKEN` del CRM debe coincidir con `MUX_API_TOKEN` de
este servicio. El token pertenece exclusivamente a los servidores. Los archivos
R2 los gestiona el CRM; este servicio recibe vídeo temporal y lo reenvía a Mux.

La consulta `GET /api/v1/mux/uploads/{id}` guarda el estado de Mux antes de
consultar su asset. Así, el CRM recibe estados fallidos/cancelados/caducados y
el `asset_id` aunque falte el webhook o la consulta del asset falle temporalmente.
Se conservan los contratos: relay devuelve `data.id` y `reference_id`; estado
de upload devuelve `local`; consulta de asset devuelve `data.local`; reproducción
devuelve `data.hls`. `external_id` se valida con el límite de 128 caracteres de
Mux; `passthrough` admite 255 sin copiar referencias largas a metadata inválida.
`source_app` se conserva localmente.

`ValidateInputKeySize`, instalado antes de `TrimStrings` y
`ConvertEmptyStringsToNull`, limita a 20 MiB el tamaño acumulado de las claves
con sus prefijos de query y JSON/form. Calcula longitudes sin construir esos
prefijos y devuelve 413 si se supera el presupuesto. Mitiga el agotamiento de
recursos [GHSA-8h64-cpq2-9h2g](https://github.com/laravel/framework/security/advisories/GHSA-8h64-cpq2-9h2g)
siguiendo el [presupuesto del parche oficial](https://github.com/laravel/framework/pull/62582).
El presupuesto se aplica a claves, no a bytes de vídeo; no altera el cuerpo
original usado para comprobar la firma Mux ni los archivos multipart.

Validación local: 68 pruebas / 313 aserciones correctas, incluyendo rechazo de
entrada amplificada, límite exacto combinado, reutilización del middleware,
preservación de archivos/cuerpo original, relay y webhooks firmados. La API Mux
y un HLS firmado de un vídeo existente respondieron 200 en consultas de lectura.
No se crearon ni borraron assets y no se ejecutaron migraciones en esta revisión.

Los 29 avisos de `composer audit` siguen registrados por las versiones instaladas
(Laravel `8.x-dev`, versión interna 8.83.29, y Flysystem `1.x-dev`). La mitigación
local no sustituye una migración a versiones mantenidas ni elimina esos avisos.
