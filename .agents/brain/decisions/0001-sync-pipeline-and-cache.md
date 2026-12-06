# ADR-0001: Pipeline `lastfm:sync-weekly` desacoplado + Caché permanente en `LastFmClient`

- **Estado:** Superado por [ADR-0004](0004-lastfm-sync-parallel-pipeline.md) (baseline `87f2086e` eliminado; diseño vigente documentado en ADR-0004).
- **Contexto:** Estableció la regla base de aislar toda llamada externa en `app/Clients/<Servicio>Client.php` con `Cache::rememberForever` (excepto `user.getweeklychartlist`), nunca limpiar caché sin permiso del usuario y siempre probar con `Http::fake()`.
- **Consecuencias vigentes:**
  - Nunca borrar caché global (`cache:clear`) sin aprobación del usuario.
  - Todo consumo HTTP externo vive en `app/Clients/<Servicio>Client.php`, nunca `Http::` suelto en Commands, Actions o Controllers.
