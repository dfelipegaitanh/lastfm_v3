# Contrato: `catalog-review` (`lastfm:audit-catalog` + `/catalog/reviews`)

- **Alcance por fases:**
  - **Fase 1 (completada):** Configuración `config/services.php` (`services.gemini.*`), `GeminiClient` (con rotación/failover de API keys), migración de tabla `last_fm_track_reviews` + Vista SQL `last_fm_catalog_review_candidates`, `AuditCatalogAction`, comando `php artisan lastfm:audit-catalog`, `ResolveTrackReviewAction` (merge transaccional) y actualización de `ResetLastFm`.
  - **Fase 1.1 (completada — Resiliencia Deezer & Optimización):** Rate-pacing (`600ms`), manejo por ítem y backoff (`2s → 5s`, máx. 2 reintentos) ante cuota Deezer (`error 4`) en `DeezerClient::searchTracksBatch()`, lote global sin chunk externo y búsqueda estructurada en `AuditCatalogAction`, más retiro de `dd()` temporal.
  - **Fase 1.2 (completada — Velocidad + Barra de Progreso + Validación en Vivo):** Pacing ajustado a `250ms` en `DeezerClient::searchTracksBatch()`, agregado `?Closure $onProgress = null` y barra de progreso nativa (`ProgressBar`) en `AuditCatalog`. Validado en vivo con 2 corridas en frío tras `cache:clear` (`19.02s` / `18.62s`, `63` skipped y `234` para Gemini, `0` errores de cuota).
  - **Fase 1.3 (completada — Refactor `CatalogDeezerVerifier`):** Extraída la lógica de elegibilidad, matching y re-verificación Deezer de `AuditCatalogAction` hacia `app/Services/LastFm/CatalogDeezerVerifier.php`, dejando `AuditCatalogAction` como orquestador puro.
  - **Fase 1.4 (completada — Barra de estado Gemini + Cierre defensivo):** Retirado `dd($suggestions);`, agregado mensaje de lote (`Lote X/Y`) en `AuditCatalogAction::evaluateWithGemini()` vía `?Closure(string, int, int, ?string=): void $onProgress`, formato `%message%` y cierre defensivo de `ProgressBar` en `AuditCatalog.php`.
  - **Fase 1.5 (completada — Resiliencia HTTP 503 / Transitorios Gemini):** `GeminiApiException::isTransientServerError()`, backoff `[2, 5, 10]` s (máx. 3) ante `500/502/503/504/ConnectionException` en `GeminiClient::normalizeTracksBatch(..., ?Closure $onRetry = null)`, aviso de retry en barra y tolerancia por lote (`try/catch` + `Log::warning`) en `AuditCatalogAction` para conservar lotes ya procesados.
  - **Fase 2A (completada — Tests Pest sin Gemini):** `DeezerClientTest` (cuota parcial, error no-cuota en sub-pool, `$onProgress`), `CatalogDeezerVerifierTest`, `CatalogReviewViewAndModelTest` (modelo, DTOs, vista SQL, `ResetLastFm`) y `ResolveTrackReviewActionTest` (`approve` simple, merge transaccional y `dismiss`).
  - **Fase 2B (pendiente — Tests Gemini + Orquestador):** tests Pest para `GeminiClient`, `GeminiApiException`, `TrackNormalizationSuggestionData`, `AuditCatalogAction` y `AuditCatalog` (cuando el usuario valide Gemini en vivo).
  - **Fase 3 (pendiente):** `CatalogReviewController`, rutas Wayfinder y página Inertia `resources/js/pages/catalog/reviews.tsx`.
- **Identidad de dominio aplicada:** `ResolveTrackReviewAction` opera sobre `last_fm_track_playcounts` por `last_fm_chart_id` (índice único `lfm_playcounts_chart_track_unique`), sumando `playcount` y preservando el mejor `rank` no nulo sin cruzar ni alterar `user`, `period` ni `play_count_limit` de `last_fm_charts`.

---

## 1. Configuración Gemini (`config/services.php` & `.env.example`)

- `config/services.php` (`'gemini' => [...]`):
  - `api_key`: `env('GEMINI_API_KEY')`
  - `backup_api_keys`: array de strings no vacíos parseados de `env('GEMINI_BACKUP_API_KEYS', '')` (separados por coma)
  - `url`: `env('GEMINI_API_URL', 'https://generativelanguage.googleapis.com/v1')`
  - `model`: `env('GEMINI_MODEL', 'gemini-4-hydrogen')`
  - `timeout`: `(int) env('GEMINI_TIMEOUT', 60)`

---

## 2. Esquema de BD y Vista SQL (`2026_12_13_000001_create_last_fm_catalog_review_objects.php`)

