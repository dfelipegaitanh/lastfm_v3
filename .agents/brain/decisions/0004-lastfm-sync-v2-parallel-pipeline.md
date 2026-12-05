# ADR-0004: Pipeline `lastfm:sync-weekly-v2` paralelo, set-based y caché aislada `lastfm:v2:*`

- **Estado:** Aceptado e implementado (rama `feat/lastfm-sync-v2`)
- **Contexto:** El pipeline original (`lastfm:sync-weekly` + `FetchWeeklyTracksAction` + `PersistWeeklyChartAction`) sufría N+1 en BD (`firstOrCreate` 1x1), estado `static` global, matching de álbumes/tracks por `mbid`, llamadas redundantes a `track.getinfo` y caché legacy `lfm.*` en producción. Se necesitaba una arquitectura nueva sin borrar ni romper nada existente.
- **Decisión:**
  1. Mantener intactos `lastfm:sync-weekly`, `FetchWeeklyTracksAction`, `PersistWeeklyChartAction`, migraciones previas y sus 42 tests.
  2. Crear `lastfm:sync-weekly-v2` (`SyncWeeklyChartsV2`) respaldado por DTOs `readonly` (`app/Data/LastFm/`), `LastFmApiException`, Services sin estado `static` (`LastFmSyncTelemetry`, `TrackMetadataResolver` 3 niveles, `WeeklyChartCatalogWriter` set-based O(1) en `DB::transaction()`), y Actions desacopladas (`DiscoverWeeklyChartsAction`, `SyncUserWeeklyChartsAction`).
  3. Aislar la caché v2 bajo `lastfm:v2:{method}:{sha256(canonical_json_params)}` en `LastFmClient` (sin mezclar con `lfm.*`), con `cache: false` real y `Http::pool()` en `fetchTrackMetadataBatch()`.
  4. Agregar migración aditiva (`2026_12_04_000001_upgrade_last_fm_catalog_indexes.php`) con `UNIQUE` reales en `last_fm_albums` y `last_fm_tracks` + índice `(last_fm_artist_id, name)`.
- **Consecuencias:**
  - Ambos pipelines coexisten en verde (`84` tests Pest, `615` assertions).
  - Antes de correr `php artisan migrate` en BD local, revisar `migrate --pretend` y verificar ausencia de duplicados históricos en `last_fm_albums` / `last_fm_tracks`.
