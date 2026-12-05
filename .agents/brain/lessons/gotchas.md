# Lessons & Gotchas — `lastfm_v3`

> **Límite de salud:** mantener < 120 líneas. Si un gotcha se corrige de raíz en el código, bórralo o archívalo en 1 línea.

## Trampas activas de Backend (`87f2086e`)

1. **Mapas estáticos en `PersistWeeklyChartAction` sobreviven entre tests:** `$albumIdMap`, `$artistIdMap`, `$tagIdMap`, `$trackIdMap` y `$trackTagsSyncedMap` son `private static`. Tras `RefreshDatabase`, aislar datos o añadir reset explícito al refactorizar.
2. **`LastFmClient::$callLog` es estático:** llamar `LastFmClient::resetCallLog()` en `beforeEach()`.
3. **`from` y `to` en `last_fm_charts` son `VARCHAR`:** comparar siempre con `$chart->from->timestamp`, nunca strings crudos.
4. **Mezclar `play_count_limit`:** toda consulta sobre `last_fm_charts` DEBE filtrar por `user` + `play_count_limit`.
5. **`cache:clear` es destructivo para la API:** `LastFmClient` usa `rememberForever` sobre `file`. Nunca limpiar caché sin aprobación explícita.
6. **Cero llamadas HTTP reales en tests:** usar siempre `Http::fake()` + `Http::preventStrayRequests()`. Para inspeccionar `api_key`/`format` inyectados por `withQueryParameters()`, usar `LastFmTestHelper::queryParams($request)` (no `$request['key']`); para pruebas de error HTTP 500 usar `Sleep::fake()` porque `retry(2, 200)` lanza `RequestException` tras 2 intentos.

## Trampas activas de Frontend y Tooling

7. **Doble mecanismo de tema (`color-scheme` vs `appearance`):** `app.blade.php` + `app.css` usan `localStorage.getItem('color-scheme')` y `<meta name="color-scheme">` (`light-dark()`), mientras `app.tsx` aún llama `initializeTheme()` (`'appearance'` + `.dark`). Los nuevos componentes siguen **`color-scheme` + tokens de `app.css`** (ADR-0003).
8. **ESLint estricto (`eslint.config.js`):** exige línea en blanco antes/después de `if`/`return`/`for`/`while`/`do`/`switch`/`try`/`throw`, `import type` separado, `import/order` alfabético y `react-hooks/set-state-in-effect` (v7: no hacer `setState` síncrono en `useEffect`). Mantener `@eslint/js` en `^9.x` mientras `eslint` siga en `^9.x`.
9. **TypeScript 6 (`tsconfig.json`):** no reintroducir `"baseUrl": "."` (dispara `TS5101`); `"paths": { "@/*": ["./resources/js/*"] }` resuelve directo en `tsc`, ESLint y Vite 8.
10. **Vite 8 + `rolldown` en Node `22.11.0`:** por `engines.node >=22.12.0` de `rolldown`, npm 10 omite su binding opcional nativo; `@rolldown/binding-darwin-x64` está pineado exacto a `"1.3.4"` en `devDependencies` (sin `^` o rompe con `chunk.trackExternalMemory is not a function`). *Nota de portabilidad:* al actualizar Node a `>=22.12.0` o correr en Linux/`arm64`, eliminar/revisar este pin.
11. **Subagentes Antigravity (`.agents/agents/*.md`):** usar solo nombres canónicos de tools (`read_file`, `write_file`, `edit_file`, `run_command`); nunca mezclar aliases legacy (`view_file`, `write_to_file`, `replace_file_content`) o falla con `tool name conflict`.
12. **Pest 4 Browser (`pestphp/pest-plugin-browser` v4.3 + Playwright):** consume el bundle en `public/build/` (correr `npm run build` tras editar `resources/`). Su `GuessLocator` solo trata un selector como CSS si incluye `#`, `[`, `>`, `:`, `+`, `~` o `.clase` (usar `'tbody > tr'` / `'header button[type="button"]'`, nunca `'tbody tr'` o `'header h1'`), y `assertSeeIn()` usa `getByText` estricto por substring (cuidado con textos prefijo repetidos en una misma fila).
13. **Drift de documentación:** nunca cerrar una feature sin ejecutar `.agents/brain/PROTOCOL.md`.

## Deuda técnica conocida (NO corregir sin pedido explícito)

- **Backend Legacy v1 (`LastFmClient` métodos v1):** `retry(2, 200)` usa `$throw = true` dejando muerto `if (! $response->successful())` en `getRequest()`; `cache: false` en `resolve()` sigue escribiendo en caché tras `Cache::forget()`. *(Resuelto en capa v2 aislada; constructor ya acepta `?string $apiKey` y `LastFmServiceProvider` ya registra `App\Clients\LastFmClient`.)*
- **Backend Legacy v1 (`PersistWeeklyChartAction`):** mapas estáticos sin método de reset; `firstOrCreate` de álbumes/tracks incluye `mbid` en `WHERE`; importa `use DB;` global. *(Superado en v2 por `WeeklyChartCatalogWriter`.)*
- **Backend Legacy v1 (`LastFmSyncWeekly` & `FetchWeeklyTracksAction`):** arrays crudos, exit code `0` sin usuario, comparación string de `$chart['to'] >= $registered` y listeners acumulativos en `DB::listen`. *(Superado en v2 por `SyncWeeklyChartsV2`.)*
- **Migración `2026_12_04_000001_upgrade_last_fm_catalog_indexes.php`:** antes de aplicarla en BD local con datos previos, revisar `migrate --pretend` y confirmar que no existan filas duplicadas por `(last_fm_artist_id, name)` en `last_fm_albums` ni por `(last_fm_artist_id, last_fm_album_id, name)` en `last_fm_tracks`.
- **Backend (Pint / Composer):** `vendor/bin/pint --test` global falla en 2 archivos base preexistentes (`bootstrap/app.php`, `app/Http/Middleware/HandleInertiaRequests.php`); `nunomaduro/pao` está abandonado (reemplazo: `laravel/pao`).
- **Frontend:** `resources/js/pages/welcome.tsx` es el directorio estático actual (funcional y con TS/ESLint en verde; no reescribir sin pedido explícito). Bug menor detectado en browser real: `<Head title="Artistas Destacados - LastFM v3" />` (`welcome.tsx:408`) + `app.tsx:10` duplican el sufijo en `document.title` (`"Artistas Destacados - LastFM v3 - LastFM v3"`).
