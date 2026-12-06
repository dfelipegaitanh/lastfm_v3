"""
Workflow reutilizable para documentar en paralelo archivos PHP de un diff/commit
y sintetizar un diagrama de integración end-to-end en `<output_dir>/integracion.md`.

Uso vía `run_workflow`:
- ScriptPath: ".agents/workflows/doc-php-reference.py"
- Args (todos opcionales):
  - git_range: rango git para `git diff --name-only` (default: "main..HEAD")
  - files: lista explícita de rutas PHP (si se pasa, omite `git diff`)
  - output_dir: carpeta destino (default: "docs/reference")
  - exclude_prefixes: prefijos a excluir (default: ["tests/", ".agents/", "docs/"])
  - group_prefixes: mapa {"prefijo/": "archivo_agrupado.md"} (default: {"app/Data/": "dtos.md"})
  - model: modelo para la fase paralela (default: "flash")
"""

import os
import re
import subprocess

git_range = args.get("git_range", "main..HEAD")
explicit_files = args.get("files")
output_dir = args.get("output_dir", "docs/reference").rstrip("/")
exclude_prefixes = tuple(args.get("exclude_prefixes", ["tests/", ".agents/", "docs/"]))
group_prefixes = args.get("group_prefixes", {"app/Data/": "dtos.md"})
parallel_model = args.get("model", "flash")


def slugify_path(path: str) -> str:
    base = os.path.splitext(os.path.basename(path))[0]
    kebab = re.sub(r"([a-z0-9])([A-Z])", r"\1-\2", base).lower()
    kebab = re.sub(r"[^a-z0-9]+", "-", kebab).strip("-")
    if "/Models/" in path and not kebab.startswith("model-"):
        return f"model-{kebab}.md"
    if "/migrations/" in path and not kebab.startswith("migration-"):
        return f"migration-{kebab}.md"
    return f"{kebab}.md"


def discover_php_files() -> list[str]:
    if explicit_files:
        return [f for f in explicit_files if f.endswith(".php")]
    raw = subprocess.check_output(
        ["git", "diff", "--name-only", git_range],
        text=True,
    )
    return [
        line.strip()
        for line in raw.splitlines()
        if line.strip().endswith(".php")
        and not line.strip().startswith(exclude_prefixes)
    ]


def build_targets(php_files: list[str]) -> list[dict]:
    grouped: dict[str, list[str]] = {}
    targets: list[dict] = []

    for path in php_files:
        matched_group = next(
            (out_name for prefix, out_name in group_prefixes.items() if path.startswith(prefix)),
            None,
        )
        if matched_group:
            grouped.setdefault(matched_group, []).append(path)
        else:
            targets.append({
                "title": os.path.basename(path),
                "files": [path],
                "output": f"{output_dir}/{slugify_path(path)}",
            })

    for out_name, files in grouped.items():
        targets.insert(0, {
            "title": f"Agrupado ({out_name})",
            "files": sorted(files),
            "output": f"{output_dir}/{out_name}",
        })

    return targets


phase("Descubrimiento")
php_files = discover_php_files()
targets = build_targets(php_files)
log(f"Archivos PHP detectados: {len(php_files)} -> {len(targets)} tareas de documentación en {output_dir}/")

if not targets:
    raise RuntimeError(f"No se encontraron archivos PHP para documentar (git_range={git_range}).")

phase("Documentación paralela")


def build_prompt(item: dict) -> str:
    files_list = "\n".join(f"- {f}" for f in item["files"])
    return f"""Documentar {item['title']} en {item['output']}

Lee únicamente estos archivos PHP del repositorio:
{files_list}

Genera documentación técnica concisa en español en `{item['output']}` (usando `write_file` con `Overwrite=true`).
NO modifiques ningún otro archivo.

Estructura obligatoria (concisa y directa, sin relleno):
1. **Propósito:** 1-2 oraciones sobre qué hace este componente.
2. **Firmas y Métodos / Propiedades Públicas:** lista o tabla exacta leída del código real (si hay varios archivos agrupados, una sección corta por cada clase/enum).
3. **Dependencias:** de qué clases/facades/tablas depende y quién lo consume.
4. **Qué problema resuelve / mejoras:** qué fallo, cuello de botella o deuda técnica resuelve.

Al terminar, llama a `finish` devolviendo un resumen de 2 líneas con la ruta `{item['output']}` y el rol de este archivo para la síntesis final.
"""


doc_summaries = await parallel(
    targets,
    lambda item: agent(
        prompt=build_prompt(item),
        schema={"type": "string"},
        role=f"Doc {item['title']}",
        model=parallel_model,
        workspace="inherit",
    ),
)

for s in doc_summaries:
    log(s)

phase("Síntesis")

summaries_blob = "\n".join(f"- {s}" for s in doc_summaries)
output_paths = "\n".join(f"- {item['output']}" for item in targets)
integration_path = f"{output_dir}/integracion.md"

synthesis_result = await agent(
    prompt=f"""Sintetizar integración punta a punta en {integration_path}

Lee los archivos de referencia generados en `{output_dir}/`:
{output_paths}

Resúmenes recibidos de la fase paralela:
{summaries_blob}

Escribe `{integration_path}` (con `write_file`, `Overwrite=true`) en español explicando cómo se conectan todos los componentes de punta a punta:
1. **Resumen del flujo end-to-end** cubriendo entrada, orquestación, cliente/caché, servicios, DTOs/excepciones y modelos/BD.
2. **Diagrama Mermaid** (`flowchart TD` o `sequenceDiagram`, sintaxis válida sin etiquetas HTML en nodos) mostrando la conexión entre todos los componentes.
3. **Tabla de Flujo de Datos:** Paso, Componente origen, Dato/DTO transferido, Componente destino, Persistencia / Caché.
4. **Índice de Referencia:** enlaces relativos a cada archivo en `{output_dir}/`.

Al terminar, llama a `finish` confirmando que `{integration_path}` quedó creado y resumiendo las secciones incluidas.
""",
    schema={"type": "string"},
    role="Síntesis integracion.md",
    workspace="inherit",
)

log(synthesis_result)
