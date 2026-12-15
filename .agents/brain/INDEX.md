# Brain Index — `lastfm_v3`

> **Regla de carga selectiva:** NO leas todo el Brain. Ubica tu tarea en la tabla y lee solo los archivos indicados.

## Enrutamiento por rol y tarea

| Si vas a... | Lee primero en el Brain | Complementa con |
| :--- | :--- | :--- |
| **Planificar o definir contratos (Orquestador)** | `domain-truth.md`, `frontend-truth.md` *(si hay UI)*, `specs/active.md`, `lessons/gotchas.md` | `routes/web.php`, `app/Console/Commands/SyncWeeklyCharts.php` |
| **Tocar sync, Actions, Models o Clients (Backend)** | `domain-truth.md`, `decisions/0001-sync-pipeline-and-cache.md`, `lessons/gotchas.md` | Skill `lastfm-domain-backend`, `lastfm_api_reference.md` |
| **Escribir o correr tests Pest (`qa-developer` / `qa-engineer`)** | `lessons/gotchas.md`, `domain-truth.md` (sección 6) | Skill `pest-testing-lastfm`, `phpunit.xml` |
| **Crear/editar Controllers, DTOs o rutas (Backend)** | `decisions/0002-contract-first-architecture.md`, `contracts/<modulo>.md` | Skill `lastfm-domain-backend` |
| **Construir páginas, componentes o estilos (Frontend)** | `frontend-truth.md`, `contracts/<modulo>.md`, `decisions/0002-contract-first-architecture.md`, `decisions/0003-frontend-design-system-and-tooling.md`, `lessons/gotchas.md` | Skill `inertia-react-ui`, `resources/css/app.css` |
| **Auditar entrega en solo lectura (QA)** | `contracts/<modulo>.md`, `lessons/gotchas.md`, `PROTOCOL.md` (+ `frontend-truth.md` si hubo UI) | `php artisan test`, `tsc --noEmit`, `eslint`, `pint --test` |
| **Cerrar una feature en QA PASS (Orquestador)** | `PROTOCOL.md` | Skill `brain-learning-loop` |

## Inventario del Brain (`.agents/brain/`)

- **Semántica Backend:** `domain-truth.md` (7 tablas `last_fm_*`, `lastfm:sync-weekly`, `LastFmClient`, `DeezerClient`, caché `lastfm:*`/`deezer:*`, config, prohibiciones).
- **Semántica Frontend:** `frontend-truth.md` (Vite 8, React 19 + Compiler, Inertia v3, Tailwind v4 `light-dark()`, 27 primitivos `shadcn/ui`, `tsconfig.json`, `eslint.config.js`).
- **Decisiones (ADRs):**
  - `decisions/0001-sync-pipeline-and-cache.md`
  - `decisions/0002-contract-first-architecture.md`
  - `decisions/0003-frontend-design-system-and-tooling.md`
  - `decisions/0004-lastfm-sync-parallel-pipeline.md`
- **Contratos:** `contracts/_template.md`, `contracts/lastfm-sync.md`, `contracts/deezer-client.md` + un archivo por pantalla/endpoint Inertia.
- **Episódica:** `lessons/gotchas.md` — Trampas reales (backend + frontend) y deuda técnica rastreada.
- **Trabajo en curso:** `specs/active.md` — Estado actual de la rama y próximos objetivos.
- **Gobernanza:** `PROTOCOL.md` — Permisos, *Learning Loop* y dieta de tamaño.

## Referencias externas (no duplicar aquí)
- API de Last.fm: `lastfm_api_reference.md` (raíz del repo)
- Integración Deezer: `docs/deezer-integration.md`
- Reglas de orquestación: `AGENTS.md` (raíz del repo)
- Workflow reutilizable de documentación PHP: `.agents/workflows/doc-php-reference.py` (`run_workflow`)
