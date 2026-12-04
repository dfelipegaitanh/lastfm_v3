# Contrato: `<nombre-pagina>` (`<METODO> <URI>`)

- **Ruta nombrada:** `<route.name>` → `App\Http\Controllers\<Controller>`
- **Página Inertia:** `Inertia::render('<pagina>')` ↔ `resources/js/pages/<pagina>.tsx`
- **Identidad de dominio aplicada:** `user` + `play_count_limit` *(especificar cómo se filtran los charts)*
- **Test de contrato:** `tests/Feature/<Nombre>Test.php`

## Props Inertia

| Prop | DTO PHP (`app/Data/...`) | Tipo TS (`resources/js/types/...`) | Modo (`Eager` / `Inertia::defer()` / `Inertia::optional()`) |
| :--- | :--- | :--- | :--- |
| `` | `` | `` | `` |

## Definición exacta de campos (PHP ↔ TS)

### `<NombreData>` ↔ `<Nombre>`
- `campo`: `int` ↔ `number`
- `opcional`: `?string` ↔ `string | null`

## Validación, errores y estados UI
- **Form Request / query params:**
- **Estado vacío (sin semanas sincronizadas):**
- **Loading / Skeleton (si usa `Inertia::defer()`):**
