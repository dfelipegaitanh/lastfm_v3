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
4. **Fixtures fieles y compartidos (`tests/Fixtures/LastFm/`):**
   - No inventar payloads JSON de memoria ni duplicarlos en cada archivo de test.
   - Construir fixtures reutilizables en `tests/Fixtures/LastFm/*.json` verificando el formato exacto (`#text`, `@attr`, strings numéricos, estructuras por método) contra `lastfm_api_reference.md` en la raíz del repo.
5. **Cobertura con valor real (cero tests cosméticos):**
   - Prohibido inflar con tests de relleno (getters triviales, presencia de `$fillable`, boilerplate de `User`/auth no usado).
   - Probar invariantes de negocio y edge cases: unicidad por `(user, from, play_count_limit)`, idempotencia al re-sincronizar, caché vs `cache: false`, semanas vacías, errores HTTP sin abortar el lote y forma exacta de props Inertia (`assertInertia(...)`).
   - No borrar tests existentes sin aprobación del usuario.
6. **Bugs descubiertos en `app/`:** si al escribir o correr tests detectas un bug real o problema de testabilidad en código de producción (p. ej. mapas estáticos en `PersistWeeklyChartAction`), **no modifiques `app/` por tu cuenta**; repórtalo en tu entrega para aprobación explícita.

## Comandos de ejecución
- Test puntual: `php artisan test --compact tests/Feature/<Archivo>Test.php`
- Filtro por nombre: `php artisan test --compact --filter="nombre del test"`
- Suite completa: `php artisan test --compact`
