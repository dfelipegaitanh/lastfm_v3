# Suite de Tests & Quality Gates

Documentación técnica de la estrategia de pruebas automatizadas sobre **Pest 4**, **Pest Browser (Playwright)** y análisis estático en **LastFM v3**.

> [← Volver a la Ficha Técnica Global](../ficha-tecnica.md) · [README](../../README.md)

---

## 1. Arquitectura de Aislamiento

La suite completa está configurada en [`phpunit.xml`](../../phpunit.xml) y [`tests/Pest.php`](../../tests/Pest.php) para ejecutarse sin tocar la base de datos local MySQL, la caché `file` ni la API real de Last.fm:

```mermaid
flowchart LR
    Runner["Pest 4 Runner\n60 tests / 480 assertions"] --> Env["Entorno phpunit.xml\nSQLite :memory: + CACHE_STORE=array\nQUEUE_CONNECTION=sync"]
    Runner --> Unit["Unit Suite (8 tests)\nDTOs + Cache Keys"]
    Runner --> Feature["Feature Suite (46 tests)\nHTTP + Modelos + Pipeline"]
    Runner --> Browser["Browser Suite (6 tests)\nPlaywright Chromium Real"]

    Feature --> Helper["LastFmTestHelper\nconfig dummy + forgetInstance\n+ 14 JSON Fixtures"]
    Feature --> FakeHTTP["Http::preventStrayRequests()\nHttp::fake() + Sleep::fake()"]
    Browser --> Build["public/build/manifest.json\n(Vite 8 / rolldown)"]
    Browser --> AppServe["Servidor embebido Pest Browser\nGET / en Chromium"]
```

### Reglas de aislamiento activas

- **Cero red externa:** todos los tests HTTP/pipeline activan `Http::preventStrayRequests()` y responden con `Http::fake()` usando los 14 fixtures de `tests/Fixtures/LastFm/`.
- **Cero secretos:** [`LastFmTestHelper::configure()`](../../tests/Support/LastFmTestHelper.php) inyecta valores controlados (`'key' => 'test-api-key'`, `'user' => 'testuser'`) y limpia el singleton de `LastFmClient` antes de cada test.
- **Reintentos rápidos:** las pruebas de error HTTP 500 usan `Sleep::fake()` para que `retry(2, 200, throw: false)` ejecute sus reintentos sin esperas reales.
- **Query params reales:** `LastFmTestHelper::queryParams($request)` extrae el query string real de `$request->url()` para validar `api_key`, `format=json` y `method` inyectados vía `withQueryParameters()`.

---

## 2. Inventario Exacto de Tests (`60` tests / `480` assertions)

### 2.1 Unit (`tests/Unit/` — `8` tests)

| Archivo | Tests | Cobertura principal |
| :--- | :---: | :--- |
| [`ExampleTest.php`](../../tests/Unit/ExampleTest.php) | `1` | Test base de Pest (`expect(true)->toBeTrue()`) |
| [`LastFm/LastFmClientCacheKeyTest.php`](../../tests/Unit/LastFm/LastFmClientCacheKeyTest.php) | `2` | Determinismo de `cacheKey()` independiente del orden de parámetros bajo el prefijo `lastfm:` (`CACHE_PREFIX`) y unicidad por método/parámetro |
| [`LastFm/LastFmDataTransferObjectsTest.php`](../../tests/Unit/LastFm/LastFmDataTransferObjectsTest.php) | `5` | Hidratación y fallbacks de `LastFmUserProfileData`, `ChartWindowData`, `WeeklyTrackEntryData`, `TrackMetadataData` (`UNKNOWN_ALBUM`, single-tag quirk, título vacío) y `EnrichedWeeklyTrackData` |

### 2.2 Feature (`tests/Feature/` — `46` tests)

