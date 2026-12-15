# Lessons & Gotchas — `lastfm_v3`

> **Límite de salud:** mantener < 120 líneas. Si un gotcha se corrige de raíz en el código, bórralo o archívalo en 1 línea.

## Trampas activas de Backend (`dev`)

1. **`from` y `to` en `last_fm_charts` son `VARCHAR`:** comparar siempre con `$chart->from->timestamp`, nunca strings crudos.
2. **Mezclar `play_count_limit` o `period`:** toda consulta sobre `last_fm_charts` DEBE filtrar por `user` + `play_count_limit` + `period` (`ChartPeriod`).
3. **`cache:clear` es destructivo para la API:** `LastFmClient` usa `rememberForever` sobre `file`. Nunca limpiar caché sin aprobación explícita.
4. **Cero llamadas HTTP reales en tests:** usar siempre `Http::fake()` + `Http::preventStrayRequests()`. Para inspeccionar `api_key`/`format` inyectados por `withQueryParameters()`, usar `LastFmTestHelper::queryParams($request)` (no `$request['key']`); para pruebas de error HTTP 500 usar `Sleep::fake()` porque `retry(2, 200)` reintenta 2 veces.
5. **PHP 8.4 `#[Deprecated]`:** no soporta `TARGET_CLASS` (da `FatalError` sobre clases); usar `@deprecated` en PHPDoc de clase y `#[Deprecated]` + `@deprecated` en métodos/funciones/constantes.
6. **Commands con `$this->fail('...')`:** Laravel imprime formato decorado (`ERROR ...`), así que los tests Artisan deben usar `expectsOutputToContain(...)` y nunca `expectsOutput(...)` estricto (`LastFmTrait` / `SyncWeeklyChartsCommandTest`).
7. **`Http::fake()` en `DELETE` y Xdebug PHP 8.4:** `DELETE` con `withQueryParameters()` deja `$request->data()` vacío (`$request['songs']` falla); leer vía `parse_url` + `parse_str`. Además, evitar capturar variables por referencia (`use (&$var)`) dentro de closures de `Http::fake()` bajo PHP 8.4 + Xdebug 3.4 alpha (usar `Http::recorded()`).
8. **`pint --dirty --test` no cubre archivos untracked:** al auditar archivos PHP recién creados sin `git add`, pasar explícitamente las rutas nuevas a `vendor/bin/pint --test`.
9. **`Collection::filter(is_array(...))` lanza `ArgumentCountError`:** Laravel `Collection::filter()` (`Arr::where()`) pasa `($value, $key)` mediante `ARRAY_FILTER_USE_BOTH`, por lo que usar *first-class callables* de funciones internas PHP de 1 parámetro (`is_array(...)`, `is_string(...)`) falla en runtime; usar closures explícitos (`static fn (mixed $item): bool => is_array($item)`).
10. **Modelos Gemini en Free Tier:** `gemini-4-neon` tiene límite `0` de tokens por minuto en Free Tier (`HTTP 429`); usar `gemini-4-hydrogen` como default en `config/services.php` (`services.gemini.model`) y `.env.example`.
11. **Cuota pública Deezer (`error 4` en HTTP 200):** Deezer limita a ~50 req / 5 s devolviendo `{"error":{"code":4,"message":"Quota limit exceeded"}}` con status HTTP 200, por lo que `Http::retry()` no reintenta. Mitigado en `DeezerClient::searchTracksBatch()` (pacing `250ms`, caché por ítem y backoff `[2, 5]s` solo para cuota); en tests usar `Sleep::fake()`.
12. **Retries con `Sleep::for()` en `GeminiClient`:** `normalizeTracksBatch()` aplica backoff `[2, 5, 10]` s ante `500/502/503/504` o `ConnectionException`; los tests Pest de Fase 2 que simulen esos fallos deben usar `Sleep::fake()`.

## Trampas activas de Frontend y Tooling

