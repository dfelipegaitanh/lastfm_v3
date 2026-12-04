# Lessons & Gotchas — `lastfm_v3`

> **Límite de salud:** mantener < 120 líneas. Si un gotcha se corrige de raíz en el código, bórralo o archívalo en 1 línea.

## Trampas activas de Backend (`87f2086e`)

1. **Mapas estáticos en `PersistWeeklyChartAction` sobreviven entre tests:**
   - *Regla:* `$albumIdMap`, `$artistIdMap`, `$tagIdMap`, `$trackIdMap` y `$trackTagsSyncedMap` son `private static`. Tras `RefreshDatabase`, un segundo test puede reutilizar IDs borrados; aislar datos o añadir reset explícito al refactorizar.
2. **`LastFmClient::$callLog` es estático:** llamar `LastFmClient::resetCallLog()` en `beforeEach()`.
3. **`from` y `to` en `last_fm_charts` son `VARCHAR`:** comparar siempre con `$chart->from->timestamp`, nunca strings crudos.
4. **Mezclar `play_count_limit`:** toda consulta sobre `last_fm_charts` DEBE filtrar por `user` + `play_count_limit`.
5. **`cache:clear` es destructivo para la API:** `LastFmClient` usa `rememberForever` sobre `file`. Nunca limpiar caché sin aprobación explícita.
6. **Cero llamadas HTTP reales en tests:** usar siempre `Http::fake()` + `Http::preventStrayRequests()`.

## Trampas activas de Frontend (`87f2086e` / `main`)

7. **Doble mecanismo de tema conviviendo (`color-scheme` vs `appearance`):**
   - `app.blade.php` + `resources/css/app.css` usan `localStorage.getItem('color-scheme')` y `<meta name="color-scheme">` (`light-dark()`), pero `app.tsx` aún llama `initializeTheme()` de `use-appearance.tsx` (clave `'appearance'` + clase `.dark`).
   - *Regla:* los nuevos toggles y estilos siguen **`color-scheme` + tokens de `app.css`** (ADR-0003); no depender de `.dark` custom.
8. **ESLint estricto con líneas en blanco e imports:**
   - `@stylistic/padding-line-between-statements` exige línea en blanco antes y después de `if`, `return`, `for`, `while`, `do`, `switch`, `try`, `throw`.
   - `@typescript-eslint/consistent-type-imports` exige `import type` separado y `import/order` exige orden alfabético por grupos.
9. **TypeScript ultra-estricto (`tsconfig.json`):** `exactOptionalPropertyTypes: true` y `noUncheckedIndexedAccess: true` (acceder `arr[0]` devuelve `T | undefined`, siempre validar antes de usar).
10. **Drift de documentación:** nunca cerrar una feature sin ejecutar `.agents/brain/PROTOCOL.md`.

## Deuda técnica conocida en `87f2086e` (NO corregir sin pedido explícito)

- **Backend:** `LastFmServiceProvider` importa `App\Services\LastFmClient` (no existe; la real es `App\Clients\LastFmClient`).
- **Backend:** `LastFmTrackPlaycounts::chart()`/`track()` usan `HasOne` en vez de `BelongsTo` y su `#[Fillable]` omite `last_fm_chart_id`.
- **Backend:** `FetchWeeklyTracksAction` devuelve arrays crudos (no DTOs) y solo existen `ExampleTest.php`.
- **Frontend (pre-existing `tsc` errors en `87f2086e`):**
  - `resources/js/app.tsx`: parámetros `title` y `app` sin tipar (`string` / `ReactNode`).
  - `resources/js/lib/utils.ts`: `toUrl()` no acepta `{ url: string }` de Wayfinder.
  - `resources/js/types/ui.ts`: importa `@/types/navigation` que no existe en este baseline.
- **Frontend:** `resources/js/pages/welcome.tsx` es un placeholder estático sin props del backend.
