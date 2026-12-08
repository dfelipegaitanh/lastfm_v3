# Ficha Técnica Global — LastFM v3

Documento técnico maestro con el estado actual real de **LastFM v3** en arquitectura, modelo de datos, stack, pipeline de sincronización, suite de pruebas y frontend.

> [← Volver al README](../README.md)

---

## 1. Mapa Técnico por Subsistema

Explora la documentación detallada de cada pilar del proyecto:

1. **[Pipeline de Sincronización (`lastfm:sync-weekly`)](ficha-tecnica/sync-pipeline.md)** — Comando Artisan, orquestación, cliente HTTP concurrente (`Http::pool`), caché `lastfm:*`, resolución en 3 niveles, persistencia set-based `O(1)`, DTOs `readonly` y telemetría.
2. **[Suite de Tests & Quality Gates](ficha-tecnica/testing-suite.md)** — Desglose completo de los **60 tests (`480` assertions)** en Unit, Feature y Browser (Playwright/Chromium), fixtures JSON, aislamiento HTTP/BD y herramientas de análisis estático.
3. **[Frontend & Sistema de Diseño](ficha-tecnica/frontend.md)** — Stack React 19 + Inertia v3 + Vite 8 + Tailwind v4 (`light-dark()`), mecanismo anti-FOUC, página `/` (`welcome.tsx`), galería interactiva (`HoverCard` + `Carousel`), 28 primitivos `shadcn/ui`, Wayfinder y reglas estrictas de TS/ESLint.

> **Referencia clase por clase:** consulta [Integración Punta a Punta](reference/integracion.md) (18 fichas detalladas por clase/modelo/DTO), [Arquitectura Técnica del Sync](lastfm-sync-arquitectura-tecnica.md) y [Explicación Funcional](lastfm-sync-explicacion.md).

---

## 2. Arquitectura General del Sistema

```mermaid
flowchart LR
    subgraph External["API Externa"]
        LFM["Last.fm API 2.0\nws.audioscrobbler.com"]
    end

    subgraph Backend["Backend Laravel 13 (PHP 8.4)"]
        CLI["Artisan Command\nlastfm:sync-weekly"]
        Orch["SyncUserWeeklyChartsAction\n+ DiscoverWeeklyChartsAction"]
        Client["LastFmClient\n(Singleton + Http::pool + Cache)"]
        Resolver["TrackMetadataResolver\n(RAM -> DB -> API Batch)"]
        Writer["WeeklyChartCatalogWriter\n(insertOrIgnore + upsert)"]
        Web["routes/web.php\nGET / (home)"]
        InertiaMW["HandleInertiaRequests\n(prop: name)"]
    end

    subgraph Storage["Persistencia & Caché"]
        DB[("BD Relacional\n7 tablas last_fm_*")]
        Cache[("Laravel Cache\nlastfm:*")]
    end

    subgraph Frontend["Frontend React 19 + Inertia v3"]
        Blade["app.blade.php\n(<meta color-scheme> + anti-FOUC)"]
        Welcome["pages/welcome.tsx\nTabla + HoverCard + Embla + Theme Toggle"]
        UI["28 primitivos shadcn/ui\n+ Tailwind v4 light-dark()"]
    end

    CLI --> Orch
    Orch --> Client
    Orch --> Resolver
    Orch --> Writer
    Client <--> Cache
    Client <--> LFM
    Resolver --> DB
    Resolver --> Client
    Writer --> DB

    Web --> InertiaMW --> Blade --> Welcome --> UI
```

---

## 3. Stack Tecnológico Real

| Capa | Tecnología | Versión en proyecto | Rol clave |
| :--- | :--- | :--- | :--- |
| **Runtime & Framework** | PHP / Laravel | `^8.3` (local `8.4`) / `^13.0` | Núcleo backend, CLI Artisan, Eloquent, HTTP Client |
| **Bridge SPA** | Inertia Laravel / `@inertiajs/react` | `^3.0` / `^3.0.3` | Renderizado `GET /` sin API REST intermedia ni auth |
| **Rutas tipadas** | Laravel Wayfinder + Vite Plugin | `^0.1.14` / `^0.1.7` | Generación automática de helpers en `resources/js/routes` y `actions` |
| **UI & Estilos** | React + Tailwind CSS + shadcn/ui | `^19.2.5` / `^4.0.0` | React Compiler activo, tokens CSS `light-dark()`, Radix + Embla |
| **Bundler & Lenguaje** | Vite + TypeScript | `^8.0.0` / `^6.0.3` | Compilación con `rolldown` y chequeo estricto (`strict: true`) |
| **Testing** | Pest 4 + Pest Browser + Playwright | `^4.4` / `^4.3` / `^1.65.2` | Suites Unit, Feature y Browser E2E en Chromium real |
| **Calidad & Refactor** | Laravel Pint + Rector + ESLint + Prettier | `^1.27` / `^2.4` / `^9.39.4` / `^3.8.3` | Formateo PHP, preparación de sets PHP, linting estilístico TS/React |

---

## 4. Modelo de Base de Datos (7 Tablas de Dominio)