### Tabla `last_fm_track_reviews` (`App\Models\LastFmTrackReview`)
- `id`: PK
- `last_fm_track_id`: `foreignIdFor(LastFmTrack::class, 'last_fm_track_id')->index()`
- `status`: `varchar(16)` default `'pending'`, index, cast `CatalogReviewStatus`
- `suggested_artist_name`: `varchar(255)` nullable
- `suggested_album_name`: `varchar(255)` nullable
- `suggested_track_name`: `varchar(255)` nullable
- `reason`: `text`
- `confidence`: `decimal(4, 3)` default `0` (cast `float`)
- `deezer_track_id`: `unsignedBigInteger` nullable (cast `integer`)
- `deezer_artist_name`: `varchar(255)` nullable
- `deezer_album_name`: `varchar(255)` nullable
- `deezer_track_title`: `varchar(255)` nullable
- `deezer_verified`: `boolean` default `false`, index (cast `boolean`)
- `timestamps()`

### Vista SQL `last_fm_catalog_review_candidates`
```sql
CREATE VIEW last_fm_catalog_review_candidates AS
SELECT
    t.id AS track_id,
    a.id AS artist_id,
    a.name AS artist_name,
    al.id AS album_id,
    al.name AS album_name,
    t.name AS track_name,
    t.needs_review
FROM last_fm_tracks t
INNER JOIN last_fm_artists a ON a.id = t.last_fm_artist_id
LEFT JOIN last_fm_albums al ON al.id = t.last_fm_album_id
WHERE NOT EXISTS (
    SELECT 1
    FROM last_fm_track_reviews r
    WHERE r.last_fm_track_id = t.id
      AND r.status IN ('pending', 'dismissed')
)
AND (
    t.needs_review = 1
    OR t.name LIKE '%(%' OR t.name LIKE '%)%'
    OR t.name LIKE '%[%' OR t.name LIKE '%]%'
    OR al.name LIKE '%(%' OR al.name LIKE '%)%'
    OR al.name LIKE '%[%' OR al.name LIKE '%]%'
)
```

---

## 3. Enums y DTOs PHP (Fase 1)

### `App\Enums\LastFm\CatalogReviewStatus` (string)
- `Pending = 'pending'`
- `Approved = 'approved'`
- `Dismissed = 'dismissed'`

### `App\Data\Gemini\TrackNormalizationSuggestionData` (`final readonly`)
- `trackId`: `int`
- `action`: `string` (`'keep' | 'fix' | 'uncertain'`)
- `suggestedArtist`: `?string`
- `suggestedAlbum`: `?string`
- `suggestedTrack`: `?string`
- `reason`: `string`
- `confidence`: `float`

### `App\Data\LastFm\CatalogReviewCandidateData` (`final readonly`)
- `trackId`: `int`
- `artistId`: `int`
- `artistName`: `string`
- `albumId`: `?int`
- `albumName`: `?string`
- `trackName`: `string`
- `needsReview`: `bool`

### `App\Data\LastFm\CatalogAuditSummaryData` (`final readonly`)
- `candidatesInspected`: `int`
- `skippedByDeezer`: `int`
- `sentToGemini`: `int`
- `keptByGemini`: `int`
- `reviewsCreated`: `int`
- `deezerVerifiedCount`: `int`
- `dryRun`: `bool`

---

## 4. Invariantes de Merge (`ResolveTrackReviewAction`)
Dentro de `DB::transaction()`:
1. Resuelve `LastFmArtist` destino (`firstOrCreate(['name' => ...])`, respetando `lfm_artists_name_unique`).
2. Resuelve `LastFmAlbum` destino (`firstOrCreate(['last_fm_artist_id' => ..., 'name' => ...])`, respetando `lfm_albums_artist_name_unique`).
3. Si existe otro `LastFmTrack` con `(last_fm_artist_id, last_fm_album_id, name)` (`lfm_tracks_artist_album_name_unique`):
   - Fusiona `last_fm_track_playcounts` por `last_fm_chart_id` (sumando `playcount`, conservando el menor `rank` no nulo, eliminando la fila origen o reasignando `last_fm_track_id`).
   - Migra `last_fm_tag_last_fm_track` con `insertOrIgnore` y borra pivots viejos.
   - Reasigna `$review->last_fm_track_id` al track destino con `status = approved` y elimina el track origen duplicado.
4. Si no existe track destino, actualiza `last_fm_artist_id`, `last_fm_album_id`, `name` y `needs_review = false` en el track actual y marca `$review` como `approved`.
5. Elimina el álbum anterior si quedó con `0` tracks.

---

