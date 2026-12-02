# Microservicio de firma (FastAPI) — 250k facturas

Implementa el contrato `docs/contratos/prueba-tecnica-contratos.md` (sección 4):
firma idempotente por lotes contra un proveedor simulado, control de flujo,
circuit breaker y contingencia con worker separado.

> **Estado de ejecución:** el agente no puede ejecutar Python, pytest, Docker ni
> compose (política de shell denegada). Este código **no ha sido ejecutado** por
> el agente. El usuario debe ejecutar los tests y el stack y aportar los logs
> reales. No se declaran resultados de pruebas.

## Estructura

```
app/Python/
  requirements.txt
  pytest.ini
  app/
    config.py             # Settings y MockSettings desde variables de entorno
    logging_utils.py      # logs JSON sin datos sensibles
    metrics.py            # contadores en memoria
    schemas.py            # modelos Pydantic del contrato
    db.py                 # pool aiomysql, transacciones y errores saneados
    repository.py         # claims, resultados, contingencia (SQL)
    rate_limiter.py       # token bucket 18/s + semáforo 18
    circuit_breaker.py    # 10 fallos → abierto 30 s; half-open con sonda
    provider_client.py    # HTTP al mock + 5 reintentos + backoff con jitter
    contingency.py        # Redis Stream best-effort + /data/contingency.jsonl
    service.py            # orquestación idempotente por lote
    main.py               # FastAPI: /api/v1/sign-invoice, /health, /metrics
    mock_provider.py      # proveedor simulado (300-800 ms, 25 % 503, 429, 5 % corrupto/timeout)
    contingency_worker.py # worker Redis Stream + polling MySQL
  tests/
    conftest.py
    fakes.py
    test_api_validation.py
    test_idempotency.py
    test_flow_control.py
    test_contingency.py
    test_lease_persistence.py
    test_circuit_probe.py
    test_mock_provider.py
    test_worker.py
    test_health_metrics.py
    test_integration_optional.py
```

## Contrato HTTP

`POST /api/v1/sign-invoice`

- Cuerpo: `batch_id` (UUID) + `invoices` (1..100). Campos exactos:
  `invoice_id`, `invoice_number`, `customer_tax_id`, `amount` (string
  `^\d{1,13}\.\d{2}$`), `currency` (`^[A-Z]{3}$`), `issued_at` (ISO-8601).
- `200`: `{batch_id, results[], provider_calls, circuit_state}`.
- `202`: `{batch_id, status:"pending", results[], pending_invoice_ids[],
  provider_calls, circuit_state, retry_after_ms}` cuando hay facturas aún en
  proceso por otra petición (el cliente reintenta).
- `400`: JSON mal formado. `422`: validación (campos, duplicados, >100).
- `429` + `Retry-After`: admisión o puerta del proveedor saturada.
- `503` + `Retry-After`: circuit breaker abierto o base de datos no disponible.

`GET /health`: estado de MySQL, Redis (opcional) y circuito.
`GET /metrics`: contadores reales (`provider_calls_total`, `signed_total`,
`contingency_total`, `provider_timeout_total`, `provider_corrupt_total`,
`provider_http_503_total`, `provider_http_429_total`, `response_*_total`, …) y
estado del circuito.

`POST /mock-dian/sign` (proveedor): `Idempotency-Key` obligatorio. Latencia
`asyncio.sleep(uniform(0.3, 0.8))`; 25 % 503; 429 si >20 peticiones en 1 s;
2,5 % JSON corrupto (200 inválido) + 2,5 % timeout (`sleep 5 s`). Caché por
clave solo de respuestas correctas: un fallo nunca se cachea para que un
reintento pueda tener éxito.

## Decisiones de idempotencia y contingencia

1. **Claim atómico por `invoice_id`** en `signature_requests`:
   `INSERT IGNORE` y, si la fila existe, `UPDATE` condicional con
   `lock_token`/`locked_until` (15 s). Solo el ganador llama al proveedor.
   Estados reclamables: `processing` con lock libre/vencido y `contingency`
   (resultado no definitivo, el worker lo reintenta). `signed` y `failed` son
   terminales y se devuelve el resultado almacenado.
   **Decisión aprobada (B2-05):** `contingency` es reclamable precisamente para
   que el worker pueda reintentar la firma; sin ello el worker recibiría siempre
   el resultado `contingency` cacheado y nunca podría completar. `signed` y
   `failed` permanecen terminales.
