# Facturas 250k — Laravel + FastAPI

Este repositorio resuelve el procesamiento y la firma de 250.000 facturas. Laravel reclama las facturas y las deja listas en una tabla de salida; FastAPI las firma contra un proveedor DIAN simulado. Todo corre en Docker.

El documento explica cómo levantarlo, cómo ejecutar el requerimiento 1, cómo funciona el outbox cuando Redis falla y cómo seguir la firma del requerimiento 2. Al final están los comandos para ver los resultados y el runbook de AWS.

Las cifras que aparecen abajo son las de la corrida real de este equipo. Los comandos permiten repetirlas.

---

## Lo que necesitas

- Docker Desktop con Docker Compose v2.
- PowerShell o una terminal bash.
- Puertos libres: 3307 (MySQL demo), 3308 (MySQL test), 6380 (Redis), 8080 (Laravel), 8000 (FastAPI), 8001 (mock DIAN).
- 8 GB de RAM y 5 GB de disco recomendados.

No hace falta instalar PHP, Python ni MySQL en la máquina. Todo se ejecuta en contenedores.

Comprueba Docker:

```powershell
docker --version
docker-compose --version
```

Si tu instalación solo tiene `docker compose`, usa esa forma. Aquí se escribe `docker-compose`.

Si no existe `docker-compose.yml` en la raíz, cópialo de la plantilla:

```powershell
Copy-Item app\Docker\docker-compose.root.yml docker-compose.yml -Force
Copy-Item app\Docker\dockerignore.root .dockerignore -Force
```

---

## Cómo funciona, en simple

La forma más fácil de entenderlo es imaginar una bodega con 250.000 facturas en el piso, todas marcadas `pending`.

Hay tres operarios (`invoices:dispatch`), una libreta de despacho (`dispatch_outbox`), un mensajero (`relay`), tres firmadores (`worker`), un supervisor (`reconciler`) y la DIAN (`fastapi` + `mock-dian`).

El requerimiento 1 es el trabajo de los operarios: reparten las facturas, las marcan `queued` y escriben una nota por factura en la libreta. No firman. La libreta está en MySQL, no en Redis.

El requerimiento 2 es el trabajo de los firmadores: el mensajero lleva las notas a Redis, los firmadores las toman, piden la firma a FastAPI y actualizan la factura. El supervisor cierra las notas y recupera lo que se atasque.

| En la bodega | En el sistema | Qué hace |
| --- | --- | --- |
| Bodega | `invoices` (MySQL) | Guarda las 250.000 facturas |
| Operarios | `invoices:dispatch` (3 terminales) | Reclaman lotes de 500 y escriben la libreta |
| Libreta | `dispatch_outbox` (MySQL) | Una nota por factura, `UNIQUE(invoice_id)` |
| Mensajero | `relay` | Publica las notas en Redis |
| Firmadores | `worker` (3 réplicas) | Consumen la cola y llaman a FastAPI |
| Supervisor | `reconciler` | Recupera atascos y cierra la libreta |
| Oficina de mensajería | Redis | Transporte rápido; si cae, la libreta conserva las notas |
| DIAN | `mock-dian` | Firma lento, falla, a veces responde mal |
| Microservicio | `fastapi` | Idempotencia, rate limit y circuit breaker |

Estados de una factura:

```text
pending → queued → processing → signed
```

Estados de la libreta:

```text
pending → published → done
```

El requerimiento 1 termina cuando las 250.000 están en `queued`, la libreta tiene 250.000 filas distintas y `invoices:verify --expect=250000` devuelve `ok:true`. La firma se mide después, con `--require-signed`.

---

## Arquitectura y organización

El proyecto tiene dos aplicaciones. Laravel orquesta el despacho, el outbox y la reconciliación; FastAPI firma contra el proveedor y aplica idempotencia, control de flujo y contingencia. MySQL es la fuente de verdad, Redis el transporte y `mock-dian` el proveedor simulado.

```mermaid
flowchart LR
    subgraph laravel["Laravel (PHP 8.2)"]
        D["invoices:dispatch"]
        R["invoices:relay-outbox"]
        W["worker queue:work x3"]
        C["invoices:reconcile"]
    end

    subgraph python["Python (FastAPI)"]
        F["POST /api/v1/sign-invoice"]
        CW["contingency-worker"]
    end

    M[("MySQL 8.0")]
    Q[("Redis 7")]
    P["mock-dian"]

    D -->|"reclama y escribe outbox"| M
    R -->|"lee outbox"| M
    R -->|"publica jobs"| Q
    Q -->|"consume"| W
    W -->|"firma por lotes"| F
    F -->|"llama al proveedor"| P
    F -->|"signature_requests"| M
    F -->|"contingencia"| M
    CW -->|"reprocesa"| M
    CW -->|"reintenta"| F
    C -->|"lee firmas y cierra outbox"| M
```

