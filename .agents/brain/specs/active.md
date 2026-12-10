# Spec Activa — `lastfm_v3`

- **Rama actual:** `dev` (creada desde `main` @ `a047316`).
- **Estado verificado en verde (QA `PASS`):**
  - Refactor de DTOs, Enum y Writer completado (`UserProfileData`, `UserChartWindowsData`, `ChartTrackEntryData`, `EnrichedChartTrackData`, `App\Enums\LastFm\ChartSyncStatus`, `ChartSyncResultData`, `SyncRunSummaryData::$totalCharts`, `ChartCatalogWriter`).
  - `LastFmClient::getTrackInfo()` y `getTrackInfoBatch()` unificados con `'autocorrect' => 1` por defecto; `LastFmTrait::getLimit()` usa `$this->fail(...)` y `SyncWeeklyChartsCommandTest` pasa completo.
  - `lastfm_api_reference.md` podado exclusivamente a los 5 endpoints del proyecto (`track.getInfo`, `user.getInfo`, `user.getRecentTracks`, `user.getWeeklyChartList`, `user.getWeeklyTrackChart`).
  - Migración `2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` ya aplicada en BD local (`php artisan migrate --pretend` → `Nothing to migrate.`).
  - Quality gates backend en verde: `vendor/bin/pint --dirty --test` (`passed`), `php artisan test --compact tests/Unit tests/Feature` (**58 passed, 386 assertions**).
  - Deuda externa detectada en Browser (`HomePageBrowserTest`): 4 fallos por *React Hydration Mismatch* en `<ColorSchemeToggle>` (`resources/js/`, registrado en `lessons/gotchas.md`).
- **Pendientes manuales (requieren aprobación del usuario):**
  1. Probar `php artisan lastfm:sync-weekly` contra la API real / BD local.
