# Spec Activa — `lastfm_v3`

- **Rama actual:** `feat/ai-software-factory` (creada limpia desde `87f2086e`).
- **Estado del código de aplicación:**
  - Pipeline `php artisan lastfm:sync-weekly {user?} {--limit=}` funcional, refactorizado y limpio con 7 tablas `last_fm_*`, `FetchWeeklyTracksAction`, `PersistWeeklyChartAction` y `LastFmClient` cacheado.
  - Frontend aún en estado base (`GET /` → `welcome.tsx` estático).
  - Infraestructura de **AI Software Factory + Brain + Skills** recién instalada desde cero.
- **Próximos pasos sugeridos (esperando prioridad del usuario):**
  1. **Blindar el baseline con tests Pest reales** (`LastFmClient`, `FetchWeeklyTracksAction`, `PersistWeeklyChartAction`, `LastFmSyncWeekly` usando `Http::fake()` y SQLite `:memory:`) antes de volver a refactorizar el sync o agregar nuevas features.
  2. **Introducir DTOs tipados** (`app/Data/LastFm/`) de forma incremental y verificada por QA.
  3. **Construir la primera vista real de estadísticas** usando el flujo Contract-First (`contracts/` → `backend-developer` → `frontend-developer` → `qa-engineer`).