### Servicios Docker

| Servicio | Rol |
| --- | --- |
| `mysql` / `mysql-test` | MySQL 8.0. `invoices` para la demo; `estupendo-test` solo para pruebas. |
| `redis` | Cola `signing` de Laravel y stream `invoices:contingency`. |
| `setup` | One-shot: migra y siembra las 250.000 facturas. |
| `app` | `php artisan serve` y comandos de inspección. |
| `worker` | Tres `queue:work` que consumen los jobs de firma. |
| `relay` | Publica el outbox en Redis. |
| `reconciler` | Recupera `processing`, sincroniza firmas y cierra el outbox. |
| `fastapi` | API de firma: `POST /api/v1/sign-invoice`, `/health`, `/metrics`. |
| `mock-dian` | Proveedor simulado con latencia, 503, 429, corrupción y timeout. |
| `contingency-worker` | Reprocesa las facturas que agotaron reintentos. |

### Capas del backend Laravel

| Carpeta | Responsabilidad |
| --- | --- |
| `app/Domain/Invoices` | Entidad, value objects, enum de estados e interfaz del repositorio. No conoce Laravel ni MySQL. |
| `app/Application/Invoices` | Casos de uso, DTOs, puertos y excepciones. Orquesta sin depender de la infraestructura. |
| `app/Infrastructure/Invoices` | Adaptadores MySQL, cliente HTTP de FastAPI, jobs, consultas y siembra. |
| `app/Interfaces/Console/Commands` | Comandos CLI: dispatch, relay, reconcile, recover-stale, verify y seed. |
| `app/Providers/InvoiceServiceProvider.php` | Compone el módulo de facturas: une puertos con adaptadores y registra sus comandos. |
| `app/Providers/TestDatabaseGuardServiceProvider.php` | Compone y registra las herramientas de la base TEST. |

La dependencia apunta hacia dentro: `Interfaces` usa `Application`, `Application` usa `Domain`, e `Infrastructure` implementa los puertos de `Application`. `Domain` no depende de nadie.

### Microservicio FastAPI

| Módulo | Responsabilidad |
| --- | --- |
| `main.py` | App FastAPI, endpoints, middleware de correlación y manejadores de error. |
| `schemas.py` | Contrato Pydantic de entrada y salida. |
| `service.py` | Orquesta la firma idempotente y decide quién llama al proveedor. |
| `repository.py` | MySQL de `signature_requests` y `contingency_invoices`; no escribe `invoices`. |
| `provider_client.py` | Cliente HTTP, reintentos, backoff y clasificación de errores. |
| `rate_limiter.py` / `circuit_breaker.py` | Token bucket, semáforo y circuit breaker. |
| `contingency.py` / `contingency_worker.py` | Aviso Redis/JSONL y reproceso; la tabla MySQL la escribe `repository.py`. |
| `mock_provider.py` | Proveedor DIAN simulado. |

### Flujo técnico

1. `invoices:dispatch` reclama un lote con `SKIP LOCKED`, lo pasa a `queued` y escribe el outbox en la misma transacción.
2. `invoices:relay-outbox` publica un job por `batch_id` en Redis y marca el outbox `published`.
3. Cada `worker` consume un job, marca las facturas `processing` y las firma en sub-lotes de 100.
4. FastAPI reclama cada `invoice_id` en `signature_requests`, aplica rate limit y circuit breaker, y llama al proveedor con una `Idempotency-Key` estable.
5. Laravel actualiza `invoices` y el outbox; el reconciliador recupera `processing` y sincroniza las firmas.
6. Si se agotan los reintentos, el worker de contingencia reprocesa desde MySQL y Laravel reconcilia el estado final.

El detalle completo, el árbol de carpetas y la guía de dónde tocar cada cosa están en [`docs/ARQUITECTURA.md`](docs/ARQUITECTURA.md).

---

## Modelo de datos

El módulo usa cuatro tablas. `invoices` y `dispatch_outbox` son de Laravel; `signature_requests` y `contingency_invoices` son de FastAPI. La relación se hace por `invoice_id`.