| Archivo | Tests | Cobertura principal |
| :--- | :---: | :--- |
| [`ExampleTest.php`](../../tests/Feature/ExampleTest.php) | `1` | Respuesta HTTP `200` en `GET /` |
| [`HomePageTest.php`](../../tests/Feature/HomePageTest.php) | `6` | Render Inertia `'welcome'` sin auth + prop compartida `name`, `<meta name="color-scheme">` + script anti-FOUC en HTML inicial, rechazo `405` en `POST`/`PUT`/`DELETE` (dataset), y verificación en disco de las 12 imágenes de artistas |
| [`LastFm/LastFmChartModelTest.php`](../../tests/Feature/LastFm/LastFmChartModelTest.php) | `4` | Aislamiento estricto por `(user, play_count_limit)` en `existingCharts()`, `forChart()` + `markAsSynced()`, restricción única `lfm_charts_user_from_limit_unique` y seeder `ResetLastFm` preservando `users` |
| [`LastFm/LastFmCatalogModelsTest.php`](../../tests/Feature/LastFm/LastFmCatalogModelsTest.php) | `3` | Cast boolean de `LastFmChart::$synced`, relaciones Eloquent (`tracks()`, `trackPlaycounts()`, `BelongsTo` con FKs explícitas), scope `LastFmTrack::byArtistName()` y restricciones únicas por `(artist, name)` y `(artist, album, name)` sin `mbid` |
| [`LastFm/LastFmClientTest.php`](../../tests/Feature/LastFm/LastFmClientTest.php) | `10` | Singleton en `LastFmServiceProvider`, llaves de caché `lastfm:*`, `fetchWeeklyChartWindows()` sin caché + single-object quirk, `fetchUserProfile()` + `fetchWeeklyTrackEntries()`, errores lógicos HTTP 200 y HTTP 500 (`LastFmApiException` sin cachear ni filtrar `api_key`), `api_key` faltante sin `TypeError`, `Http::pool()` en `fetchTrackMetadataBatch()` y telemetría por instancia |
| [`LastFm/SyncUserWeeklyChartsActionTest.php`](../../tests/Feature/LastFm/SyncUserWeeklyChartsActionTest.php) | `3` | Orquestación desacoplada de CLI (`WeekSyncStatus` + callback + telemetría), recuperación ante fallos por semana sin abortar el lote y reutilización de caché RAM entre semanas |
| [`LastFm/SyncWeeklyChartsCommandTest.php`](../../tests/Feature/LastFm/SyncWeeklyChartsCommandTest.php) | `9` | Flujo completo `lastfm:sync-weekly`, defaults de configuración, exit code `FAILURE` sin usuario o con `--limit <= 0` (dataset `0`, `-5`), omisión de semanas `synced`, aislamiento por `(user, play_count_limit)`, tolerancia a HTTP 500/errores lógicos y salida de telemetría con `show_logs` |
| [`LastFm/TrackMetadataResolverTest.php`](../../tests/Feature/LastFm/TrackMetadataResolverTest.php) | `5` | Colección vacía (`0` HTTP / `0` SQL), resolución desde BD local, caché RAM Nivel 1, combinación RAM + DB + API batch y ausencia de estado `static` |
| [`LastFm/WeeklyChartCatalogWriterTest.php`](../../tests/Feature/LastFm/WeeklyChartCatalogWriterTest.php) | `5` | Conteo constante `O(1)` de queries SQL independiente del volumen, idempotencia y deduplicación intra-semana, cero duplicados si cambia `mbid`, rollback transaccional ante fallo y cero propiedades `static` |

### 2.3 Browser E2E (`tests/Browser/` — `6` tests en Chromium real)

Archivo: [`tests/Browser/HomePageBrowserTest.php`](../../tests/Browser/HomePageBrowserTest.php)

1. **Render Zero-Login, tabla accesible y prioridad LCP:** `assertNoSmoke()`, `assertNoBrokenImages()`, estructura semántica (`role="region"`, `tabindex="0"`, `<caption>`, `<th scope="col|row">`), los 3 artistas, carga real de miniaturas (`naturalWidth > 0`) y `loading="eager"` + `fetchpriority="high"` en Metallica vs `lazy`/`auto` en el resto.
2. **`ColorSchemeToggle` en modo sistema claro (`->inLightMode()`):** estado `Auto`, clic → `'dark'` (`Fijo`), persistencia tras `refresh()` (script anti-FOUC + React), segundo clic → borra `localStorage` y vuelve a `'light dark'` (`Auto`).
3. **`ColorSchemeToggle` en modo sistema oscuro (`->inDarkMode()`):** clic → `'light'` (`Fijo`), segundo clic → vuelve a `'light dark'` (`Auto`).
4. **Sincronización entre pestañas (`StorageEvent`):** eventos `storage` actualizan botón y `<meta name="color-scheme">` en vivo.
5. **`ArtistGalleryHoverCard` (Radix HoverCard + Embla Carousel):** hover en `Metallica` abre `HoverCardContent` (`1 / 4`, 4 fotos reales cargadas), navegación `Next` → `2 / 4`, `Previous` → `1 / 4`, dot `Ir a foto 4` → `4 / 4`, loop de vuelta a `1 / 4` y verificación independiente de `BABYMONSTER` (`.png`).
6. **Responsive móvil (`->on()->mobile()`):** contenedor de tabla con scroll horizontal real (`overflowX === 'auto'` y `scrollWidth > clientWidth`) y badge de estadísticas oculto.

---

## 3. Fixtures Compartidos (`tests/Fixtures/LastFm/` — 14 archivos)

- **Usuario y ventanas semanales:** `user_getinfo.json`, `user_getweeklychartlist.json`, `user_getweeklychartlist_single.json`, `user_getweeklychartlist_single_object.json`
- **Charts de canciones:** `user_getweeklytrackchart.json`, `user_getweeklytrackchart_single.json`, `user_getweeklytrackchart_empty.json`
- **Metadatos de tracks y álbum:** `track_getinfo.json`, `track_getinfo_single_tag.json`, `track_getinfo_without_album.json`, `track_getinfo_empty_album_title.json`, `album_getinfo.json` *(sin consumidor activo en `LastFmClient` actualmente)*
- **Errores API Last.fm:** `error_operation_failed.json` (error `8`), `error_user_not_found.json` (error `6`)

---

## 4. Comandos de Ejecución

```bash
# Compilar bundle antes de correr Browser si hubo cambios en resources/
npm run build

# Suite completa (Unit + Feature + Browser)
php artisan test --compact

# Por suite individual
php artisan test --testsuite=Unit
php artisan test --testsuite=Feature
php artisan test --testsuite=Browser

# Quality gates de código y tipos
vendor/bin/pint --test
npx tsc --noEmit
npx eslint resources/js
```

> **Tipografía de consola:** si ejecutas desde una terminal con variables de agente (`ANTIGRAVITY_AGENT`, etc.), usa `PAO_DISABLE=1` / `env -u ANTIGRAVITY_AGENT` (o recarga tu shell si ya lo desactivaste en `~/.zshrc`).