## 5. Fases 1.1, 1.2, 1.3, 1.4 y 1.5 — Resiliencia Deezer/Gemini, Velocidad, Progreso & `CatalogDeezerVerifier` — Completadas

### Implementación aplicada
1. **`App\Clients\DeezerClient::searchTracksBatch(array $queries, int $concurrency = 5, ?Closure $onProgress = null): array`:**
   - Procesa cada respuesta del `Http::pool` en `try/catch (DeezerApiException)` independiente: cachea (`Cache::put`) y conserva todas las respuestas válidas del sub-pool aunque alguna hermana falle.
   - Aplica *rate pacing* entre sub-pools consecutivos del mismo pase (`Sleep::for(250)->milliseconds()`).
   - Ante `DeezerApiException::isQuotaExceeded()` (`code === 4` o `HTTP 429`), espera backoff (`[2, 5]` segundos) y reintenta **solo las keys fallidas** hasta `2` veces sin cachear el error; errores no-cuota se lanzan tras terminar de cachear hermanos del sub-pool.
   - Emite avance mediante `$onProgress(count($results), $totalQueries)` tras leer caché inicial y al cerrar cada sub-pool.
2. **`App\Services\LastFm\CatalogDeezerVerifier` (`final readonly`):**
   - Concentra `EDITION_TAGS`, `canSkip()`, `hasValidAlbum()`, `isMissingOrUnknownAlbum()`, `findExactMatch()`, `filterVerified()` (etiqueta `'deezer_prefilter'`) y `reverifyProposals()` (etiqueta `'deezer_reverify'`, búsqueda estructurada `'artist'` + `'track'` con `'limit' => 3`), enviando el lote completo `$queries` en una sola llamada a `DeezerClient::searchTracksBatch()`.
3. **`App\Exceptions\GeminiApiException` & `App\Clients\GeminiClient::normalizeTracksBatch(array $candidates, ?Closure $onRetry = null): Collection`:**
   - `GeminiApiException::isTransientServerError()` detecta HTTP `500/502/503/504`, códigos `UNAVAILABLE`/`INTERNAL`/`DEADLINE_EXCEEDED` y mensajes `'high demand'`/`'try again later'`/`'temporarily unavailable'`.
   - `normalizeTracksBatch()` usa contadores independientes (`$keyAttempts` y `$transientAttempts`): reintenta hasta `3` veces con `Sleep::for([2, 5, 10])` ante `ConnectionException` o `isTransientServerError()`, y rota key ante `isRetryableWithAnotherKey()` notificando vía `$onRetry`.
4. **`App\Actions\LastFm\AuditCatalogAction` & `App\Console\Commands\AuditCatalog`:**
   - `AuditCatalogAction` inyecta `CatalogDeezerVerifier` + `GeminiClient` (sin depender de `DeezerClient`), conserva `limit = 300` en `execute(..., ?Closure $onProgress = null)` (`@param ?Closure(string, int, int, ?string=): void $onProgress`) y delega Paso 1 y Paso 3 en `$this->deezerVerifier`. En `evaluateWithGemini()`, emite `'Lote X/Y'` (y eventos `onRetry`), envuelve `normalizeTracksBatch()` en `try/catch (GeminiApiException)` con `Log::warning` y continúa conservando los lotes exitosos (`Lote X/Y · omitido`).
   - `AuditCatalog` muestra barra de progreso nativa Symfony (`ProgressBar`) por etapa (`deezer_prefilter`, `gemini`, `deezer_reverify`) con `%message%` (`' · Lote X/Y'`) y cierre defensivo de `$progressBar` tras `$auditAction->execute(...)`.
   - **Diferido para Fase 2 / backlog:** `findExactMatch()` mantiene comparación estricta por `artistName` + `trackName` (sin validar `albumName`), el caché conserva `services.deezer.cache_ttl` (`86400`), alinear PHPDoc `?string=` en `CatalogDeezerVerifier` y `: void` en closure `onRetry` de `AuditCatalogAction` para PHPStan/Larastan, y en `GeminiClient:213` mostrar `apiErrorCode` cuando status sea `200`.

---

## 6. Contrato Inertia / Wayfinder (Reservado para Fase 3)
- **Página:** `Inertia::render('catalog/reviews')` ↔ `resources/js/pages/catalog/reviews.tsx`
- **Rutas:** `catalog.reviews.index`, `catalog.reviews.approve`, `catalog.reviews.dismiss`, `catalog.reviews.approve-verified`
- **DTOs pendientes en Fase 3:** `CatalogReviewItemData` ↔ `CatalogReviewItem`, `CatalogReviewSummaryData` ↔ `CatalogReviewSummary`.