```mermaid
erDiagram
    INVOICES ||--o| DISPATCH_OUTBOX : "nota de envío (invoice_id UNIQUE, FK)"
    INVOICES ||--o| SIGNATURE_REQUESTS : "firma (invoice_id PK lógica, sin FK)"
    INVOICES ||--o| CONTINGENCY_INVOICES : "contingencia (invoice_id UNIQUE lógica, sin FK)"

    INVOICES {
        bigint id PK
        varchar invoice_number UK
        varchar customer_tax_id
        decimal amount
        char currency
        datetime issued_at
        enum status
        tinyint dispatch_count
        char claim_token
        char batch_id
        datetime queued_at
        datetime processing_started_at
        datetime signed_at
        varchar last_error
        datetime created_at
        datetime updated_at
    }

    DISPATCH_OUTBOX {
        bigint id PK
        bigint invoice_id FK
        char batch_id
        enum status
        smallint attempts
        datetime available_at
        datetime published_at
        datetime created_at
        datetime updated_at
    }

    SIGNATURE_REQUESTS {
        bigint invoice_id PK
        char batch_id
        enum status
        smallint attempts
        char lock_token
        datetime locked_until
        varchar signature
        varchar provider_reference
        varchar last_error
        datetime signed_at
        datetime created_at
        datetime updated_at
    }

    CONTINGENCY_INVOICES {
        bigint id PK
        bigint invoice_id UK
        char batch_id
        json payload_json
        enum status
        smallint attempts
        datetime next_attempt_at
        varchar last_error
        datetime created_at
        datetime updated_at
    }
```

| Tabla | Dueño | Propósito | Clave |
| --- | --- | --- | --- |
| `invoices` | Laravel | Las 250.000 facturas y su estado | `id` PK; `invoice_number` UNIQUE |
| `dispatch_outbox` | Laravel | Intención durable de enviar cada factura | `id` PK; `invoice_id` UNIQUE + FK |
| `signature_requests` | FastAPI | Resultado único de la firma e idempotencia | `invoice_id` PK; sin FK |
| `contingency_invoices` | FastAPI | Respaldo para facturas que agotaron reintentos | `id` PK; `invoice_id` UNIQUE; sin FK |

`signature_requests` y `contingency_invoices` no tienen FK a `invoices` a propósito: FastAPI no escribe la tabla de Laravel y Laravel reconcilia por `invoice_id`. La unicidad de `invoice_id` y la clave primaria evitan duplicados.

### Estados de una factura

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> queued : invoices:dispatch
    queued --> processing : worker
    processing --> signed : FastAPI
    processing --> failed : error o contingencia
    processing --> queued : timeout / reconciler
    failed --> signed : reconciliación
    signed --> [*]
```

`dead_letter` existe en el enum como estado terminal reservado, pero ningún comando del alcance lo produce.

### Estados de la libreta

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> published : relay
    published --> done : factura firmada
    published --> pending : reconciliación
    pending --> failed : fallo de factura
    published --> failed : fallo de factura o intentos agotados
    pending --> done : reconciliación
    failed --> done : reconciliación
    done --> [*]
```

El agotamiento de intentos se aplica a las filas `published`; `markFailedForInvoices` puede marcar `pending` o `published` cuando la factura falla. `failed` no es terminal: si la factura se firma después, la reconciliación puede llevar el outbox a `done`. `pending` también puede pasar directamente a `done` si la firma se reconcilia antes de publicar.

---

## Levantar el proyecto

```powershell
docker-compose up --build -d
docker-compose ps
docker-compose logs setup
```

`setup` migra y siembra las 250.000 facturas. Debe terminar con:

```text
Inserted 250000 invoices (chunk=1000, seed=20261201).
```

Comprueba la bodega:

```powershell
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT status, COUNT(*) AS total FROM invoices GROUP BY status; SELECT COUNT(*) AS outbox FROM dispatch_outbox;"
```

Debe dar 250.000 `pending` y 0 en el outbox.

---

## Requerimiento 1: repartir las 250.000

### Preparar la medición

Para que la firma no se mezcle con el reparto, detén temporalmente a los firmadores:

```powershell
docker-compose stop worker relay reconciler
```

No se pierde nada: las facturas y la libreta están en MySQL. Después los vuelves a arrancar para firmar.

### Tres terminales

Abre tres terminales en la raíz del proyecto y ejecuta lo mismo en las tres, lo más cerca posible en el tiempo:

```powershell
docker-compose exec -T app php -d memory_limit=32M artisan invoices:dispatch --batch=500 --json
```

Cada proceso imprime una línea JSON al final. Las líneas `local.INFO` que aparecen antes son logs de Laravel; no son errores. La línea que importa empieza por `{` y tiene `worker_id`.

