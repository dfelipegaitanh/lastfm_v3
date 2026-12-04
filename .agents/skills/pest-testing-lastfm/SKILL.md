---
name: pest-testing-lastfm
description: >-
  Guides writing and running isolated Pest 4 tests for lastfm_v3. Use when creating feature or unit
  tests for LastFmSyncWeekly, FetchWeeklyTracksAction, PersistWeeklyChartAction, LastFmClient,
  models, DTOs, or Inertia controllers.
---

# Testing con Pest 4 en `lastfm_v3`

## Entorno seguro de pruebas
- `phpunit.xml` ejecuta con SQLite `:memory:`, `CACHE_STORE=array` y `QUEUE_CONNECTION=sync`. Correr `php artisan test` **nunca** toca la BD MySQL local ni la caché `file` real de Last.fm.
- Crear tests con `php artisan make:test --pest <NombreTest> --no-interaction` (o `--unit`).

## Reglas críticas de aislamiento (obligatorias)
1. **Prohibido golpear la API real de Last.fm:** todo test que toque `LastFmClient`, `FetchWeeklyTracksAction` o `LastFmSyncWeekly` DEBE usar `Http::fake([...])` cubriendo `ws.audioscrobbler.com*` y validar que no salen requests inesperados (`Http::preventStrayRequests()`).
2. **Resetear estado estático en `beforeEach()`:**
   - Llamar `LastFmClient::resetCallLog()` antes de cada test.
   - Tener en cuenta que `PersistWeeklyChartAction` conserva mapas `private static` (`$artistIdMap`, `$albumIdMap`, `$trackIdMap`, `$tagIdMap`, `$trackTagsSyncedMap`) durante todo el proceso PHP. Si un test usa `RefreshDatabase` y ejecuta múltiples casos sobre `PersistWeeklyChartAction`, los IDs cacheados pueden quedar obsoletos; usar datos distintos por test o exponer/invocar un reset limpio cuando se refactorice la Action.
3. **Config controlada:** fijar `config()->set('services.lastfm.key', 'test-api-key')` y `config()->set('services.lastfm.user', 'testuser')` en el test. Jamás copiar claves reales del `.env`.
4. **Cobertura con valor real:**
   - Probar invariantes de negocio: unicidad por `(user, from, play_count_limit)`, idempotencia al re-sincronizar, manejo de semanas vacías, manejo de errores HTTP sin abortar el lote, y forma exacta de props Inertia (`assertInertia(...)`).
   - No borrar tests existentes sin aprobación del usuario.

## Comandos de ejecución
- Test puntual: `php artisan test --compact tests/Feature/<Archivo>Test.php`
- Filtro por nombre: `php artisan test --compact --filter="nombre del test"`
- Suite completa: `php artisan test --compact`
