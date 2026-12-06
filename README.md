# LastFM v3

Aplicación **Zero-Login** construida con **Laravel 13**, **Inertia v3**, **React 19**, **Tailwind CSS v4** y **shadcn/ui** para sincronizar, enriquecer y persistir localmente el historial semanal (*weekly track charts*) de **Last.fm**, junto con un directorio visual interactivo servido desde `/`.

> **Documentación técnica completa:** consulta la **[Ficha Técnica](docs/ficha-tecnica.md)** para explorar en detalle la arquitectura global, el pipeline `lastfm:sync-weekly`, la suite de tests y el frontend.

---

## Requisitos

- **PHP** `^8.3` (probado en `8.4`) + **Composer** `2.x`
- **Node.js** `>=22.12.0` *(en macOS Intel con Node `22.11.0`, `package.json` fija `@rolldown/binding-darwin-x64` en `1.3.4`)* y **npm**
- **Base de datos:** MySQL / MariaDB (configuración por defecto en `.env.example`) o SQLite
- **Credenciales de Last.fm:** una `API Key` válida ([Last.fm API](https://www.last.fm/api/account/create))

---

## Instalación

### Opción rápida (`composer setup`)

```bash
git clone https://github.com/dfelipegaitanh/lastfm_v3.git
cd lastfm_v3
composer setup
```

Luego configura las variables de Last.fm y tu base de datos en `.env` (ver sección siguiente) y ejecuta las migraciones si aún no lo hiciste.

### Instalación paso a paso

1. **Instalar dependencias de backend y frontend:**
   ```bash
   composer install
   npm install --ignore-scripts
   ```
2. **Preparar el entorno (`.env`) y la clave de aplicación:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
3. **Configurar base de datos y variables de Last.fm en `.env`:**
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
   LASTFM_SHOW_LOGS=false
   ```
   > `LastFmClient` almacena metadatos de canciones y charts semanales con `Cache::rememberForever()` bajo el prefijo `lastfm:*`. En local conviene usar `CACHE_STORE=file` para no perder la caché entre reinicios de BD.

4. **Ejecutar migraciones y compilar assets:**
   ```bash
   php artisan migrate
   npm run build
   ```
5. **(Opcional) Instalar Chromium para tests de navegador (Pest 4 Browser):**
   ```bash
   npx playwright install chromium
   ```

---

## Cómo correr el proyecto

### Servidor de desarrollo web

```bash
# Levanta servidor HTTP, queue worker, Pail logs y Vite HMR en paralelo:
composer dev
```

O de forma independiente:

```bash
php artisan serve
npm run dev
```

Visita `http://127.0.0.1:8000` (ruta `/` sin login).

### Sincronización semanal de Last.fm (CLI)

```bash
# Usa LASTFM_USER y LASTFM_TOP_SONGS del .env
php artisan lastfm:sync-weekly

# Especificando usuario y límite de top canciones por semana
php artisan lastfm:sync-weekly last_fm_user --limit=20
```

Para vaciar únicamente las 7 tablas `last_fm_*` (conservando `users` y la caché permanente de la API):

```bash
php artisan db:seed --class=ResetLastFm
```

---

## Estructura actual del proyecto

```text
lastfm_v3/
├── app/
│   ├── Actions/LastFm/        # DiscoverWeeklyChartsAction, SyncUserWeeklyChartsAction
│   ├── Clients/               # LastFmClient (Http::pool, caché lastfm:*, telemetría)
│   ├── Console/Commands/      # SyncWeeklyCharts (lastfm:sync-weekly)
│   ├── Data/LastFm/           # 9 DTOs readonly + WeekSyncStatus enum
│   ├── Exceptions/            # LastFmApiException
│   ├── Http/Middleware/       # HandleInertiaRequests (prop compartida name)
│   ├── Models/                # LastFmChart, LastFmArtist, LastFmAlbum, LastFmTrack, LastFmTag, LastFmTrackPlaycounts
│   ├── Providers/             # AppServiceProvider, LastFmServiceProvider (singleton)
│   └── Services/LastFm/       # TrackMetadataResolver, WeeklyChartCatalogWriter, LastFmSyncTelemetry
├── database/
│   ├── migrations/            # Esquema de usuarios, caché, jobs y 7 tablas last_fm_*
│   └── seeders/               # DatabaseSeeder, ResetLastFm
├── docs/
│   ├── ficha-tecnica.md       # Ficha técnica global + enlaces a detalle por subsistema
│   └── ficha-tecnica/         # sync-pipeline.md, testing-suite.md, frontend.md
├── public/images/artists/     # Activos locales de la galería en / (metallica, the-beatles, babymonster)
├── resources/
│   ├── css/app.css            # Tailwind v4 + tokens light-dark() + color-scheme
│   ├── js/pages/welcome.tsx   # Página / (directorio de artistas + HoverCard + Carousel + toggle de tema)
│   ├── js/components/ui/      # 28 primitivos shadcn/ui (Radix + Embla)
│   └── views/app.blade.php    # Template raíz Inertia + script bloqueante anti-FOUC
├── routes/web.php             # GET / -> Inertia::render('welcome') (name: home)
└── tests/
    ├── Unit/LastFm/           # Tests puros de cache keys y DTOs
    ├── Feature/               # HomePageTest y tests de dominio Last.fm (modelos, cliente, resolver, writer, sync)
    ├── Browser/               # HomePageBrowserTest (Chromium real con Playwright)
    ├── Fixtures/LastFm/       # 14 payloads JSON reales de la API de Last.fm
    └── Support/               # LastFmTestHelper (config, fixtures y queryParams)
```

---

## Suite de tests y Quality Gates

Los tests corren completamente aislados en **SQLite `:memory:`**, **`CACHE_STORE=array`** y **`Http::preventStrayRequests()`** (nunca tocan tu BD local ni la API real de Last.fm).

| Verificación | Comando | Alcance actual |
| :--- | :--- | :--- |
| **Suite completa Pest 4** | `php artisan test --compact` | **60 tests** (`480` assertions): Unit (`8`), Feature (`46`), Browser (`6`) |
| **Solo Unit / Feature / Browser** | `php artisan test --testsuite=Unit\|Feature\|Browser` | Ejecución segmentada por suite |
| **Formato PHP (Pint)** | `vendor/bin/pint --test` | Estilo Laravel estricto (`pint.json`) |
| **TypeScript 6** | `npx tsc --noEmit` | Chequeo de tipos `strict: true` en `resources/js/` |
| **ESLint 9** | `npx eslint resources/js` | Reglas React Hooks, import order y estilo |
| **Build de producción** | `npm run build` | Requerido antes de correr la suite `Browser` si editas `resources/` |

> **Nota para terminales integradas de agentes IA:** tanto `nunomaduro/pao` como Pint v1.32+ detectan variables de agentes y emiten JSON compacto. Para salida legible en consola local antepón `PAO_DISABLE=1` / `env -u ANTIGRAVITY_AGENT`.

---

## Ficha Técnica

- **[Ficha Técnica Global (`docs/ficha-tecnica.md`)](docs/ficha-tecnica.md)** — Visión técnica integral de arquitectura, stack, esquema de base de datos, configuración y acceso directo a:
  1. [Pipeline de Sincronización (`lastfm:sync-weekly`)](docs/ficha-tecnica/sync-pipeline.md)
  2. [Suite de Tests & Quality Gates](docs/ficha-tecnica/testing-suite.md)
  3. [Frontend & Sistema de Diseño](docs/ficha-tecnica/frontend.md)