Los campos del JSON:

| Campo | Qué significa |
| --- | --- |
| `claimed` | Facturas reclamadas por ese proceso |
| `batches` | Lotes de 500 procesados |
| `queries` | Consultas SQL ejecutadas |
| `elapsed_ms` | Tiempo del proceso |
| `peak_memory_bytes` | Pico de memoria de PHP |
| `deadlock_retries` | Reintentos por deadlock |
| `final_pending` | Facturas pendientes al terminar |

La suma de los tres `claimed` debe ser 250.000.

### Verificar que no hay duplicados

```powershell
docker-compose exec -T app php artisan invoices:verify --expect=250000 --json
```

Debe devolver `ok:true` con:

- `total=250000`
- `sum_dispatch_count=250000`
- `max_dispatch_count=1`
- `outbox_total=250000`
- `outbox_distinct_invoices=250000`
- `outbox_duplicate_invoices=0`

Y las consultas directas:

```powershell
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT COUNT(*) AS total, SUM(dispatch_count) AS dispatches, MAX(dispatch_count) AS max_dispatch FROM invoices;"
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT COUNT(*) AS outbox, COUNT(DISTINCT invoice_id) AS distinct_outbox FROM dispatch_outbox;"
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT COUNT(*) AS duplicates FROM (SELECT invoice_id FROM dispatch_outbox GROUP BY invoice_id HAVING COUNT(*) > 1) d;"
```

Resultado esperado: 250.000, 250.000, 1, 250.000, 250.000 y 0.

### Deadlocks y huérfanos

El comando usa `SKIP LOCKED`, orden por `id`, transacciones cortas y un reintento acotado para deadlocks 40001/1213. Los tres JSON deben mostrar `deadlock_retries: 0`.

Si un worker muere y deja una factura en `processing`, se recupera por timeout:

```powershell
docker-compose exec -T app php artisan invoices:recover-stale --timeout=300
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT COUNT(*) AS processing FROM invoices WHERE status='processing';"
```

En la corrida real: 0 `processing` y 0 recuperadas.

### Consultas y memoria

Por cada lote de 500 se ejecutan tres consultas: leer 500, marcarlas y escribir 500 notas. Con 500 lotes son unas 1.500 consultas, no 250.000. La cifra exacta está en la suma de los `queries` de los tres JSON.

El comando se ejecuta con `php -d memory_limit=32M`. Solo mantiene el lote actual, no las 250.000 facturas. El pico se lee en `peak_memory_bytes`.

### Resultados reales de esta corrida

| Proceso | Reclamadas | Lotes | Consultas | Tiempo | Pico de RAM | Deadlocks |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 114.000 | 228 | 691 | 91,491 s | 27.262.976 B | 0 |
| 2 | 75.000 | 150 | 459 | 74,718 s | 27.262.976 B | 0 |
| 3 | 61.000 | 122 | 373 | 64,390 s | 27.262.976 B | 0 |
| **Total** | **250.000** | **500** | **1.523** | **91,491 s** | **26 MiB** | **0** |

Verificación: `ok:true`, `SUM(dispatch_count)=250000`, `MAX=1`, outbox 250.000/250.000, 0 duplicados, 0 `processing`, 0 recuperadas.

El resumen de los tres procesos está en `docs/evidencias/dispatch-summary.json`. Las líneas JSON originales no se archivaron como archivos separados; los comandos de esta sección permiten reproducirlas.

Con esto el requerimiento 1 queda cumplido: 3 procesos, 32 MB, cero duplicados, cero deadlocks, cero huérfanos y 1.523 consultas.

---

## La libreta (outbox) y Redis

La libreta está en MySQL. El operario escribe la nota en la misma transacción que marca la factura. O se guardan las dos cosas, o no se guarda ninguna. Así no hay facturas reclamadas sin intención de envío, ni envíos sin factura.

El mensajero (`relay`) lee las notas `pending` y las publica en Redis. Los firmadores (`worker`) consumen y llaman a FastAPI. Cuando la firma existe, la nota se marca `done`.

Si Redis se cae, el operario sigue escribiendo la libreta. El mensajero no puede publicar, pero las notas quedan `pending` en MySQL. Al volver Redis, el mensajero las publica y los firmadores firman. No se pierde ninguna.

Si un firmador muere, la factura queda `processing`. El supervisor (`reconciler`) o `invoices:recover-stale` la devuelve a `queued` tras el timeout.

