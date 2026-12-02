# Evidencias de la prueba técnica

Esta carpeta contiene salidas reales de la corrida. Los archivos se generaron con los comandos del `README.md` raíz; no se editaron para que cuadraran.

## Archivos actuales

| Archivo | Contenido |
| --- | --- |
| `laravel-unit-feature-current.txt` | Suite Laravel vigente: 85 tests, 305 aserciones, 0 fallos |
| `laravel-integration-current.txt` | Integración MySQL vigente: 4 tests, 29 aserciones, 0 fallos |
| `python-tests.txt` | Suite Python vigente: 51 passed, 3 skipped |
| `python-compileall.txt` | `compileall` sin errores (sin salida por `-q`) |
| `verify-final.json` | Verificación al cerrar la firma: 250.000 firmadas, `ok:true` |
| `verify-current.json` | Verificación actual: 250.002 firmas totales (2 sintéticas), 250.000 unidas a `invoices`, `ok:true` |
| `mock-metrics-final.json` | Métricas del mock al terminar las 250.000 |
| `fastapi-metrics-final.json` | Contadores del proceso de FastAPI (snapshot de cierre) |
| `fastapi-metrics-current.json` | Estado posterior al replay de QA: 13.086 replays, 13.211 conflictos |
| `idem-mock-before.json` | Métricas del mock antes de la prueba 5x |
| `idem-results.json` | Cinco respuestas concurrentes: misma firma, `provider_calls` 0/0/0/0/2 |
| `idem-row.txt` | SQL de la fila única de `999000002`: 1 fila, `attempts=2` |
| `idem-mock-after.json` | Métricas después: `unique_keys` +1, `signed_invoices` +1 |
| `contingency.txt` | `contingency_invoices`: 100 filas, todas `done` |
| `dispatch-summary.json` | Resumen de los tres dispatch (las líneas JSON originales no se archivaron) |
| `caos-redis.log` | Línea real `redis_unavailable` del relay |
| `caos-redis.txt` | Conteos antes/después del caos Redis y resultado sin pérdidas |
| `caos-fastapi.log` | Arranque de FastAPI después del kill (02:18:05) |
| `caos-fastapi-reconciler.log` | Recuperaciones del reconciliador: 400 y 400 (previas) y 9.301 (posterior al kill) |
| `caos-fastapi.txt` | Resumen del caos FastAPI y estado final |

## Archivos históricos

- `laravel-unit-feature.txt` es una captura anterior con un fallo en `DispatchPendingInvoicesTest`. Ese fallo ya está corregido; la corrida vigente es `laravel-unit-feature-current.txt`.
- `laravel-integration.txt` solo conserva el encabezado de una ejecución anterior; la corrida vigente es `laravel-integration-current.txt`.

## Capturas opcionales

| Archivo | Contenido |
| --- | --- |
| `01-docker-ps.png` | Contenedores corriendo |
| `02-docker-stats.png` | RAM de los contenedores |
| `03-dispatch-terminales.png` | Tres terminales con el dispatch |
| `04-verify-sql.png` | Resultado SQL final |
| `05-mock-metrics.png` | Métricas del proveedor |
| `06-caos-redis.png` | Evidencia del caos Redis |
| `07-caos-fastapi.png` | Evidencia del caos FastAPI |
| `08-final-signed.png` | 250k firmadas |

## Reglas

- No incluir credenciales reales, tokens, datos personales ni secretos. Las credenciales de la demo son locales.
- No editar una salida para que “cuadre”. Si un número no coincide, se investiga y se reporta.
- Si una prueba no se ejecutó, se indica expresamente; no se sustituye por una estimación.
- Las capturas deben mostrar el contexto suficiente (fecha, terminal, nombre del contenedor) para ser verificables.
