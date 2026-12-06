# Frontend & Sistema de Diseño

Documentación técnica del frontend de **LastFM v3** construido con **React 19** (React Compiler), **Inertia v3**, **Vite 8 (`rolldown`)**, **TypeScript 6 (`strict`)**, **Tailwind CSS v4** y **shadcn/ui**.

> [← Volver a la Ficha Técnica Global](../ficha-tecnica.md) · [README](../../README.md)

---

## 1. Stack, Bundler y Reglas Estáticas

| Pieza | Configuración real | Detalle técnico |
| :--- | :--- | :--- |
| **Vite 8 (`vite.config.js`)** | `laravel`, `inertia`, `react`, `tailwindcss`, `wayfinder` | Resolución automática de páginas `resources/js/pages/*.tsx` con `@inertiajs/vite` y `formVariants: true` en Wayfinder |
| **React 19** | `babel-plugin-react-compiler` + `strictMode: true` | Compilación automática de memoización; requiere cumplir estrictamente las Rules of React |
| **TypeScript 6 (`tsconfig.json`)** | `strict: true`, `noImplicitAny: true`, alias `@/*` | Sin `baseUrl` (deprecado en TS 6); alias `@/*` apunta directo a `./resources/js/*` |
| **ESLint 9 (`eslint.config.js`)** | `react-hooks` v7 (`set-state-in-effect`), `consistent-type-imports`, `import/order`, `@stylistic` | Exige `import type`, orden alfabético de imports, llaves obligatorias (`curly: all`) y línea en blanco alrededor de `if`/`return`/`for`/`try`/`throw` |
| **macOS Intel + Node `22.11.0`** | `@rolldown/binding-darwin-x64`: `"1.3.4"` exacto | Pin exacto en `package.json` para el binding nativo de `rolldown` en `devDependencies` |

---

## 2. Arquitectura de Tema: `color-scheme` + `light-dark()` + Anti-FOUC

El diseño visual sigue una estrategia **CSS-first** sin clases `.dark` heredadas en los tokens principales, combinando [`resources/views/app.blade.php`](../../resources/views/app.blade.php) y [`resources/css/app.css`](../../resources/css/app.css):

```mermaid
flowchart TD
    Boot["Carga HTML inicial\nresources/views/app.blade.php"] --> Meta["<meta name='color-scheme' content='light dark'>"]
    Meta --> Script["Script bloqueante inline pre-paint\nlee localStorage.getItem('color-scheme')"]
    Script --> CSS["resources/css/app.css\n:root { color-scheme: light dark; }\n&:has(> head > meta[content='dark'|'light'])"]
    CSS --> Tokens["Tokens semánticos light-dark()\n--background, --card, --card-header,\n--popover, --muted, --border, --ring\n+ --brand-accent (#dc2626 / #ef4444)"]

    User["ColorSchemeToggle\n(Two-State Toggle en welcome.tsx)"] -->|Clic cambia a opuesto del render| CheckOS{"¿Coincide con\nel OS actual?"}
    CheckOS -- Sí --> Clear["localStorage.removeItem('color-scheme')\n<meta content='light dark'> (Auto)"]
    CheckOS -- No --> Save["localStorage.setItem('color-scheme', target)\n<meta content='light'|'dark'> (Fijo)"]
    Tab["Otra pestaña cambia localStorage"] -->|StorageEvent| User
```

> **Nota técnica conocida:** [`resources/js/app.tsx`](../../resources/js/app.tsx) aún invoca `initializeTheme()` de [`use-appearance.tsx`](../../resources/js/hooks/use-appearance.tsx) (`localStorage 'appearance'` + clase `.dark`), mientras los tokens de `app.css` y `welcome.tsx` operan sobre `color-scheme` + `light-dark()`.

---

## 3. Vista Principal `/` ([`resources/js/pages/welcome.tsx`](../../resources/js/pages/welcome.tsx))

Servida por `GET /` (`route('home')`) en modo **Zero-Login** sin autenticación ni consultas a base de datos todavía (directorio estático de referencia):

### 3.1 Componentes clave implementados

1. **`ColorSchemeToggle`:**
   - Implementa *Two-State Toggle* (`Auto` siguiendo al sistema operativo vs `Fijo` en `'light'` o `'dark'`).
   - Escucha `matchMedia('(prefers-color-scheme: dark)')` y `window.addEventListener('storage', ...)` para sincronización entre pestañas sin limpiar `localStorage` cuando cambia el sistema.
2. **`ArtistGalleryHoverCard`:**
   - Envuelve cada fila de artista con `HoverCard` (`openDelay={120}`, `closeDelay={220}`) + `Carousel` de `shadcn/ui` (`embla-carousel-react` con `loop: true`).
   - Muestra contador dinámico (`current + 1 / 4`), botones Anterior/Siguiente (`data-slot="carousel-previous|next"`), dots interactivos (`role="tab"`, `aria-selected`) y `Top Track`.
3. **Tabla semántica accesible y LCP:**
   - Contenedor scrollable `overflow-x-auto` con `tabIndex={0}`, `role="region"`, `aria-labelledby="artists-table-caption"`, `<caption>` oculto para lectores de pantalla y encabezados `<th scope="col">` / `<th scope="row">`.
   - Optimización LCP: el primer artista (`Metallica`) carga con `fetchPriority="high"` y `loading="eager"`, mientras los demás usan `loading="lazy"`.

### 3.2 Activos de Galería en `public/images/artists/` (`12` imágenes locales)

| Metallica (`1..4.jpg`) | The Beatles (`1..4.jpg`) | BABYMONSTER (`1..4.png`) |
| :---: | :---: | :---: |
| ![Metallica](../../public/images/artists/metallica/1.jpg) | ![The Beatles](../../public/images/artists/the-beatles/1.jpg) | ![BABYMONSTER](../../public/images/artists/babymonster/1.png) |
| **Top Track:** *Enter Sandman* | **Top Track:** *Here Comes the Sun* | **Top Track:** *SHEESH* |

---

## 4. Inventario de Primitivos UI, Hooks y Wayfinder

- **28 primitivos `shadcn/ui` ([`resources/js/components/ui/`](../../resources/js/components/ui)):**
  `alert`, `avatar`, `badge`, `breadcrumb`, `button`, `card`, `carousel`, `checkbox`, `collapsible`, `dialog`, `dropdown-menu`, `hover-card`, `icon`, `input-otp`, `input`, `label`, `navigation-menu`, `placeholder-pattern`, `select`, `separator`, `sheet`, `sidebar`, `skeleton`, `sonner`, `spinner`, `toggle-group`, `toggle`, `tooltip`.
- **Hooks ([`resources/js/hooks/`](../../resources/js/hooks)):** `use-appearance.tsx`, `use-clipboard.ts`, `use-mobile.tsx`.
- **Utilidades y tipos:** `cn()` + `toUrl()` en [`resources/js/lib/utils.ts`](../../resources/js/lib/utils.ts) y contratos TS en [`resources/js/types/`](../../resources/js/types).
- **Wayfinder (autogenerado, ignorado en Git):** `resources/js/actions/`, `resources/js/routes/`, `resources/js/wayfinder/`.

---

## 5. Deuda Menor Detectada

- **Título duplicado en `/`:** `welcome.tsx` declara `<Head title="Artistas Destacados - LastFM v3" />` y `app.tsx` concatena `- ${appName}`, produciendo `"Artistas Destacados - LastFM v3 - LastFM v3"` en `<title>`. Basta dejar `<Head title="Artistas Destacados" />`.