2. **Perdedores**: esperan hasta 10 s con poll de 100 ms (`read_results` en
   lote); si no hay resultado terminal, `202`. La espera se cuenta desde el
   inicio de la petición para acotar la latencia total.
3. **Lease renewal**: el lock es de 15 s; antes de un reintento se renueva si
   han pasado 8 s desde la última renovación (una llamada dura como máximo 2 s).
   Así el lease nunca vence durante una llamada normal.
4. **Clave de proveedor**: `sha256` de los `invoice_id` ordenados. El mismo
   conjunto de facturas produce la misma clave → el proveedor devuelve la
   respuesta cacheada si el proceso muere tras firmar y antes de escribir.
   **Persistencia atómica por lote:** `mark_signed_batch()` actualiza todas las
   filas en una única transacción. Si algún `UPDATE ... WHERE lock_token` afecta
   0 filas, lanza `RepositoryLeaseLostError` y revierte el lote completo: nunca
   quedan firmas parciales que cambiarían el subconjunto y, con él, la clave del
   proveedor. El servicio solo rellena `results` cuando la transacción confirma;
   si falla, libera los claims y responde `202`.
5. **Firma por lote**: una llamada al proveedor por sub-lote reclamado (≤100
   facturas), aprobado por el arquitecto. Es la única forma de que 250k
   facturas quepan en el objetivo de tiempo: ~2.500 llamadas a 18 req/s frente
   a ~250.000 si se firmara una por una.
6. **Circuito**: 10 fallos consecutivos (503, timeout, corrupto, transporte) →
   abierto 30 s; half-open con una sonda; éxito cierra, fallo reabre. Un 429 del
   proveedor no cuenta como fallo.
7. **Contingencia**: al agotar los 5 intentos, transacción con
   `INSERT ... ON DUPLICATE KEY UPDATE` en `contingency_invoices` +
   `signature_requests.status='contingency'`; después `XADD
   invoices:contingency` (si Redis responde) y append a
   `/data/contingency.jsonl`. Redis y el JSONL son best-effort: si fallan, el
   estado queda en MySQL y el worker lo recupera por polling.
8. **Worker**: el stream de Redis es solo una señal de baja latencia. La fuente
   de verdad es MySQL; cada ciclo reclama pendientes con
   `FOR UPDATE SKIP LOCKED`, reintenta vía FastAPI con backoff exponencial
   (5 s × 2^n, tope 300 s) y, tras 10 intentos, marca `failed`. Nunca escribe
   `invoices`: Laravel reconcilia. Si el procesamiento de una fila lanza una
   excepción, `poll_once` la devuelve a `pending` con backoff mínimo; si también
   falla el repositorio, el reset periódico de `run`
   (`WORKER_RECOVERY_INTERVAL_SECONDS`) la recupera.

**Alcance de la garantía de firma única.** La firma *persistida* es única por
factura en `signature_requests`, pero no es una garantía global de
"exactamente una vez" en el proveedor. El proveedor puede recibir una segunda
presentación de la misma factura cuando: (a) la primera llamada agota el
timeout y la factura pasa a contingencia (el proveedor pudo completar la firma
tras el timeout y el worker la reintenta), o (b) el subconjunto reclamado
cambia (una factura ya firmada por otro proceso queda fuera y la clave del
nuevo lote es distinta). La `Idempotency-Key` evita duplicados cuando el
conjunto es el mismo; no protege ante composiciones distintas. El mock es
determinista en los tests (RNG con semilla y probabilidades forzadas) y solo
cachea respuestas correctas.

## Variables de entorno principales

