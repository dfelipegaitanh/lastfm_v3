# Protocolo Operativo del Brain (Learning Loop)

## 1. Permisos de lectura y escritura
- **Todos los agentes** entran al Brain por `.agents/brain/INDEX.md` y cargan solo los archivos de su fila.
- **Escritura centralizada:** solo el **Orquestador** actualiza `.agents/brain/` (al definir contratos antes de delegar y al consolidar el cierre tras QA PASS).
- **`backend-developer` y `frontend-developer`** leen el Brain; si detectan un gotcha o discrepancia, lo reportan en su respuesta final sin editar el Brain directamente.
- **`qa-engineer`** es 100% solo lectura; si descubre un fallo repetible, deuda nueva o drift, añade una sección `Candidatos para el Brain` en su reporte.

## 2. Checklist obligatorio de cierre (tras QA PASS, < 2 min)
Antes de responder al usuario con el resumen final:
1. **¿Cambió esquema, config, comandos, rutas o dependencias backend?** → Actualizar `.agents/brain/domain-truth.md`.
2. **¿Cambió stack frontend, `app.css`, tokens, hooks, `tsconfig`/`eslint` o primitivos `shadcn/ui`?** → Actualizar `.agents/brain/frontend-truth.md`.
3. **¿Se creó o modificó una pantalla/endpoint Inertia?** → Crear o actualizar `.agents/brain/contracts/<modulo>.md`.
4. **¿Se tomó una decisión arquitectónica no obvia?** → Crear `.agents/brain/decisions/NNNN-titulo.md` (< 20 líneas) y registrarla en `INDEX.md`.
5. **¿QA atrapó una trampa repetible o deuda técnica nueva?** → Agregar 2–3 líneas a `.agents/brain/lessons/gotchas.md` (y borrar deuda ya saldada).
6. **¿Cambió el foco de trabajo?** → Actualizar `.agents/brain/specs/active.md`.

## 3. Reglas anti-podredumbre
- **Código gana:** ante cualquier contradicción entre el Brain y el código/BD real, el código es la verdad inmediata y el Brain se corrige en el mismo cambio.
- **Dieta estricta:** `INDEX.md` < 80 líneas · `lessons/gotchas.md` < 120 líneas · cada ADR < 25 líneas. Si se pasa, podar o archivar.
- **Cero secretos:** jamás escribir valores de `.env` (especialmente `LASTFM_API_KEY`) en ningún archivo del Brain.