Si FastAPI o el proveedor fallan, FastAPI reintenta con backoff y circuit breaker. Si agota los reintentos, la factura pasa a `contingency_invoices` y el worker de contingencia la reprocesa. Laravel reconcilia el estado final.

---

## Requerimiento 2: firmar las 250.000

### Arrancar la firma

Si detuviste el pipeline para el requerimiento 1:

```powershell
docker-compose start worker relay reconciler
```

El mensajero publica la libreta; los tres workers firman.

### Seguir el avance

```powershell
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT status, COUNT(*) AS total FROM invoices GROUP BY status;"
```

Mientras avanza verás algo así:

```text
queued      164500
processing    1600
signed       83900
```

El total siempre es 250.000. `signed` sube y `queued` baja.

### Cuánto tarda

La firma completa tarda entre 80 y 90 minutos en un equipo normal. El proveedor simulado tarda 300–800 ms por lote, falla el 25% con 503 y devuelve un 5% de JSON corrupto o timeout. No es instantáneo.

Para esperar de forma controlada:

```powershell
docker-compose exec -T app php artisan invoices:verify --expect=250000 --require-signed --wait=5400 --json
```

`--wait=5400` son 90 minutos. Si usas `--wait=1800`, son 30 minutos y probablemente venza antes. El `--wait` no acelera la firma: solo consulta cada dos segundos hasta que todas estén firmadas o venza el tiempo.

En la corrida real, `--wait=1800` venció con 83.900 firmadas y devolvió `ok:false`; la firma continuó. Al final, las 250.000 quedaron firmadas y `invoices:verify --require-signed` devolvió `ok:true`.

Cuando `signed` llegue a 250.000:

```powershell
docker-compose exec -T app php artisan invoices:verify --expect=250000 --require-signed --json
```

Debe devolver `ok:true`.

### Qué hace FastAPI

`POST /api/v1/sign-invoice` recibe un lote de hasta 100 facturas. El servicio:

- Reclama cada `invoice_id` con un lock; solo un proceso llama al proveedor.
- Reintenta con backoff y circuit breaker.
- Limita a 18 peticiones por segundo y 18 en paralelo para no superar el límite del proveedor.
- Guarda el resultado en `signature_requests`; si la misma factura llega cinco veces al mismo milisegundo, solo se firma una vez.
- Si agota los reintentos, pasa la factura a contingencia persistente.

El proveedor simulado (`mock-dian`):

- Tarda 300–800 ms de forma asíncrona.
- Falla con 503 el 25%.
- Responde 429 si supera 20 peticiones en un segundo.
- Devuelve JSON corrupto o timeout el 5%.
- Usa `Idempotency-Key`.

### Métricas reales

Mock DIAN (acumulado; es la fuente de verdad del proveedor):

- 3.789 peticiones al terminar las 250.000.
- 2.612 claves únicas.
- 893 respuestas 503 (≈23,6%).
- **0 respuestas 429**: el rate limit del servicio evitó la saturación.
- 93 JSON corruptos y 95 timeouts (≈5% combinado).
- 250.000 facturas firmadas.

Las dos pruebas de idempotencia añaden 4 peticiones, 2 claves únicas y 2 firmas sintéticas. Al final el mock queda en 3.793 peticiones, 2.614 claves, 894 respuestas 503, 94 corruptos y 250.002 firmadas.

FastAPI:

- Los contadores son por proceso: se reinician cuando el contenedor se reinicia (Caos 2). El mock no se reinició y conserva el acumulado de toda la corrida.
- En el snapshot de cierre de la firma: 340 llamadas al proveedor, 246 éxitos, 73 respuestas 503, 14 timeouts, 7 corruptos, 13.081 replays idempotentes, 13.206 conflictos de claim, 381 lotes y 24.102 facturas firmadas. El replay de QA posterior sumó 5 replays y 5 conflictos más, sin llamadas nuevas al proveedor ni firmas nuevas; el estado posterior está en `docs/evidencias/fastapi-metrics-current.json`.
- Circuit breaker en `closed`, sin fallos consecutivos acumulados.
- Las 100 contingencias de la corrida quedaron en `contingency_invoices` con estado `done`; el worker las reprocesó.

### Contingencia

Si el proveedor agota los reintentos, la factura se guarda en `contingency_invoices` y el worker de contingencia la reprocesa.

```powershell
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT status, COUNT(*) AS total FROM contingency_invoices GROUP BY status;"
docker-compose logs --tail=100 contingency-worker
```

En la corrida real: 100 filas, todas `done`; 0 pendientes. La salida está en `docs/evidencias/contingency.txt`.

### Probar la idempotencia

