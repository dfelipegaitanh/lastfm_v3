# LastFM v3 — Sync de Charts, Enriquecimiento & Analítica Musical

![LastFM v3 — Sync de Charts, Enriquecimiento & Analítica Musical](docs/assets/lastfm-v3-banner.svg)

Aplicación **Zero-Login** construida con **Laravel 13**, **Inertia v3**, **React 19**, **Tailwind CSS v4** y **shadcn/ui** para descubrir, sincronizar, enriquecer y persistir localmente el historial semanal y mensual (*track charts*) de **Last.fm**, con soporte de integración **Deezer API** y un directorio visual interactivo servido desde `/`.

## Módulos Core

- **Directorio Visual (`/`)**: Interfaz Zero-Login construida en React 19 + Inertia v3 + shadcn/ui (Radix + Embla) con galería interactiva de artistas, `HoverCard`, `Carousel` y cambio de tema claro/oscuro adaptativo (`light-dark()` + `color-scheme` sin FOUC).
- **Pipeline de Charts Semanales (`lastfm:sync-weekly`)**: Descubrimiento y sincronización concurrente (`Http::pool`) del historial semanal por usuario, con estados explícitos (`ChartSyncStatus`), granularidad `ChartPeriod`, caché permanente (`lastfm:*`), telemetría de ejecución (`LastFmSyncTelemetry`) y control de `play_count_limit`.
- **Pipeline de Charts Mensuales (`lastfm:sync-monthly`)**: Descubrimiento y sincronización por ventanas mensuales (`DiscoverMonthlyChartsAction`, `SyncUserMonthlyChartsAction`) persistiendo en el mismo catálogo normalizado con discriminador `period`.
- **Enriquecimiento & Catálogo Normalizado**: Resolución de metadatos de canciones, artistas, álbumes y tags (`TrackMetadataResolver`, `WeeklyChartCatalogWriter`) con DTOs `readonly` y bandera `needs_review` para pistas que requieren revisión posterior.
- **Integración Deezer API (`DeezerClient`)**: Cliente HTTP y DTOs tipados para búsqueda y consulta contra la API de Deezer con caché configurable (`DEEZER_CACHE_TTL`) y ordenamiento explícito (`DeezerSearchOrder`).
- **Arquitectura Contract-First (`.agents/brain/`)**: Contratos PHP DTO ↔ TypeScript versionados, decisiones arquitectónicas (ADRs) y *Learning Loop* documentado para mantener coherencia entre backend, frontend y QA.

## Modelo de Datos & Activos Locales

| Tabla / Recurso | Propósito | Notas |
| --- | --- | --- |
| `last_fm_charts` | Ventanas de charts por usuario | Incluye `period` (`ChartPeriod`) y `play_count_limit` |
| `last_fm_artists` | Catálogo normalizado de artistas | Índices actualizados para consultas por chart |
| `last_fm_albums` | Catálogo de álbumes | Enlazado a tracks mediante clave foránea |
| `last_fm_tracks` | Catálogo de canciones | Incluye columna `needs_review` |
| `last_fm_tags` | Etiquetas musicales | Normalizadas |
| `last_fm_tag_last_fm_track` | Pivote track ↔ tag | Relación muchos a muchos |
| `last_fm_track_playcounts` | Conteos y `rank` por chart | Granularidad semanal/mensual por usuario |
| `public/images/artists/` | Galería local para `/` | `babymonster`, `metallica`, `the-beatles` |

## Comandos Artisan & Rutas

- `GET /` (`home`) — Renderiza `Inertia::render('welcome')` (Zero-Login).
- `php artisan lastfm:sync-weekly {user?} {--limit=}` — Sincroniza el historial semanal de un usuario de Last.fm (usa `LASTFM_USER` y `LASTFM_TOP_SONGS` si se omiten).
- `php artisan lastfm:sync-monthly {user?} {--limit=}` — Sincroniza charts agrupados por mes usando `ChartPeriod`.
- `php artisan db:seed --class=ResetLastFm` — Vacía las 7 tablas `last_fm_*` preservando `users` y la caché permanente de la API.
- `php artisan lastfm:sync-weekly-old {user?} {--limit=}` — Comando legacy conservado temporalmente como referencia.

## Quick Start

```bash
git clone https://github.com/dfelipegaitanh/lastfm_v3.git
cd lastfm_v3
composer setup
```