Todas las tablas del dominio usan el prefijo `last_fm_` y conviven con las tablas estándar de Laravel (`users`, `cache`, `jobs`).

```mermaid
erDiagram
    LAST_FM_ARTISTS ||--o{ LAST_FM_ALBUMS : "last_fm_artist_id"
    LAST_FM_ARTISTS ||--o{ LAST_FM_TRACKS : "last_fm_artist_id"
    LAST_FM_ALBUMS ||--o{ LAST_FM_TRACKS : "last_fm_album_id"
    LAST_FM_CHARTS ||--o{ LAST_FM_TRACK_PLAYCOUNTS : "last_fm_chart_id"
    LAST_FM_TRACKS ||--o{ LAST_FM_TRACK_PLAYCOUNTS : "last_fm_track_id"
    LAST_FM_TRACKS ||--o{ LAST_FM_TAG_LAST_FM_TRACK : "last_fm_track_id (FK cascade)"
    LAST_FM_TAGS ||--o{ LAST_FM_TAG_LAST_FM_TRACK : "last_fm_tag_id (FK cascade)"

    LAST_FM_CHARTS {
        bigint id PK
        string from "VARCHAR timestamp Unix (cast datetime)"
        string to "VARCHAR timestamp Unix (cast datetime)"
        int play_count_limit "Parte de identidad única"
        string user
        boolean synced "Cast boolean"
    }

    LAST_FM_ARTISTS {
        bigint id PK
        string name UK "lfm_artists_name_unique"
        string mbid "Nullable"
    }

    LAST_FM_ALBUMS {
        bigint id PK
        bigint last_fm_artist_id
        string name "UK (artist, name)"
        string mbid "Nullable"
    }

    LAST_FM_TRACKS {
        bigint id PK
        bigint last_fm_artist_id
        bigint last_fm_album_id
        string name "UK (artist, album, name)"
        string mbid "Nullable"
    }

    LAST_FM_TRACK_PLAYCOUNTS {
        bigint id PK
        bigint last_fm_track_id
        bigint last_fm_chart_id "UK (chart, track)"
        int playcount
        uint rank "Nullable"
    }

    LAST_FM_TAGS {
        bigint id PK
        string name UK "lfm_tags_name_unique"
    }

    LAST_FM_TAG_LAST_FM_TRACK {
        bigint id PK
        bigint last_fm_tag_id FK
        bigint last_fm_track_id FK "UK (tag, track)"
    }
```

### Invariantes de datos críticos

- **Identidad de semana:** la restricción única `lfm_charts_user_from_limit_unique` se define sobre `(user, from, play_count_limit)`. Toda consulta sobre `last_fm_charts` debe filtrar por `user` y `play_count_limit` (ej. `LastFmChart::existingCharts($user, $limit)`).
- **Timestamps en `last_fm_charts`:** `from` y `to` se almacenan como `VARCHAR` pero el modelo los castea a `datetime:Y-m-d H:i:s`; las comparaciones se hacen con `$chart->from->timestamp`.
- **Unicidad sin `mbid`:** la migración `2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` garantiza unicidad en `last_fm_albums` por `(last_fm_artist_id, name)` y en `last_fm_tracks` por `(last_fm_artist_id, last_fm_album_id, name)`, evitando duplicados si Last.fm cambia o omite un `mbid` entre corridas.
- **Seeder de limpieza:** `Database\Seeders\ResetLastFm` trunca las 7 tablas `last_fm_*` deshabilitando FKs temporalmente sin tocar `users` ni la caché.

---

## 5. Configuración y Puntos de Entrada Activos

### Variables `services.lastfm.*` ([`config/services.php`](../config/services.php))

| Clave | Variable `.env` | Default | Propósito |
| :--- | :--- | :--- | :--- |
| `services.lastfm.key` | `LASTFM_API_KEY` | `null` | API key inyectada como query param (validada antes de hacer HTTP) |
| `services.lastfm.user` | `LASTFM_USER` | `'svigle'` | Usuario por defecto en `LastFmClient::getDefaultUser()` |
| `services.lastfm.url` | `LASTFM_API_URL` | `'http://ws.audioscrobbler.com/2.0/'` | Base URL de la API de Last.fm |
| `services.lastfm.top_songs` | `LASTFM_TOP_SONGS` | `20` | Límite `--limit` por defecto en `lastfm:sync-weekly` |
| `services.lastfm.show_logs` | `LASTFM_SHOW_LOGS` | `false` | Activa `DB::listen` y tabla de telemetría API/SQL al cierre |

### Puntos de entrada

- **Web (`GET /`, nombre `home`):** definido en [`routes/web.php`](../routes/web.php), renderiza `Inertia::render('welcome')` compartiendo `name` desde [`HandleInertiaRequests.php`](../app/Http/Middleware/HandleInertiaRequests.php).
- **CLI (`php artisan lastfm:sync-weekly {user?} {--limit=}`):** definido en [`SyncWeeklyCharts.php`](../app/Console/Commands/SyncWeeklyCharts.php).