7. **Doble mecanismo de tema (`color-scheme` vs `appearance`):** `app.blade.php` + `app.css` usan `localStorage.getItem('color-scheme')` y `<meta name="color-scheme">` (`light-dark()`), mientras `app.tsx` aún llama `initializeTheme()` (`'appearance'` + `.dark`). Los nuevos componentes siguen **`color-scheme` + tokens de `app.css`** (ADR-0003).
8. **ESLint estricto (`eslint.config.js`):** exige línea en blanco antes/después de `if`/`return`/`for`/`while`/`do`/`switch`/`try`/`throw`, `import type` separado, `import/order` alfabético y `react-hooks/set-state-in-effect` (v7: no hacer `setState` síncrono en `useEffect`). Mantener `@eslint/js` en `^9.x` mientras `eslint` siga en `^9.x`.
9. **TypeScript 6 (`tsconfig.json`):** no reintroducir `"baseUrl": "."` (dispara `TS5101`); `"paths": { "@/*": ["./resources/js/*"] }` resuelve directo en `tsc`, ESLint y Vite 8.
10. **Vite 8 + `rolldown` en Node `22.11.0`:** por `engines.node >=22.12.0` de `rolldown`, npm 10 omite su binding opcional nativo; `@rolldown/binding-darwin-x64` está pineado exacto a `"1.3.4"` en `devDependencies` (sin `^` o rompe con `chunk.trackExternalMemory is not a function`). *Nota de portabilidad:* al actualizar Node a `>=22.12.0` o correr en Linux/`arm64`, eliminar/revisar este pin.
11. **Subagentes Antigravity (`.agents/agents/*.md`):** usar solo nombres canónicos de tools (`read_file`, `write_file`, `edit_file`, `run_command`); nunca mezclar aliases legacy (`view_file`, `write_to_file`, `replace_file_content`) o falla con `tool name conflict`.
12. **Pest 4 Browser (`pestphp/pest-plugin-browser` v4.3 + Playwright):** consume el bundle en `public/build/` (correr `npm run build` tras editar `resources/`). Su `GuessLocator` solo trata un selector como CSS si incluye `#`, `[`, `>`, `:`, `+`, `~` o `.clase` (usar `'tbody > tr'` / `'header button[type="button"]'`, nunca `'tbody tr'` o `'header h1'`), y `assertSeeIn()` usa `getByText` estricto por substring (cuidado con textos prefijo repetidos en una misma fila).
13. **Hydratación SSR en React 19 (`createInertiaApp`):** no leer `localStorage` ni `window.matchMedia()` dentro de inicializadores de `useState` (produce *Hydration Mismatch*); usar `React.useSyncExternalStore` con `getServerSnapshot` retornando `null` y un fallback accesible.
14. **Drift de documentación:** nunca cerrar una feature sin ejecutar `.agents/brain/PROTOCOL.md`.

## Deuda técnica conocida (NO corregir sin pedido explícito)

- **Fixture sin uso actual:** `tests/Fixtures/LastFm/album_getinfo.json` quedó sin consumidor tras retirar `getAlbumInfo()` de `LastFmClient` (inofensivo si se agrega soporte o podable si no).
- **Backend (Pint / Composer / Debug):** `vendor/bin/pint --test` global falla en 2 archivos base preexistentes (`bootstrap/app.php`, `app/Http/Middleware/HandleInertiaRequests.php`); `nunomaduro/pao` está abandonado (reemplazo: `laravel/pao`); `app/Console/Commands/SyncMonthlyCharts.php:39` conserva un `dump([` preexistente del stub.
- **Frontend / Browser:** `resources/js/pages/welcome.tsx` es el directorio estático actual (TS/ESLint/Browser en verde). Queda solo el detalle menor de doble sufijo en `document.title` (`<Head title="Artistas Destacados - LastFM v3" />` + `app.tsx:10`).
