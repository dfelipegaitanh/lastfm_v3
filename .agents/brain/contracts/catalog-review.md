# Contrato: `catalog-review` (`lastfm:audit-catalog` + `/catalog/reviews`)

- **Alcance por fases:**
  - **Fase 1 (actual):** Configuración `config/services.php` (`services.gemini.*`), `GeminiClient` (con rotación/failover de API keys), migración de tabla `last_fm_track_reviews` + Vista SQL `last_fm_catalog_review_candidates`, `AuditCatalogAction`, comando `php artisan lastfm:audit-catalog`, `ResolveTrackReviewAction` (merge transaccional) y actualización de `ResetLastFm`.
  - **Fase 2 (pendiente):** Suite completa de tests Pest para todos los componentes de Fase 1.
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

## 5. Contrato Inertia / Wayfinder (Reservado para Fase 3)
- **Página:** `Inertia::render('catalog/reviews')` ↔ `resources/js/pages/catalog/reviews.tsx`
- **Rutas:** `catalog.reviews.index`, `catalog.reviews.approve`, `catalog.reviews.dismiss`, `catalog.reviews.approve-verified`
- **DTOs pendientes en Fase 3:** `CatalogReviewItemData` ↔ `CatalogReviewItem`, `CatalogReviewSummaryData` ↔ `CatalogReviewSummary`.
