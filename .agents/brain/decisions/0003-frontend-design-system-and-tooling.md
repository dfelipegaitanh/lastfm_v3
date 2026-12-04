# ADR-0003: Sistema de Diseño CSS-First (`light-dark()`), React Compiler y Primitivos `shadcn/ui`

- **Estado:** Aceptado y vigente
- **Contexto:** El proyecto corre sobre Tailwind CSS v4, React 19 con React Compiler, Inertia v3 y 27 primitivos Radix/`shadcn/ui` ya instalados. Mezclar colores hardcodeados, CSS custom paralelo o memoización manual innecesaria rompe el modo oscuro y ensucia el código.
- **Decisión:**
  1. **Tema y Dark Mode:** usar exclusivamente los tokens semánticos de `resources/css/app.css` (`bg-background`, `bg-card`, `bg-card-header`, `text-foreground`, `text-muted-foreground`, `border-border`) impulsados por `light-dark()` y `<meta name="color-scheme">`. Los toggles de tema siguen el patrón Two-State Toggle sobre `localStorage.getItem('color-scheme')` y `<meta name="color-scheme">` (borrando la clave al coincidir con el OS).
  2. **UI Primitives:** reutilizar siempre los componentes de `resources/js/components/ui/` y `lucide-react` antes de crear componentes desde cero.
  3. **React Compiler & Wayfinder:** escribir componentes React puros sin `useMemo`/`useCallback` defensivos innecesarios; todas las navegaciones y formularios usan Wayfinder (`@/routes`, `@/actions`, `.form()`).
  4. **Accesibilidad en vistas de datos:** tablas con `<caption className="sr-only">`, `<th scope="col|row">`, contenedor scrollable por teclado (`tabIndex={0}`, `role="region"`) y `tabular-nums` en métricas numéricas.
- **Consecuencias:**
  - Consistencia visual automática entre modo claro/oscuro y controles nativos del navegador (`accent-color`, scrollbars).
  - `frontend-developer` y `qa-engineer` validan contra `frontend-truth.md`, `tsc --noEmit` estricto y `eslint.config.js` antes de cerrar cualquier entrega.
