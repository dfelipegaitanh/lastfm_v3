# Spec Activa — `lastfm_v3`

- **Rama actual:** `feat/ai-software-factory` (base limpia `87f2086e`).
- **Estado verificado en verde (QA `PASS`):**
  - AI Software Factory + Brain + 4 Skills operativos.
  - Dependencias PHP actualizadas (`Laravel 13.45`, `Inertia 3.8`, `Wayfinder 0.1.23`, `Laravel Boost 2.11.1`, `Pest 4.7.8`, `Pint 1.32.3`, `Rector 2.9.2`).
  - Dependencias JS/TS actualizadas (`React 19.3.1`, `@inertiajs/react 3.11.0`, `Tailwind 4.3.5`, `Vite 8.4.1`, `TypeScript 6.0.3`, `ESLint 9.39.5` con sus 8 plugins instalados).
  - Todos los quality gates pasan con exit code `0`: `php artisan test`, `pint --test`, `tsc --noEmit`, `eslint resources/js`, `npm run build`.
  - `GET /` (`resources/js/pages/welcome.tsx`) funcional tal como lo confirmó el usuario.
- **Próximos pasos sugeridos (esperando prioridad del usuario):**
  1. Guardar URL local del proyecto en el Brain si el usuario la comparte (para pruebas browser).
  2. Blindar el baseline `LastFmSyncWeekly` con tests Pest reales (`Http::fake()` + SQLite `:memory:`).
  3. Definir la primera feature de negocio o refactor con DTOs usando el flujo Contract-First.
