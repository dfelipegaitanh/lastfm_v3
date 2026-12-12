---
name: inertia-react-ui
description: >-
  Guides frontend development for lastfm_v3 using React 19 (React Compiler), Inertia v3, strict
  TypeScript, Tailwind CSS v4 (light-dark tokens), shadcn/ui primitives, ESLint stylistic rules,
  and Laravel Wayfinder (formVariants). Use when building or editing pages in resources/js/pages,
  components, TypeScript data contracts, forms, tables, or dark/light mode styling.
---

# Frontend React 19 + Inertia v3 + Tailwind v4 + Wayfinder (`lastfm_v3`)

## Paso 0 — Contexto y contrato obligatorio
1. Lee `.agents/brain/frontend-truth.md`, `.agents/brain/decisions/0002-contract-first-architecture.md`, `.agents/brain/decisions/0003-frontend-design-system-and-tooling.md` y `.agents/brain/lessons/gotchas.md`.
2. Lee el contrato asignado en `.agents/brain/contracts/<modulo>.md`. Si falta una prop o ruta Wayfinder, repórtalo al Orquestador en vez de inventar datos mock o hardcodear URLs.

## Reglas de arquitectura e implementación
1. **Contratos TypeScript 1:1 (`resources/js/types/`):**
   - Definir interfaces estrictas por módulo (ej. `resources/js/types/lastfm.ts`) y re-exportarlas en `resources/js/types/index.ts`.
   - Respetar `tsconfig.json` (`strict`, `noImplicitAny`, `isolatedModules`, sin `"baseUrl"`) y cero `any` en props de contrato.
2. **Wayfinder con `formVariants: true`:**
   - Importar siempre desde `@/routes` o `@/actions` (generados por `php artisan wayfinder:generate`). Nunca editar `resources/js/{actions,routes,wayfinder}/` a mano ni hardcodear URLs.
   - Para formularios Inertia v3, preferir `<Form {...action.form()}>` o `useForm`.
3. **Inertia v3 + React 19 Compiler:**
   - `@inertiajs/vite` resuelve páginas automáticamente en `resources/js/pages/*.tsx`; `<TooltipProvider>` y `<Toaster />` (`sonner`) ya envuelven la app en `resources/js/app.tsx`.
   - `babel-plugin-react-compiler` está activo: escribe componentes puros sin abusar de `useMemo`/`useCallback`.
   - Usar `<Link>`, `<Form>` / `useForm`, `useHttp` (peticiones standalone) y `<Deferred>` + `<Skeleton>` cuando el contrato use `Inertia::defer()`.
4. **Diseño CSS-First (`resources/css/app.css`) + `shadcn/ui`:**
   - Reutilizar los 27 primitivos de `resources/js/components/ui/` + `lucide-react` + `cn()` de `@/lib/utils`.
   - Usar exclusivamente tokens semánticos (`bg-background`, `bg-card`, `bg-card-header`, `text-foreground`, `text-muted-foreground`, `border-border`, `ring-ring`) impulsados por `light-dark()` y `<meta name="color-scheme">`. No hardcodear colores ni depender de clases `.dark` custom.
   - Si implementas toggle de tema, usa Two-State Toggle sobre `localStorage.getItem('color-scheme')` y `<meta name="color-scheme">`.
5. **Accesibilidad en tablas y dashboards:**
   - `<caption className="sr-only">`, `<th scope="col">`, `<th scope="row">`, contenedor scrollable por teclado (`tabIndex={0}`, `role="region"`, `aria-labelledby`), `tabular-nums` en métricas, y manejo explícito de `null` (ej. sin álbum, sin imagen, sin MBID) y estados vacíos.
6. **ESLint estricto (`eslint.config.js`):**
   - `import type { ... }` separado y obligatorio; imports ordenados alfabéticamente por grupos (`builtin`, `external`, `internal`, `parent`, `sibling`, `index`).
   - Llaves en todo bloque (`curly: all`, `1tbs`) y **línea en blanco antes y después** de `if`, `return`, `for`, `while`, `do`, `switch`, `try`, `throw`.

## Skills complementarias y precedencia
Si están disponibles en la sesión, consúltalas como apoyo técnico **subordinado siempre a las reglas de este archivo y `.agents/brain/`**:
- **`shadcn`**: composición de primitivos, layout (`gap-*`, `size-*`, `FieldGroup`) y consulta/instalación de componentes faltantes (`npx shadcn@latest docs|search|add`), reutilizando primero los existentes en `resources/js/components/ui/` y sin `.dark` overrides.
- **`modern-web-guidance`**: patrones modernos de HTML/CSS, tablas, diálogos, formularios, accesibilidad y fechas/timezones.
- **`laravel-inertia-react`**: solo como referencia de API Inertia v3 (`<Form>`, `useForm`, `useHttp`, `<Deferred>`, partial reloads). **Ignora** sus ejemplos con Ziggy `route()`, carpetas PascalCase (`Pages/`, `Layouts/`) y colores raw (`bg-white`, `text-gray-*`).
- **`vercel-react-best-practices`**: solo para eliminar waterfalls, cuidar el bundle y evitar re-renders. **Ignora** reglas de Next.js/RSC y no agregues `useMemo`/`useCallback` manuales salvo caso medido (el React Compiler ya compila).

## Verificación obligatoria antes de entregar
1. `npx tsc --noEmit`
2. `npx eslint resources/js`
3. `npm run build`
