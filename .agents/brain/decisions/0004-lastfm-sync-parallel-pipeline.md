# ADR-0004: Pipeline `lastfm:sync-weekly` paralelo, set-based y caché `lastfm:*`

- **Estado:** Aceptado e implementado (desversionado en rama `dev`)
- **Contexto:** La implementación inicial del sync sufría N+1 en BD, estado `static` global, matching por `mbid` y llamadas redundantes a `track.getinfo`. Se diseñó una arquitectura paralela con DTOs, `Http::pool()` y persistencia set-based, y luego se retiró el código legacy y todo sufijo de versionado.
- **Decisión:**
  1. `SyncWeeklyCharts` (`lastfm:sync-weekly`) respaldado por DTOs `readonly` (`app/Data/LastFm/`), `LastFmApiException`, Services sin estado `static` (`LastFmSyncTelemetry`, `TrackMetadataResolver` 3 niveles, `WeeklyChartCatalogWriter` set-based `O(1)` en `DB::transaction()`), y Actions desacopladas (`DiscoverWeeklyChartsAction`, `SyncUserWeeklyChartsAction`).
  2. Caché determinista bajo `lastfm:{method}:{sha256(canonical_json_params)}` (`LastFmClient::CACHE_PREFIX`) con `cache: false` real en `fetchWeeklyChartWindows()` y `Http::pool()` en `fetchTrackMetadataBatch()`.
  3. Migración `2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` con `UNIQUE` reales en `last_fm_albums` y `last_fm_tracks` + índice `(last_fm_artist_id, name)`.
- **Consecuencias:**
  - Arquitectura única y uniforme (`60` tests Pest, `480` assertions).
  - Antes de correr `php artisan migrate` en BD local, revisar `migrate --pretend` y verificar ausencia de duplicados históricos en `last_fm_albums` / `last_fm_tracks`.