La prueba usa un `invoice_id` que no exista en `invoices`. En la corrida real se usó `999000002` y cinco peticiones concurrentes con una barrera para que salieran a la vez.

```powershell
@'
import concurrent.futures, json, threading, urllib.request

body = json.dumps({
    "batch_id": "7c9e6679-7425-40de-944b-e07fc1f90ae7",
    "invoices": [{
        "invoice_id": 999000002,
        "invoice_number": "IDEM-0002",
        "customer_tax_id": "NIT-999",
        "amount": "100.00",
        "currency": "COP",
        "issued_at": "2026-12-01T00:00:00Z",
    }],
}).encode()
barrier = threading.Barrier(5)

def send(_):
    barrier.wait()
    req = urllib.request.Request(
        "http://localhost:8000/api/v1/sign-invoice",
        data=body,
        headers={"Content-Type": "application/json"},
        method="POST",
    )
    with urllib.request.urlopen(req, timeout=120) as response:
        return response.status, json.loads(response.read())

with concurrent.futures.ThreadPoolExecutor(max_workers=5) as pool:
    print(list(pool.map(send, range(5))))
'@ | docker-compose exec -T fastapi python -
```

Resultado real:

- 5 respuestas `200`.
- Las 5 devolvieron la misma firma y el mismo `provider_reference`.
- `signature_requests` quedó con **una sola fila** para `999000002`, `attempts=2`.
- El mock sumó **1 clave única** y **1 firma**, aunque recibió 2 peticiones (un 503 y un reintento).
- Cuatro respuestas trajeron `provider_calls: 0` (replay) y una trajo `provider_calls: 2` (la que ganó el claim y firmó).

La fila única está en `docs/evidencias/idem-row.txt`; las respuestas y las métricas antes/después están en `idem-results.json`, `idem-mock-before.json` e `idem-mock-after.json`.

La fila sintética no está en `invoices`. Por eso `signature_signed` puede ser mayor que `signature_signed_for_invoices`; la verificación final une contra `invoices` y sigue dando `ok:true` con 250.000.

---

## Cómo ver los resultados finales

Facturas:

```powershell
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT status, COUNT(*) AS total FROM invoices GROUP BY status;"
```

Firmas:

```powershell
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT COUNT(*) AS total, SUM(status='signed') AS signed, SUM(status='contingency') AS contingency FROM signature_requests;"
```

Libreta:

```powershell
docker-compose exec -T mysql mysql -uinvoices -pinvoices invoices -e "SELECT status, COUNT(*) AS total FROM dispatch_outbox GROUP BY status;"
```

Verificación integral:

```powershell
docker-compose exec -T app php artisan invoices:verify --expect=250000 --require-signed --json
```

Resultado final de la corrida:

```json
{"ok":true,"total":250000,"by_status":{"signed":250000},"sum_dispatch_count":250000,"max_dispatch_count":1,"duplicate_invoice_numbers":0,"outbox_total":250000,"outbox_distinct_invoices":250000,"outbox_duplicate_invoices":0,"signature_signed":250000,"signature_distinct_invoices":250000,"signature_signed_for_invoices":250000,"signature_distinct_for_invoices":250000,"contingency_pending":0,"stale_processing":0}
```

Ese JSON es el cierre de la firma, antes de las pruebas de idempotencia. Después de las dos pruebas sintéticas, `signature_signed` sube a 250.002, pero `signature_signed_for_invoices` sigue en 250.000 y `ok` sigue en `true`. La evidencia está en `docs/evidencias/verify-final.json` (cierre) y `verify-current.json` (estado actual).

Las salidas de texto de las pruebas están en `docs/evidencias/`.

---

## Pruebas automáticas

La base de pruebas es `estupendo-test`, en el servicio `mysql-test`. La demo `invoices` no se toca.

```powershell
docker-compose up -d mysql-test
docker-compose exec -T app php bin/test-db.php test:db:check
docker-compose exec -T app php bin/test-db.php test:db:verify
docker-compose exec -T app php bin/test-db.php test:db:migrate
docker-compose exec -T app php bin/test-db.php test:db:seed
docker-compose exec -T app php bin/test-db.php test:db:test
```

La suite Laravel pasó con 85 tests y 305 aserciones; la salida está en `docs/evidencias/laravel-unit-feature-current.txt`. La integración MySQL:

```powershell
docker-compose exec -T -e RUN_MYSQL_INTEGRATION=1 app vendor/bin/phpunit -c tests/phpunit.integration.xml
```

Pasó con 4 tests y 29 aserciones; la salida está en `docs/evidencias/laravel-integration-current.txt`.

