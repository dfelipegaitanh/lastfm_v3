# Verdad del Frontend — `lastfm_v3`

> **Baseline verificado contra código real (`87f2086e` + patrones confirmados en `main`).**
> **Regla de frescura:** si `vite.config.js`, `resources/css/app.css`, `tsconfig.json` o `eslint.config.js` contradicen este archivo, el código gana y este archivo se actualiza en el mismo cierre.

## 1. Stack y Build (`vite.config.js` + `package.json`)

- **Core:** React `19.3.1`, `@inertiajs/react` `3.11.0`, `@inertiajs/vite` `3.11.0`, TypeScript `6.0.3`, Tailwind CSS `4.3.5` (`@tailwindcss/vite`), Vite `8.4.1` (`rolldown 1.3.4`).
- **Plugins activos en `vite.config.js`:**
  - `laravel({ input: ['resources/css/app.css', 'resources/js/app.tsx'], refresh: true })`
  - `inertia()` (`@inertiajs/vite`) — resuelve páginas `resources/js/pages/*.tsx` automáticamente; `app.tsx` **no** usa `resolve:` manual.
  - `react({ babel: { plugins: ['babel-plugin-react-compiler'] } })` — **React Compiler activo**: evita `useMemo`/`useCallback` manuales innecesarios y respeta estrictamente las Rules of React.
  - `tailwindcss()` — Tailwind v4 CSS-first (no existe `tailwind.config.js`).
  - `wayfinder({ formVariants: true })` — genera rutas/acciones tipadas en `resources/js/routes/` y `resources/js/actions/` con soporte `.form()` (incluye rutas de `boost`, `health` e `inertia devtools` cuando los paquetes están instalados).

## 2. Entrada, Layout Raíz y Tema (`app.blade.php`, `app.tsx`, `app.css`)

- **Template raíz (`resources/views/app.blade.php`):**
  - Carga fuente `Instrument Sans` (400, 500, 600, 700) vía Bunny Fonts.
  - Inyecta `<meta name="color-scheme" content="light dark">` y un `<script>` bloqueante anti-FOUC que lee `localStorage.getItem('color-scheme') ?? 'light dark'`.
  - `<body class="font-sans antialiased bg-background text-foreground">`.
- **Bootstrap React (`resources/js/app.tsx`):**
  - `createInertiaApp({ strictMode: true, withApp(app) { ... } })`.
  - Envuelve toda la app en `<TooltipProvider delayDuration={0}>` y `<Toaster />` (`sonner`).
- **Sistema de diseño (`resources/css/app.css`):**
  - Basado en `color-scheme: light dark` + función CSS nativa **`light-dark()`** + `&:has(> head > meta[name="color-scheme"][content="dark"|"light"])`.
  - Tokens semánticos expuestos en `@theme`: `background`, `foreground`, `card`, `card-header`, `card-foreground`, `popover`, `primary`, `secondary`, `muted`, `muted-foreground`, `accent`, `destructive`, `border`, `input`, `ring`.
  - Identidad visual Last.fm: `--brand-accent` (`#dc2626` light / `#ef4444` dark) aplicada en `--ring` y `accent-color` nativo, más `scrollbar-width: thin` y `scrollbar-color`.

## 3. Inventario Real de `resources/js/` y `public/`

- **Primitivos `shadcn/ui` disponibles (`resources/js/components/ui/`, 27 componentes):**
  `alert`, `avatar`, `badge`, `breadcrumb`, `button`, `card`, `carousel`, `checkbox`, `collapsible`, `dialog`, `dropdown-menu`, `hover-card`, `icon`, `input`, `input-otp`, `label`, `navigation-menu`, `placeholder-pattern`, `select`, `separator`, `sheet`, `sidebar`, `skeleton`, `sonner`, `spinner`, `toggle`, `toggle-group`, `tooltip`. *(Reutilizar siempre antes de crear componentes custom).*
- **Hooks (`resources/js/hooks/`):** `use-appearance.tsx`, `use-clipboard.ts`, `use-mobile.tsx`.
- **Utilidades (`resources/js/lib/utils.ts`):** `cn(...inputs)` (`clsx` + `tailwind-merge`) y `toUrl(url)`.
- **Tipos (`resources/js/types/`):** `index.ts` (barrel `export type *`), `ui.ts`, `global.d.ts`, `vite-env.d.ts`. Todo contrato de dominio va en archivos dedicados (ej. `resources/js/types/lastfm.ts`) re-exportados desde `index.ts`.
- **Wayfinder (autogenerados, NO editar a mano):** `resources/js/wayfinder/`, `resources/js/routes/`, `resources/js/actions/`.
- **Assets locales disponibles:** `public/images/artists/{babymonster,metallica,the-beatles}/1..4`.

## 4. Guardrails Estrictos de TypeScript y ESLint

- **`tsconfig.json`:** alias `@/*` → `./resources/js/*` (sin `"baseUrl"`, deprecado en TS 6), con `strict: true`, `noImplicitAny: true`, `isolatedModules: true`, `forceConsistentCasingInFileNames: true` (`npx tsc --noEmit` pasa en verde).
- **`eslint.config.js` (todas sus `devDependencies` instaladas; `npx eslint resources/js` pasa en verde):**
  - `@typescript-eslint/consistent-type-imports`: `import type { ... }` obligatorio y separado.
  - `import/order`: orden alfabético por grupos (`builtin`, `external`, `internal`, `parent`, `sibling`, `index`) con `eslint-import-resolver-typescript`.
  - `eslint-plugin-react-hooks` `^7.1.1` (`recommended-latest`): incluye `react-hooks/set-state-in-effect` (no invocar `setState` síncrono dentro de `useEffect`).
  - `curly: all` y `@stylistic/brace-style: 1tbs` (prohibido bloques single-line).
  - `@stylistic/padding-line-between-statements`: **línea en blanco obligatoria antes y después** de `if`, `return`, `for`, `while`, `do`, `switch`, `try`, `throw`.
  - Directorios ignorados por ESLint: `resources/js/actions/**`, `resources/js/routes/**`, `resources/js/wayfinder/**`, `resources/js/components/ui/*`.
