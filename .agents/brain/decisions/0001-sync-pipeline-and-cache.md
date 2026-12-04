# ADR-0001: Pipeline `LastFmSyncWeekly` desacoplado en Actions + Caché permanente en `LastFmClient`

- **Estado:** Aceptado e implementado (baseline `87f2086e`)
- **Contexto:** Sincronizar cientos de semanas de un usuario de Last.fm implica miles de llamadas HTTP (`getweeklytrackchart` + `track.getinfo` por canción) y miles de escrituras relacionales que fácilmente generan N+1 o rate-limits.
- **Decisión:**
  1. `LastFmSyncWeekly` solo orquesta el bucle por semana, telemetría condicional (`LASTFM_SHOW_LOGS`) y `try/catch` sin abortar el lote completo.
  2. La lectura externa vive en `FetchWeeklyTracksAction` y la escritura idempotente en `PersistWeeklyChartAction` (con mapas en memoria, `insertOrIgnore` para pivots y `upsert` para playcounts).
  3. `LastFmClient` envuelve toda llamada HTTP con `Cache::rememberForever` (excepto `user.getweeklychartlist`), permitiendo resetear la BD y re-sincronizar casi sin golpear la API real.
- **Consecuencias:**
  - Nunca borrar caché global (`cache:clear`) sin aprobación del usuario.
  - En tests Pest es obligatorio limpiar estado estático (`LastFmClient::resetCallLog()` y tener presentes los mapas estáticos de `PersistWeeklyChartAction`) y usar `Http::fake()`.
  - Toda nueva fuente externa o comando de sync debe seguir esta misma anatomía (`Command` → `Fetch*Action` + `Persist*Action` + `app/Clients/<Servicio>Client`).
