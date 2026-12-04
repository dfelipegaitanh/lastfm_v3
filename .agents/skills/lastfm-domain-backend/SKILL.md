---
name: lastfm-domain-backend
description: >-
  Guides Laravel 13 and PHP 8.3+ backend development for lastfm_v3. Use when creating or modifying
  LastFm* models, migrations, Actions, DTOs, HTTP Clients, Artisan sync commands, Form Requests,
  Inertia controllers, or Wayfinder routes.
---

# Backend & Dominio Last.fm (`lastfm_v3`)

## Paso 0 — Contexto obligatorio
1. Lee `.agents/brain/domain-truth.md`, `.agents/brain/decisions/0001-sync-pipeline-and-cache.md` y `.agents/brain/lessons/gotchas.md`.
2. Si necesitas formatos de respuesta de la API de Last.fm (`#text`, `@attr`, escalares), consulta `lastfm_api_reference.md` en la raíz del repo en vez de buscar en la web.

## Reglas de arquitectura PHP 8.3+ / Laravel 13
1. **Strictness y estilos:** todo archivo PHP lleva `declare(strict_types=1);`, clases `final`, return types y parameter types explícitos, llaves en todos los `if`/`foreach`, y constructor property promotion.
2. **Modelos (`App\Models\LastFm*`):**
   - Prefijo obligatorio `LastFm*` y tablas `last_fm_*`. Prohibido crear modelos genéricos paralelos (`Artist`, `Track`, `Chart`).
   - Usar PHP Attributes de Laravel 13 (`#[Fillable]`, `#[Hidden]`, `#[WithoutTimestamps]`, `#[Scope]`).
   - Toda consulta de charts filtra por `user` y `play_count_limit`, y compara fechas por `$chart->from->timestamp` (nunca strings).
3. **Actions (`app/Actions/<Dominio>/<Verbo><Sustantivo>Action.php`):**
   - Patrón: `public static function run(...): ... { return app(self::class)->execute(...); }`.
   - Mantener persistencia idempotente sin N+1 (`firstOrCreate`, `insertOrIgnore`, `upsert`).
4. **DTOs (`app/Data/<Dominio>/<Nombre>Data.php`):**
   - `final readonly class` con propiedades tipadas y named constructors (`fromApi()`, `fromModel()`).
   - Son el contrato exacto entre API externa, Actions e `Inertia::render()`.
5. **Clientes HTTP (`app/Clients/<Servicio>Client.php`):**
   - Todo consumo HTTP externo va encapsulado en un Client con `resolve()`, caché y `callLog`. Prohibido `Http::` suelto en Commands, Actions o Controllers.
   - Configuración siempre vía `config('services.*')`; prohibido `env()` fuera de `config/`.
6. **Controllers delgados + Wayfinder:**
   - Recibir request validado (Form Request), delegar en Action/Service y devolver `Inertia::render('<pagina>', [...])`.
   - Usar rutas nombradas en `routes/web.php` y regenerar helpers tipados con `php artisan wayfinder:generate --no-interaction` tras cambiar rutas o controllers.
7. **Reset seeder:** si una migración agrega o elimina una tabla `last_fm_*`, actualizar `database/seeders/ResetLastFm.php` en el mismo cambio.

## Verificación obligatoria antes de entregar
1. Formatear PHP modificado: `vendor/bin/pint --dirty --format agent`
2. Si cambiaste rutas/controllers: `php artisan wayfinder:generate --no-interaction`
3. Correr tests afectados: `php artisan test --compact <archivo>` (nunca correr comandos destructivos ni `lastfm:sync-weekly` sin aprobación).