Pruebas Python:

```powershell
docker-compose run --rm --no-deps fastapi python -m compileall -q app tests
docker-compose run --rm --no-deps fastapi pytest -q
```

El servicio `fastapi` no monta `app/Python`; usa la imagen construida. Si cambiaste pruebas o código Python después de `docker-compose up --build`, ejecuta `docker-compose build fastapi` antes de la suite.

En la corrida real, con la imagen reconstruida: `compileall` sin errores y **51 pruebas pasaron, 3 se omitieron** (las de integración opcional que requieren `RUN_INTEGRATION=1`). La salida está en `docs/evidencias/python-tests.txt`.

---

## Caos y AWS

### Redis caído 15 segundos

Con el pipeline en curso:

```powershell
docker-compose stop redis
Start-Sleep -Seconds 15
docker-compose start redis
```

En la corrida real el relay registró `redis_unavailable` con `getaddrinfo for redis failed`. El outbox absorbió las notas. Antes había 223.800 firmadas y después 224.800; no se perdió ninguna. Al volver Redis, el relay publicó las notas y la firma continuó. La evidencia está en `docs/evidencias/caos-redis.log` y `caos-redis.txt`.

### FastAPI eliminado

```powershell
docker kill (docker-compose ps -q fastapi)
Start-Sleep -Seconds 10
docker-compose start fastapi
```

FastAPI se reinició. Los workers reintentaron y las facturas en vuelo quedaron en `processing`; el reconciliador recuperó **9.301 facturas a las 02:23:21**, después del reinicio, y el estado final quedó con 0 `processing`. Las recuperaciones de 400 a las 01:29 son anteriores y no pertenecen a este caos. Las firmas persistidas no se duplicaron porque `signature_requests.invoice_id` es clave primaria y la escritura por lote es atómica. La evidencia está en `docs/evidencias/caos-fastapi.log`, `caos-fastapi-reconciler.log` y `caos-fastapi.txt`.

### Runbook de emergencia Nivel 3 en AWS

Escenario: ECS Fargate, RDS MySQL, ElastiCache Redis y SQS a 800 facturas por segundo. A las 3:00 a. m., RDS al 95% de CPU y 40.000 facturas en la DLQ.

**Primeros 5 minutos:**

1. Declarar el incidente y congelar despliegues. No se migra ni se reinicia RDS. No se purga la DLQ.
2. Pausar el redrive de la DLQ y bajar la concurrencia de firma al 10%. La ingesta sigue aceptando facturas; no se pierde ninguna.
3. Verificar retención y visibilidad de SQS/DLQ; confirmar que ningún mensaje quede en vuelo sin volver.
4. Revisar CloudWatch y Performance Insights: CPU, `DatabaseConnections`, `WriteLatency`, `Innodb_row_lock_waits`, `Threads_running`. Si hay un DDL o una transacción larga, identificarla y, con aprobación, terminarla.
5. Reducir tareas ECS y pools de FastAPI; habilitar RDS Proxy si existe; escalar RDS una clase si la CPU es de cómputo, no de locks.
6. Comunicar estado, impacto y próxima actualización. La DLQ se conserva intacta.

**Diagnóstico: locks de índice o saturación de conexiones**

| Señal | Locks | Conexiones |
| --- | --- | --- |
| CPU RDS | Alta con `Threads_running` y waits `lock`/`io` | Alta con `DatabaseConnections` cerca del máximo |
| `Innodb_row_lock_waits` | Suben; hay transacciones esperando | No necesariamente |
| `Aborted_connects` | No | Suben; timeouts de pool |
| Performance Insights | Top SQL con locks, DDL o índice faltante | Espera de conexión o CPU |
| FastAPI | Pool libre, espera por lock | Pool agotado, 5xx o timeouts |

Consultas de solo lectura:

```sql
SHOW ENGINE INNODB STATUS;
SHOW PROCESSLIST;
SELECT * FROM information_schema.innodb_trx ORDER BY trx_started;
SELECT * FROM performance_schema.data_lock_waits;
SELECT * FROM performance_schema.metadata_locks WHERE lock_status = 'PENDING';
EXPLAIN SELECT ...;
SHOW INDEX FROM invoices;
```

Si dominan los locks: terminar la transacción o el DDL bloqueante con aprobación y crear el índice con `ALGORITHM=INPLACE, LOCK=NONE`. Si dominan las conexiones: reducir tareas y concurrencia, corregir pools, usar RDS Proxy y aumentar `max_connections` solo si la memoria lo permite.