> **Requisitos:** PHP `^8.3` (probado en `8.4`), Composer `2.x`, Node.js `>=22.12.0` *(en macOS Intel con Node `22.11.0`, `package.json` fija `@rolldown/binding-darwin-x64` en `1.3.4`)*, MySQL/MariaDB o SQLite y una API Key de [Last.fm](https://www.last.fm/api/account/create).

### Variables clave en `.env`

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=lastfm_v3
DB_USERNAME=root
DB_PASSWORD=

CACHE_STORE=file

LASTFM_API_KEY=tu_api_key_de_lastfm
LASTFM_USER=tu_usuario_lastfm
LASTFM_API_URL=http://ws.audioscrobbler.com/2.0/
LASTFM_TOP_SONGS=20
LASTFM_TOP_SONGS_BY_MONTH=20
LASTFM_SHOW_LOGS=false

DEEZER_API_URL=https://api.deezer.com
DEEZER_OAUTH_URL=https://connect.deezer.com/oauth
DEEZER_APP_ID=
DEEZER_APP_SECRET=
DEEZER_REDIRECT_URI=
DEEZER_ACCESS_TOKEN=
DEEZER_USER_ID=me
DEEZER_CACHE_TTL=86400
```

> `LastFmClient` almacena metadatos y charts con `Cache::rememberForever()` bajo el prefijo `lastfm:*`. En local conviene usar `CACHE_STORE=file` para no perder la caché entre reinicios de BD.

### Scripts útiles

```bash
composer dev                              # Servidor HTTP, queue worker, Pail logs y Vite HMR en paralelo
php artisan migrate                       # Aplica migraciones (users, cache, jobs y 7 tablas last_fm_*)
npm run build                             # Compilación de producción (requerida antes de tests Browser)
npx playwright install chromium           # (Opcional) Chromium para tests Pest 4 Browser
php artisan test --compact                # Suite completa Pest 4 (Unit, Feature y Browser)
vendor/bin/pint --test                    # Verificación de estilo PHP (pint.json)
npx tsc --noEmit                          # Chequeo estricto de tipos TypeScript 6
npx eslint resources/js                   # Lint React 19, hooks, import order y estilo
```

### Tests & Quality Gates

Los tests corren completamente aislados en **SQLite `:memory:`**, **`CACHE_STORE=array`** y **`Http::preventStrayRequests()`** (nunca tocan tu BD local ni las APIs reales de Last.fm / Deezer).

| Suite / Check | Comando | Alcance en `main` |
| --- | --- | --- |
| **Unit** | `php artisan test --testsuite=Unit` | Cache keys y DTOs de Last.fm y Deezer |
| **Feature** | `php artisan test --testsuite=Feature` | Modelos, `LastFmClient`, `DeezerClient`, resolvers, writers y comandos de sync |
| **Browser** | `php artisan test --testsuite=Browser` | `HomePageBrowserTest` en Chromium real vía Playwright |
| **Pint / TS / ESLint** | `vendor/bin/pint --test` · `npx tsc --noEmit` · `npx eslint resources/js` | Estilo PHP, tipos estrictos y reglas frontend |

### Documentación Técnica

- **[Ficha Técnica Global (`docs/ficha-tecnica.md`)](docs/ficha-tecnica.md)** — Arquitectura global, stack, esquema de BD y subsistemas.
- **[Integración Deezer (`docs/deezer-integration.md`)](docs/deezer-integration.md)** — Guía de `DeezerClient`, OAuth y DTOs.
- **[Arquitectura del Sync (`docs/lastfm-sync-arquitectura-tecnica.md`)](docs/lastfm-sync-arquitectura-tecnica.md)** — Detalle técnico del pipeline paralelo.
- **[Auditoría de DTOs (`docs/dto-audit.md`)](docs/dto-audit.md)** — Revisión de contratos de datos.

---

## Arquitectura de Agentes (`.agents/`)

Este repositorio utiliza un flujo de desarrollo multi-agente gobernado por **The Brain** (`.agents/brain/`), con contratos inmutables entre backend, frontend y QA.

### Flujo de Trabajo

```mermaid
flowchart LR
    U["User Request"] --> O["orquestador"]
    O -- "Plan + Contrato (.agents/brain/contracts/)" --> B["backend-developer"]
    O -- "Plan + Contrato (.agents/brain/contracts/)" --> F["frontend-developer"]
    B -- "PHP DTOs, Actions, Clients, Routes" --> Q["qa-engineer"]
    F -- "TS Types, Inertia Pages, UI" --> Q
    Q -- "PASS / FAIL (Pest, tsc, ESLint, Pint)" --> O
    O -- "Learning Loop (.agents/brain/)" --> U
```

### Roles Principales (`.agents/agents/`)

- **`orquestador`** ([`orquestador.md`](.agents/agents/orquestador.md))  
  **Alcance:** Arquitectura, gobierno de `.agents/brain/` y contratos de datos.  
  **Responsabilidades:** Lee `INDEX.md`, define el plan y el contrato PHP DTO ↔ TypeScript antes de delegar, nunca escribe código de aplicación y ejecuta el *Learning Loop* al cierre.

- **`backend-developer`** ([`backend-developer.md`](.agents/agents/backend-developer.md))  
  **Alcance:** `app/`, `database/`, `routes/`, `config/`.  
  **Responsabilidades:** Implementa modelos `LastFm*`, migraciones, DTOs `readonly`, Actions, clientes HTTP (`LastFmClient`, `DeezerClient`), comandos Artisan, controladores Inertia y rutas Wayfinder.

- **`frontend-developer`** ([`frontend-developer.md`](.agents/agents/frontend-developer.md))  
  **Alcance:** `resources/js/`, `resources/css/`.  
  **Responsabilidades:** Construye páginas Inertia v3, componentes React 19 + shadcn/ui, contratos TypeScript y estilos Tailwind v4 adaptativos (claro/oscuro).

- **`qa-engineer`** ([`qa-engineer.md`](.agents/agents/qa-engineer.md))  
  **Alcance:** Auditoría en solo lectura.  
  **Responsabilidades:** Verifica alcance Git, coherencia de contratos PHP ↔ TS, suite Pest 4, `tsc --noEmit`, ESLint y `pint --test`, emitiendo veredicto `PASS` o `FAIL` con evidencia literal.

### Memoria Operativa & Skills

- **Regla de entrada:** [`.agents/rules/brain-entry.md`](.agents/rules/brain-entry.md)
- **The Brain:** [`.agents/brain/INDEX.md`](.agents/brain/INDEX.md), `domain-truth.md`, `frontend-truth.md`, `contracts/` y `decisions/`
- **Skills:** `brain-learning-loop`, `lastfm-domain-backend`, `inertia-react-ui` y `pest-testing-lastfm`
