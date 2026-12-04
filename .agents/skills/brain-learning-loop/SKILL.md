---
name: brain-learning-loop
description: >-
  Standardizes how the Orchestrator updates .agents/brain/ after QA passes a feature or bugfix.
  Use at the end of every completed implementation cycle to prevent documentation drift and persist
  architectural decisions, contracts, and QA lessons.
---

# Brain Learning Loop (`lastfm_v3`)

Ejecutar este procedimiento **solo después de que `qa-engineer` emita `PASS`** (toma menos de 2 minutos y evita que el Brain se pudra).

## Pasos obligatorios
1. **Revisar evidencia real del cambio:** inspeccionar `git diff --stat` y la sección `Candidatos para el Brain` del reporte de `qa-engineer` (más cualquier hallazgo de `backend-developer` o `frontend-developer`).
2. **Sincronizar Memoria Semántica (`domain-truth.md` y `frontend-truth.md`):**
   - Actualizar `domain-truth.md` si cambiaron tablas/migraciones, modelos, comandos Artisan, DTOs/Actions, config `services.*`, rutas o tests.
   - Actualizar `frontend-truth.md` si cambiaron `vite.config.js`, `resources/css/app.css` (tokens/tema), hooks, primitivos `shadcn/ui`, `tsconfig.json` o `eslint.config.js`.
3. **Sincronizar Contratos (`.agents/brain/contracts/<modulo>.md`):**
   - Confirmar que cada campo PHP DTO y TypeScript coincide 1:1 con el código final aprobado (no con el borrador inicial si hubo ajustes durante QA).
4. **Registrar ADRs si hubo decisión estructural (`.agents/brain/decisions/NNNN-slug.md`):**
   - Máximo 20 líneas: `Estado`, `Contexto`, `Decisión`, `Consecuencias`.
   - Actualizar la lista en `.agents/brain/INDEX.md`.
5. **Consolidar Memoria Episódica (`.agents/brain/lessons/gotchas.md`):**
   - Agregar 2–3 líneas por cada trampa repetible o deuda técnica nueva detectada por QA.
   - Eliminar ítems que ya fueron resueltos definitivamente en código.
6. **Actualizar Memoria de Trabajo (`.agents/brain/specs/active.md`):**
   - Marcar lo completado y dejar claro el estado actual para la próxima sesión.

## Guardrails de calidad del Brain
- `INDEX.md` debe mantenerse bajo 80 líneas y `lessons/gotchas.md` bajo 120 líneas.
- Nunca pegar secretos ni valores del `.env`.
- Verificar que ningún archivo contradiga el código actual (`Código gana, Brain se sincroniza`).
