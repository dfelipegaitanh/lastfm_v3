# ADR-0002: Evolución Contract-First (DTOs tipados + Interfaces TS 1:1 + Wayfinder)

- **Estado:** Aceptado para toda nueva feature a partir del baseline `87f2086e`
- **Contexto:** En `87f2086e` todavía no existe `app/Data/` ni pantallas conectadas a BD (`welcome.tsx` es estático y `FetchWeeklyTracksAction` devuelve arrays crudos). Crecer el producto pasando arrays sueltos entre Laravel e Inertia genera drift silencioso y bugs de nulabilidad.
- **Decisión:**
  1. Toda nueva frontera de datos (controllers Inertia, nuevos refactors de Actions) usará DTOs `final readonly class` en `app/Data/<Dominio>/<Nombre>Data.php` con constructores tipados y named constructors (`fromApi()`, `fromModel()`).
  2. Cada pantalla Inertia tendrá su contrato escrito en `.agents/brain/contracts/<modulo>.md` ANTES de delegar código, con espejo 1:1 en `resources/js/types/`.
  3. Toda navegación o envío de formularios desde React usará funciones tipadas de Wayfinder (`@/routes` o `@/actions`), jamás URLs hardcodeadas.
  4. Todo cambio en esquema o queries de charts respetará explícitamente `user` y `play_count_limit` (hasta que exista un ADR explícito que cambie el modelo de identidad).
- **Consecuencias:**
  - `backend-developer` y `frontend-developer` trabajan contra el mismo contrato inmutable.
  - `qa-engineer` puede auditar mecánicamente PHP DTO vs TypeScript interface vs test Pest sin ambigüedad.
