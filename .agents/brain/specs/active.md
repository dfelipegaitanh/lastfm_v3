# Spec Activa — `lastfm_v3`

- **Rama actual:** `feat/catalog-review` (creada desde `main` @ `9bf9eae` tras mergear PR #6 `feat/monthly-charts` → `main`; incluye commit `c928674` de refactor en `DeezerClient.php`).
- **Estado verificado en verde (QA `PASS`):**
  - Migraciones `2026_12_12_000002_add_period_to_last_fm_charts_table.php` y `2026_12_13_000001_create_last_fm_catalog_review_objects.php` ya aplicadas en BD local (incluyendo prueba de `migrate:rollback --step=1` y re-migración en verde; vista `last_fm_catalog_review_candidates` consultada con `297` candidatos).
  - **Catalog Review — Fase 1 (Backend + Comando `lastfm:audit-catalog`):** implementados `services.gemini.*` en `config/services.php`, `.env.example`, `GeminiClient` (Interactions API `v1/interactions` con `gemini-4-hydrogen` por defecto, JSON Schema estricto, reglas + 7 ejemplos few-shot y failover/rotación de API keys), `GeminiApiException`, `GeminiServiceProvider`, `TrackNormalizationSuggestionData`, `CatalogReviewStatus`, `LastFmTrackReview`, `CatalogReviewCandidateData`, `CatalogAuditSummaryData`, `AuditCatalogAction`, `AuditCatalog` (`lastfm:audit-catalog`), `ResolveTrackReviewAction` (merge transaccional de tracks/playcounts/tags/álbumes huérfanos) y actualización de `ResetLastFm`.
  - Quality gates completos en verde (`0` errores): `php artisan test --compact` (**99 passed, 806 assertions** — suite existente intacta), `vendor/bin/pint --test` sobre los 16 archivos PHP de Fase 1 (`passed`), y prueba real controlada `GEMINI_MODEL=gemini-4-hydrogen php artisan lastfm:audit-catalog --limit=5 --dry-run` ejecutada con éxito.
- **Pendientes manuales / siguientes pasos:**
  1. Configurar en `.env` `GEMINI_MODEL=gemini-4-hydrogen` y mover las keys extra a `GEMINI_BACKUP_API_KEYS=key2,key3,...`, luego probar `php artisan lastfm:audit-catalog` según criterio del usuario.
  2. **Catalog Review — Fase 2 (tras visto bueno del usuario al comando):** suite completa de tests Pest aislados (`Http::fake()`) para `GeminiClient` (incluyendo failover de keys), vista SQL, `AuditCatalogAction`, `AuditCatalog` y `ResolveTrackReviewAction`.
  3. **Catalog Review — Fase 3 (tras validar Fase 2):** `CatalogReviewController`, rutas Wayfinder y página Inertia `resources/js/pages/catalog/reviews.tsx`.
  4. Sync mensual: implementar `SyncUserMonthlyChartsAction` y completar `SyncMonthlyCharts` (`lastfm:sync-monthly`).
  5. Exportación Last.fm → Deezer (`docs/deezer-integration.md`).
