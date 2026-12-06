# `config/services.php`

## 1. Propósito
Archivo de configuración estándar de Laravel (`declare(strict_types=1);`) que centraliza en un arreglo asociativo las credenciales y parámetros de conexión para servicios externos de mensajería/notificaciones y para la API de Last.fm.

## 2. Firmas y Métodos / Propiedades Públicas
No define clases, enums ni métodos; retorna un arreglo asociativo con las siguientes claves de primer nivel y subclave/valor por defecto desde `env()`:

- `postmark`:
  - `key`: `env('POSTMARK_API_KEY')` (sin valor por defecto)
- `resend`:
  - `key`: `env('RESEND_API_KEY')` (sin valor por defecto)
- `ses`:
  - `key`: `env('AWS_ACCESS_KEY_ID')` (sin valor por defecto)
  - `secret`: `env('AWS_SECRET_ACCESS_KEY')` (sin valor por defecto)
  - `region`: `env('AWS_DEFAULT_REGION', 'us-east-1')`
- `slack`:
  - `notifications.bot_user_oauth_token`: `env('SLACK_BOT_USER_OAUTH_TOKEN')` (sin valor por defecto)
  - `notifications.channel`: `env('SLACK_BOT_USER_DEFAULT_CHANNEL')` (sin valor por defecto)
- `lastfm`:
  - `key`: `env('LASTFM_API_KEY')` (sin valor por defecto)
  - `user`: `env('LASTFM_USER', 'svigle')`
  - `url`: `env('LASTFM_API_URL', 'http://ws.audioscrobbler.com/2.0/')`
  - `top_songs`: `env('LASTFM_TOP_SONGS', 20)`
  - `show_logs`: `env('LASTFM_SHOW_LOGS', false)`

## 3. Dependencias
- **Depende de:** exclusivamente del helper global `env()` de Laravel para resolver las variables de entorno en tiempo de carga/cacheo de configuración; no referencia clases, facades ni tablas de base de datos.
- **Quién lo consume:** el sistema de configuración de Laravel (`config('services.*')`) para drivers integrados/paquetes (Postmark, Resend, AWS SES, Slack) y los consumidores internos de la configuración `services.lastfm` (no inspeccionados en esta lectura aislada).

## 4. Qué problema resuelve / mejoras
- **Centralización y cacheo:** evita llamadas dispersas a `env()` en el código de dominio, permitiendo que `config:cache` funcione de forma segura y manteniendo tipado estricto (`declare(strict_types=1);`).
- **Deuda / puntos de mejora observables:** `services.lastfm.url` usa `http://` por defecto en lugar de `https://`, `services.lastfm.user` incluye un fallback hardcodeado (`'svigle'`), y no hay casteo explícito (p. ej. `(int)` o `(bool)`) en `top_songs` o `show_logs` cuando llegan como strings desde `.env`.
