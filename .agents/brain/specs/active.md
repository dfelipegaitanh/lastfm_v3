# Spec Activa — `lastfm_v3`

- **Rama actual:** `dev` (creada desde `main` @ `a047316`).
- **Estado verificado en verde (QA `PASS`):**
  - Refactor de DTOs, Enum y Writer completado (`UserProfileData`, `UserChartWindowsData`, `ChartTrackEntryData`, `EnrichedChartTrackData`, `App\Enums\LastFm\ChartSyncStatus`, `ChartSyncResultData`, `SyncRunSummaryData::$totalCharts`, `ChartCatalogWriter`).
  - `LastFmClient::getTrackInfo()` y `getTrackInfoBatch()` unificados con `'autocorrect' => 1` por defecto; `LastFmTrait::getLimit()` usa `$this->fail(...)` y `SyncWeeklyChartsCommandTest` pasa completo.
  - `lastfm_api_reference.md` podado exclusivamente a los 5 endpoints del proyecto (`track.getInfo`, `user.getInfo`, `user.getRecentTracks`, `user.getWeeklyChartList`, `user.getWeeklyTrackChart`).
  - Migración `2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` ya aplicada en BD local (`php artisan migrate --pretend` → `Nothing to migrate.`).
  - Bandera `needs_review` en `last_fm_tracks` (`2026_12_12_000001_add_needs_review_to_last_fm_tracks_table.php`, `LastFmTrack`, `TrackMetadataData::$needsReview`, cero caché en errores de `LastFmClient::resolveBatch()`, `TrackMetadataResolver` y `ChartCatalogWriter`) y ajuste de aserción en `SyncWeeklyChartsCommandTest.php:114` (`expectsOutputToContain`) verificados con QA `PASS`.
  - Fix de hidratación SSR en `<ColorSchemeToggle>` (`resources/js/pages/welcome.tsx`) con `React.useSyncExternalStore` + `npm run build` compilado en `public/build/`.
  - Cliente HTTP Deezer completo (`App\Clients\DeezerClient`, `DeezerServiceProvider`, `DeezerApiException`, `DeezerSearchOrder`, 6 DTOs en `app/Data/Deezer/`, bloque `'deezer'` en `config/services.php` + `.env.example`, 17 fixtures y 25 tests en `tests/{Unit,Feature}/Deezer/`) + guía de integración en `docs/deezer-integration.md`, verificados con QA `PASS`.
  - Granularidad `period` en `last_fm_charts`: enum `App\Enums\LastFm\ChartPeriod` (`Monthly`/`Weekly`), migración `2026_12_12_000002_add_period_to_last_fm_charts_table.php` (pendiente de correr en BD local), `LastFmChart` (`existingCharts`/`forChart` con default `ChartPeriod::Weekly` para compatibilidad con `LastFmSyncWeekly`), `UserChartWindowsData`, `SyncRunSummaryData`, `DiscoverWeeklyChartsAction` y `SyncUserWeeklyChartsAction` verificados con QA `PASS`.
  - Quality gates completos en verde (`0` errores): `php artisan test --compact` (**96 passed, 794 assertions** — Unit + Feature + Browser), `vendor/bin/pint --dirty --test` + Pint sobre archivos nuevos, `npx tsc --noEmit`, `npx eslint resources/js`.
- **Pendientes manuales / siguientes pasos:**
  1. Correr `php artisan migrate` en BD local para aplicar `2026_12_12_000002_add_period_to_last_fm_charts_table.php` (SQL ya validado con `--pretend`).
  2. Continuar paso a paso el sync mensual de charts (`SyncChatsByMonth.php` → renombrar a `SyncMonthlyCharts`, `DiscoverMonthlyChartsAction`, `SyncUserMonthlyChartsAction` y tests).
  3. Probar `php artisan lastfm:sync-weekly` contra la API real / BD local (y limpiar si hace falta caché viejo con fallbacks cacheados antes de este cambio).
  4. Para avanzar con la exportación Last.fm → Deezer (`docs/deezer-integration.md`): definir migraciones (`deezer_track_matches`, `deezer_playlists`), `ResolveDeezerTracksAction` y comando `deezer:export-weekly {user?} {--limit=} {--dry-run}`.