**Reinyectar 40.000 facturas de la DLQ**

1. Validar el esquema y deduplicar por `invoice_id` contra la tabla de idempotencia. Objetivo: 40.000 únicos.
2. Aislar el replay en una cola y un consumidor separados del tráfico vivo; lote pequeño (10) y concurrencia baja (2).
3. Arrancar al 5–10% de la capacidad (50–80 facturas/s) y subir por escalones solo si RDS está por debajo del 70% de CPU, el p95 es estable y el error es menor al 1%.
4. Backoff con jitter; devolver a la DLQ los que fallen; no bloquear por un mensaje veneno.
5. Monitorear RDS, cola, errores, circuit breaker y DLQ; pausar automáticamente al cruzar el umbral.
6. Reconciliar: `40.000 = firmadas + fallidas + pendientes`; verificar que no haya doble firma.
7. Cerrar con postmortem: causa raíz, índice o consulta corregida, capacidad y alarmas.

Comando nativo de SQS (referencia, no ejecutado en AWS):

```bash
aws sqs start-message-move-task \
  --source-arn "$DLQ_ARN" \
  --destination-arn "$REPLAY_QUEUE_ARN" \
  --max-number-of-messages-per-second 50
```

`$REPLAY_QUEUE_ARN` es una cola dedicada con su propio consumidor; no es la cola principal. El replay no compite con el tráfico vivo. No se debe purgar la DLQ, reinyectar las 40.000 de golpe, reiniciar RDS sin diagnóstico, aumentar workers sin medir RDS ni desactivar la idempotencia.

---

## Problemas comunes

| Síntoma | Causa | Solución |
| --- | --- | --- |
| `no configuration file provided` | No estás en la raíz o falta `docker-compose.yml` | `cd` a la raíz; copia la plantilla |
| `no such service: mysql-test` | Compose de la raíz desactualizado | Copia la plantilla y `docker-compose config --services` |
| `setup` falla | MySQL no está healthy o la migración se bloqueó | `docker-compose logs setup` |
| `--require-signed` se queda mucho | Está esperando la firma; `--wait` es un temporizador | Cancela con Ctrl+C; revisa `signed` |
| La firma va lenta | El proveedor simulado tarda 300–800 ms y falla | Es normal; 250k tarda 80–90 min |
| Outbox `pending` alto | El relay está parado o Redis falla | `docker-compose ps relay`; revisa logs; `restart relay` |
| `processing` alto y no baja | Workers o FastAPI caídos | Revisa logs de `worker` y `fastapi` |
| `Allowed memory size exhausted` | Lote demasiado grande | Usa `--batch=250`; no subas el límite |

Logs:

```powershell
docker-compose logs --tail=100 app worker relay reconciler fastapi mock-dian contingency-worker
```

---

## Glosario

- **Dispatch**: reclamar facturas y escribir el outbox. No firma.
- **Outbox**: tabla MySQL con la intención durable de enviar cada factura.
- **Relay**: publica el outbox en Redis.
- **Worker**: consume la cola y llama a FastAPI.
- **Reconciler**: recupera `processing`, sincroniza firmas y cierra el outbox.
- **Idempotencia**: la misma factura no se firma dos veces.
- **Circuit breaker**: deja de llamar al proveedor si falla demasiado.
- **Contingencia**: cola, tabla y JSONL para facturas que agotaron reintentos.
- **Deadlock**: dos transacciones se bloquean; se evita con `SKIP LOCKED` y orden.
- **Huérfano**: factura en `processing` cuyo worker murió; se recupera por timeout.

---

## Limitaciones

- MySQL 8.0 es obligatorio por `SKIP LOCKED`; MariaDB 10.4 no sirve.
- El techo de 32 MB se cumple si el comando termina sin error; el pico real está en el JSON.
- La firma completa tarda 80–90 minutos por la simulación del proveedor.
- `--wait=1800` solo espera 30 minutos; para la firma completa usa `--wait=5400` o consulta periódicamente.
- La base `estupendo-test` es para pruebas automáticas; la demo `invoices` es para las 250k.
- Las líneas JSON originales de los tres dispatch se resumieron en `docs/evidencias/dispatch-summary.json`; no se archivaron como archivos separados.
- El informe de `docs/ENTREGA/README.md` describe el diseño; la guía reproducible y los resultados finales son este README y `docs/evidencias/`.
- Las capturas PNG son opcionales y no se incluyen; las salidas de texto están en `docs/evidencias/`.
- El entorno es local y desechable; no hay secretos reales ni datos de producción.
