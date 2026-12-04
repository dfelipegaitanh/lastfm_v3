---
trigger: model_decision
description: Punto de entrada al Brain operativo de lastfm_v3 (.agents/brain/INDEX.md). Consultar antes de planificar, implementar o verificar cualquier cambio sobre dominio Last.fm, sync semanal, modelos, DTOs, Inertia, React o tests.
---

# Acceso al Brain de `lastfm_v3`

La memoria estructurada y fuente de verdad del proyecto vive en `.agents/brain/`.

1. Lee **primero** `.agents/brain/INDEX.md` y carga únicamente los archivos indicados para tu rol y tarea.
2. Nunca dupliques reglas del dominio fuera de `.agents/brain/domain-truth.md`.
3. Respeta estrictamente la lista de comandos prohibidos en `.agents/brain/domain-truth.md` (sección 7) y el Learning Loop en `.agents/brain/PROTOCOL.md`.