| Variable | Default | Uso |
| --- | --- | --- |
| `DB_HOST` / `DB_PORT` / `DB_USER` / `DB_PASSWORD` / `DB_NAME` | `mysql` / `3306` / `invoices` / `invoices` / `invoices` | MySQL |
| `REDIS_URL` | `redis://redis:6379/0` | Stream de contingencia |
| `MOCK_PROVIDER_URL` | `http://mock-dian:8000` | Proveedor |
| `FASTAPI_URL` | `http://fastapi:8000` | Worker |
| `CONTINGENCY_JSONL_PATH` | `/data/contingency.jsonl` | Evidencia |
| `PROVIDER_MAX_ATTEMPTS` | `5` | Reintentos |
| `PROVIDER_BACKOFF_BASE_SECONDS` | `0.2` | Backoff |
| `SIGNATURE_LOCK_SECONDS` | `15` | Lease |
| `LOSER_WAIT_SECONDS` | `10` | Espera de perdedores |
| `CIRCUIT_FAILURE_THRESHOLD` / `CIRCUIT_OPEN_SECONDS` | `10` / `30` | Circuito |
| `MOCK_LATENCY_MIN_SECONDS` / `MAX` | `0.3` / `0.8` | Mock |
| `MOCK_FAILURE_503_PROBABILITY` | `0.25` | Mock |
| `MOCK_CORRUPT_PROBABILITY` / `MOCK_TIMEOUT_PROBABILITY` | `0.025` / `0.025` | Mock |
| `WORKER_MAX_ATTEMPTS` / `WORKER_RETRY_BASE_SECONDS` | `10` / `5` | Worker |
| `WORKER_RECOVERY_INTERVAL_SECONDS` | `60` | Reset periódico de `processing` atascados |
| `WORKER_HEARTBEAT_PATH` | `/tmp/contingency-worker.heartbeat` | Healthcheck |

`cryptography` está en `requirements.txt` porque PyMySQL/aiomysql lo necesita
para autenticar contra MySQL 8.0 con `caching_sha2_password` (plugin por
defecto). Sin él, la conexión falla en runtime.

## Tests

Comprobación de sintaxis sin conexiones (útil antes de pytest):

```bash
docker-compose run --rm --no-deps fastapi python -m compileall -q app tests
```

Unitarios (sin MySQL ni Redis; dobles en `tests/fakes.py`):

```bash
docker-compose run --rm --no-deps fastapi pytest -q
```

Integración opcional (con el stack arriba; usa MySQL/Redis reales):

```bash
docker-compose run --rm -e RUN_INTEGRATION=1 fastapi pytest -q tests/test_integration_optional.py
```

Los tests de integración usan IDs sintéticos derivados de `uuid4` y limpian en
`finally` sus propias filas de `signature_requests` y `contingency_invoices`
(solo esos IDs, con parámetros); nunca tocan `invoices`. El stream de Redis de
prueba se elimina al final y además tiene TTL de 60 s.

Los tests de idempotencia cubren además la atomicidad del lote: un fallo de la
transacción no deja firmas parciales y el reintento, con el mismo conjunto,
reutiliza la misma `Idempotency-Key` (una sola firma externa en ese escenario).
No es una garantía global de "exactamente una vez": ver "Alcance de la garantía
de firma única".

**No ejecutados por el agente.** El usuario debe aportar la salida real.

## Limitaciones conocidas

- Una única instancia de FastAPI: la liberación de locks vencidos al arrancar no
  usa coordinación distribuida (fuera de alcance del contrato).
- El `UPDATE` final está guardado por `lock_token`; si el lease se pierde tras
  una firma correcta, el nuevo titular obtiene la respuesta cacheada del
  proveedor por la misma `Idempotency-Key` solo si el conjunto reclamado no
  cambió. Si cambia, la clave cambia y el proveedor puede recibir una nueva
  presentación (ver "Alcance de la garantía de firma única").
- El worker marca `done` la contingencia; el `pending` de una factura que se
  firmó por un reintento directo de FastAPI queda para que el worker lo cierre.
- El contador `signed_invoices` del mock cuenta facturas firmadas por llamada,
  no llamadas.
- Las métricas del worker viven en su proceso y no se exponen por HTTP; se
  registran en logs JSON.
