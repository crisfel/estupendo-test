# Prueba técnica — Procesamiento masivo y firma de 250.000 facturas

> **Candidato:** (completar por el autor)
> **Repositorio:** (enlace o .zip a completar por el autor)
> **Fecha de entrega:** 2026-12-02
>
> **Estado de evidencia:** las salidas reales y la guía reproducible están en el `README.md` raíz y en `docs/evidencias/`. Este documento conserva el diseño y las decisiones; los bloques `[EVIDENCIA: ver README raíz y docs/evidencias/]` apuntan a la evidencia real y no sustituyen al README raíz.

---

## 1. Resumen ejecutivo

El sistema procesa 250.000 facturas en estado `pending` desde Laravel, con un techo estricto de **32 MB** por proceso, tres procesos concurrentes sobre el mismo lote, cero duplicados, cero deadlocks y recuperación de registros `processing` atorados. La firma se delega a un microservicio FastAPI que convive con un proveedor DIAN simulado, hostil y asíncrono. Todo el ecosistema se levanta con Docker Compose y resiste dos pruebas de caos: Redis detenido 15 segundos y FastAPI eliminado con `docker kill`.

Decisiones centrales:

- **Outbox transaccional en MySQL** como fuente de verdad del despacho. El comando `invoices:dispatch` no depende de Redis: escribe la intención durable en `dispatch_outbox`. El relay publica a Redis; si Redis cae, el outbox absorbe y reconcilia al volver.
- **`SELECT ... FOR UPDATE SKIP LOCKED`** con lotes y transacciones cortas para repartir 250.000 filas entre tres procesos sin duplicados ni esperas mutuas.
- **Procesamiento por lotes, sin hidratar Eloquent**: ~3 consultas SQL por lote de 500, no 250.000 `UPDATE`.
- **Idempotencia en dos niveles**: unicidad de `invoice_id` en Laravel y en FastAPI, más `Idempotency-Key` hacia el proveedor. Un reintento no produce una segunda firma persistida; el proveedor puede recibir un reintento del mismo lote con la misma clave.
- **Contingencia durable** en Redis Stream + tabla MySQL + JSONL en volumen; un worker separado reprocesa automáticamente aunque Redis o FastAPI caigan.
- **DDD/SOLID pragmático**: dominio pequeño con invariantes y puertos; infraestructura MySQL/Redis/HTTP como adaptadores; sin capas ni patrones decorativos que perjudiquen el rendimiento o la memoria.

---

## 2. Arquitectura

### 2.1 Componentes

```mermaid
flowchart LR
    CLI[3 x invoices:dispatch] -->|claim + outbox| DB[(MySQL 8.0)]
    RELAY[invoices:relay-outbox] -->|lee outbox| DB
    RELAY -->|jobs| REDIS[(Redis 7)]
    WORKER[queue:work signing] -->|consume jobs| REDIS
    WORKER -->|POST /api/v1/sign-invoice| API[FastAPI]
    API -->|idempotencia| DB
    API -->|HTTP hostil| MOCK[mock-dian]
    API -->|fallos agotados| CONT[contingency_invoices + Stream + JSONL]
    CONTW[contingency-worker] -->|reintenta| API
    REC[invoices:reconcile] -->|lee signature_requests| DB
    REC -->|actualiza invoices/outbox| DB
```

- **Laravel**: despacho, outbox, queue workers, reconciliación y verificación.
- **FastAPI**: firma, idempotencia, control de flujo, circuit breaker y contingencia.
- **MySQL 8.0**: facturas, outbox, solicitudes de firma y contingencia. Es la fuente de verdad.
- **Redis 7**: cola de trabajos y stream de contingencia. Es infraestructura transitoria; su caída no pierde facturas.
- **mock-dian**: proveedor externo simulado, separado del servicio de firma.

### 2.2 Flujo de una factura

1. `invoices:dispatch` reclama un lote `pending` con `SKIP LOCKED`, lo pasa a `queued`, incrementa `dispatch_count` e inserta una fila única en `dispatch_outbox`, todo en una transacción.
2. `invoices:relay-outbox` agrupa el outbox por `batch_id` y publica un job en Redis.
3. `SignInvoiceBatchJob` marca las facturas `processing` y llama a FastAPI en sub-lotes de 100.
4. FastAPI reclama cada `invoice_id` en `signature_requests` con un lock; solo el ganador llama al proveedor. Los duplicados concurrentes esperan y reciben el resultado original.
5. El proveedor responde o falla; FastAPI reintenta con backoff y circuit breaker. Si agota, escribe la contingencia.
6. Laravel actualiza `invoices` a `signed` o `failed`; el reconciliador corrige cualquier firma que haya quedado en `signature_requests` y marca el outbox `done`.
7. Si un worker muere, `invoices:reconcile` recupera `processing` obsoletos por timeout; el outbox re-publica lo que no esté firmado.

### 2.3 DDD y SOLID aplicados

El módulo vive en `app/` y respeta la separación por capas:

- **Dominio** (`app/Domain/Invoices`): `InvoiceStatus` con transiciones válidas, agregado `Invoice`, value objects (`InvoiceId`, `BatchSize`, `ClaimToken`, `ProcessingTimeout`), excepción de transición y puerto `InvoiceRepository`. No depende de Laravel.
- **Aplicación** (`app/Application/Invoices`): casos de uso `DispatchPendingInvoices`, `RelayOutbox`, `RecoverStaleInvoices`, `ReconcileInvoices`; puertos `OutboxRepository`, `InvoiceSigner`, `TransactionManager`, `Clock`, `Metrics`; DTOs.
- **Infraestructura** (`app/Infrastructure/Invoices`): repositorio MySQL, outbox, cliente HTTP FastAPI, job de cola, contador de consultas.
- **Interfaz** (`app/Interfaces/Console/Commands`): comandos Artisan delgados; solo orquestan el caso de uso y presentan el resultado.
- **Composición** (`app/Providers/InvoiceServiceProvider`): bindings e integración; `AppServiceProvider` solo registra ese proveedor con una línea (autorización específica del usuario).

**Trade-off deliberado**: el agregado `Invoice` se usa para invariantes individuales y pruebas; el camino masivo no hidrata 250.000 agregados. El repositorio aplica las mismas reglas en SQL (`status`, `dispatch_count`, unicidad del outbox, tokens) y el dominio las prueba en unitarios. Hidratar Eloquent por factura haría imposible el techo de 32 MB y multiplicaría las consultas. Es DDD pragmático, no DDD de manual que sacrifica el requisito no funcional.

**SOLID**:
- *Single Responsibility*: claim, outbox, relay, firma, reconciliación y verificación son responsables separados.
- *Open/Closed*: el módulo es nuevo; solo se añade una línea de composición al proveedor existente; no se modifica lógica de negocio previa.
- *Liskov*: las implementaciones MySQL/HTTP/Redis respetan los puertos.
- *Interface Segregation*: puertos pequeños (`InvoiceRepository`, `InvoiceSigner`, `OutboxRepository`) en lugar de una interfaz gigante.
- *Dependency Inversion*: aplicación y dominio dependen de abstracciones; infraestructura implementa.

La estructura completa de carpetas, los módulos del microservicio FastAPI y la guía de dónde tocar cada cosa están en `docs/ARQUITECTURA.md`.

**Open/Closed global**: no se tocaron migraciones existentes, `bootstrap/providers.php`, `config/**`, `routes/**`, `composer.json` ni `database/**`. Las migraciones nuevas viven en `app/Database/Migrations` y se cargan desde el proveedor del módulo.

---

## 3. Requerimiento 1 — Procesamiento masivo, concurrencia y SQL

### 3.1 Estrategia de claim

Por cada lote, dentro de una transacción corta y con `READ COMMITTED`:

```sql
SELECT id
FROM invoices
WHERE status = 'pending'
ORDER BY id
LIMIT :limit
FOR UPDATE SKIP LOCKED;

UPDATE invoices
SET status = 'queued',
    dispatch_count = dispatch_count + 1,
    claim_token = :token,
    batch_id = :batch,
    queued_at = NOW(3)
WHERE id IN (:ids) AND status = 'pending';

INSERT INTO dispatch_outbox (invoice_id, batch_id, status, available_at)
VALUES (:invoice_id, :batch, 'pending', NOW(3)), ...;
```

- El `ORDER BY id` y el `SKIP LOCKED` reparten filas entre procesos sin esperas mutuas.
- `SKIP LOCKED` exige **MySQL 8.0+**; el compose usa `mysql:8.0`. MariaDB 10.4 no lo soporta y no se usa para esta prueba.
- El outbox tiene `UNIQUE(invoice_id)`; el `dispatch_count` se incrementa una sola vez. Son dos garantías independientes contra duplicados.
- Si el `UPDATE` afecta menos filas que los IDs reclamados, la transacción se revierte y el lote se reintenta; no se acepta un estado parcial.
- No hay llamadas externas dentro de la transacción.

### 3.2 Auditoría SQL

- **No se hace un `UPDATE` por factura**. Con lote de 500: 1 `SELECT`, 1 `UPDATE` y 1 `INSERT` por lote; 500 lotes para 250.000 filas → **~1.500 consultas** más recuperación, conteos finales y el `SET SESSION` inicial. El número exacto se mide con `DB::listen` y se reporta abajo.
- Índices: `(status, id)` para el claim, `(status, processing_started_at)` para la recuperación, `(batch_id)` para el job, `UNIQUE(invoice_id)` para el outbox.
- La consulta de verificación no forma parte del conteo del comando; se ejecuta aparte.

Consulta de verificación:

```sql
SELECT COUNT(*) AS total,
       COUNT(DISTINCT invoice_number) AS distinct_numbers,
       SUM(dispatch_count) AS total_dispatches,
       MAX(dispatch_count) AS max_dispatches,
       SUM(status = 'pending') AS pending,
       SUM(status = 'queued') AS queued,
       SUM(status = 'processing') AS processing,
       SUM(status = 'signed') AS signed,
       SUM(status = 'failed') AS failed,
       SUM(status = 'dead_letter') AS dead_letter
FROM invoices;

SELECT COUNT(*) AS outbox_rows,
       COUNT(DISTINCT invoice_id) AS distinct_invoices
FROM dispatch_outbox;

SELECT COUNT(*) AS duplicate_outbox
FROM (
  SELECT invoice_id FROM dispatch_outbox GROUP BY invoice_id HAVING COUNT(*) > 1
) d;
```

Resultado medido:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 3.3 Memoria

- Sin `Eloquent`, sin `Collection` de 250.000 elementos, sin query log en memoria y sin logs por factura.
- Solo se mantienen los IDs y las filas del lote actual (500 por defecto).
- `memory_get_peak_usage(true)` se imprime en el JSON de cada proceso.
- El comando se ejecuta con `php -d memory_limit=32M artisan invoices:dispatch`; no eleva el límite.
- Si el pico se acerca al límite, se puede usar `--batch=250`; el README reporta el valor real, no el teórico.

Resultado medido:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 3.4 Tres procesos simultáneos y cero duplicados

Los tres procesos compiten por las mismas 250.000 filas. El `SKIP LOCKED` garantiza que cada fila sea reclamada por uno solo; el outbox único y `dispatch_count=1` lo verifican.

Evidencia:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

Verificación agregada:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 3.5 Deadlocks y recuperación de huérfanos

- Transacciones cortas, orden estable por `id`, `SKIP LOCKED`, `READ COMMITTED`.
- Reintento acotado solo para deadlocks de MySQL (`SQLSTATE 40001` / errno `1213`) con jitter; se cuenta `deadlock_retries`. El objetivo es **0**; si aparece uno, se reporta.
- Las transacciones `mark*` del job usan `SKIP LOCKED` y `DB::transaction(..., 3)`; las actualizaciones de reconciliación también reintentan 3 veces. La medición real de deadlocks se hace en la corrida de 3 terminales + firma + reconciliación; `dispatch` reporta sus propios `deadlock_retries`.
- Recuperación de `processing` atorados:

```sql
UPDATE invoices
SET status = 'queued', processing_started_at = NULL
WHERE status = 'processing'
  AND processing_started_at < NOW(3) - INTERVAL :timeout SECOND;
```

- `invoices:recover-stale` y el reconciliador ejecutan esta recuperación. El outbox re-publica lo que quede sin firma tras un timeout, con límite de intentos.

Evidencia:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

---

## 4. Requerimiento 2 — FastAPI de alta concurrencia y contrapresión

### 4.1 Contrato

`POST /api/v1/sign-invoice` acepta un lote de hasta 100 facturas:

```json
{
  "batch_id": "uuid",
  "invoices": [
    {
      "invoice_id": 1,
      "invoice_number": "INV-2026-000000001",
      "customer_tax_id": "NIT-900123",
      "amount": "1500.00",
      "currency": "COP",
      "issued_at": "2026-12-01T00:00:00Z"
    }
  ]
}
```

Respuesta 200 con `results[]` por factura (`signed`, `contingency`, `failed`), `provider_calls` y `circuit_state`; 202 si otra petición sigue procesando; 429 con `Retry-After` por saturación; 503 si el circuit breaker está abierto.

### 4.2 Idempotencia bajo reintentos

- `signature_requests.invoice_id` es clave primaria.
- Cada petición reclama con `lock_token` y `locked_until` (15 s). Solo el ganador llama al proveedor.
- Las peticiones duplicadas esperan hasta 10 s y devuelven el resultado original; si no está listo, 202 y el cliente reintenta.
- La escritura de firmas de un lote es **atómica**: una sola transacción actualiza todas las facturas; si un lease se pierde, se revierte el lote completo y se responde 202. Así un fallo a mitad de guardado no deja firmas parciales ni cambia la clave del proveedor en el reintento.
- Si FastAPI muere, el lock expira y el reintento reutiliza la misma clave por lote cuando el conjunto reclamado no cambió; el proveedor devuelve la respuesta cacheada. La **firma persistida** es única por factura. En un timeout seguido de contingencia el worker puede reenviar una factura con otra clave; el mock produce una firma determinista, pero no se garantiza una única presentación externa sin idempotencia por factura en el proveedor real.
- La prueba de 5 peticiones simultáneas de la misma factura debe mostrar **una sola clave/firma de proveedor** (`unique_keys` +1). Los reintentos del mismo lote por 503/timeout pueden generar más POST, pero no una segunda firma persistida; si el ganador tarda más de 10 s, alguna respuesta puede ser 202 y se reintenta.

Evidencia:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 4.3 Proveedor hostil

El simulador `mock-dian`:

- `asyncio.sleep(random.uniform(0.3, 0.8))`; no bloquea el event loop.
- 25% HTTP 503.
- 429 si recibe más de 20 peticiones en la misma ventana de 1 segundo.
- 5% JSON corrupto o timeout (5 s).
- `Idempotency-Key` obligatorio; caché de respuesta; métricas en `/metrics`.

### 4.4 Control de flujo y circuit breaker

- Token bucket de 18 req/s y semáforo de 18, por debajo del límite de 20 del proveedor.
- Circuit breaker: 10 fallos consecutivos → abierto 30 s; half-open con una sonda; éxito cierra, fallo reabre. 429 no cuenta como fallo de circuito, solo backoff.
- Reintentos del proveedor: 5, backoff exponencial con jitter, timeout de 2 s por intento.
- Backpressure: 429 con `Retry-After`; el job de Laravel reintenta.

### 4.5 Contingencia y cero pérdida

- Al agotar reintentos: fila en `contingency_invoices` con el payload, `XADD` a `invoices:contingency` si Redis está disponible, append a `/data/contingency.jsonl` (volumen) y estado `contingency` en `signature_requests`.
- Worker separado: consume Redis Stream y, si Redis no está, consulta MySQL; reintenta con backoff; actualiza a `signed` o `failed` tras 10 intentos.
- Laravel reconcilia `signature_requests` firmadas hacia `invoices` y marca el outbox `done`. No hay escritura cruzada de FastAPI sobre `invoices`.

Evidencia:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

---

## 5. Requerimiento 3 — Docker, caos y operación

### 5.1 Un solo comando

```bash
docker-compose up --build
```

Servicios: `mysql`, `redis`, `setup` (migración + seed 250k), `app`, `worker` (3 réplicas), `relay`, `reconciler`, `fastapi`, `mock-dian`, `contingency-worker`. Healthchecks y dependencias controladas; `setup` termina antes de arrancar el resto; FastAPI y el worker de contingencia esperan las migraciones. Compose v2 es obligatorio por `service_completed_successfully`.

Evidencia:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 5.2 Caos 1 — Redis detenido 15 segundos

Mecanismo de respaldo: **outbox MySQL** para el despacho y **contingency_invoices + JSONL** para la firma. El comando de Laravel no usa Redis en el claim; el relay detecta `redis_unavailable`, conserva el outbox `pending` y drena al volver. FastAPI no depende de Redis para la idempotencia; si no puede publicar el stream, persiste en MySQL y disco.

Evidencia:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 5.3 Caos 2 — FastAPI eliminado con docker kill

Los jobs reciben error de conexión, reintentan con backoff y no marcan fallo permanente. Los locks `processing` vencidos se liberan; el proveedor idempotente devuelve la firma cacheada si el proceso murió después de firmar. El reconciliador recupera `processing` y el outbox re-publica lo pendiente.

Evidencia:

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

---

## 6. Runbook de emergencia Nivel 3 en AWS

> Escenario: ECS Fargate + RDS MySQL + ElastiCache Redis + SQS, 800 facturas/s. A las 3:00 a. m., RDS al 95% de CPU y DLQ con 40.000 facturas. Este runbook es un procedimiento; no se ejecutó en AWS.

### 6.1 Primeros 5 minutos: estabilizar sin perder facturación

Orden exacto:

1. **Declarar incidente y congelar despliegues.** No se despliega, migra ni reinicia RDS durante la ventana. Se preservan los mensajes de SQS y la DLQ; no se purga nada.
2. **Detener el amplificador de carga.** Pausar el redrive de la DLQ y reducir la concurrencia de los consumidores de firma al 10% (o pausar los no críticos) para bajar presión sobre RDS. La ingesta sigue aceptando facturas en SQS; no se pierde ninguna.
3. **Verificar retención y visibilidad.** Confirmar retención de SQS/DLQ, `maxReceiveCount`, visibility timeout y que ningún mensaje esté en vuelo sin volver a la cola.
4. **Comprobar la causa de CPU en RDS.** CloudWatch/Performance Insights: CPU, `DatabaseConnections`, `WriteLatency`, `DiskQueueDepth`, `Innodb_row_lock_waits`, `Threads_running`. Si hay un bloqueo de índice/DDL o una transacción larga, identificar y, con aprobación, terminarla; no reiniciar RDS a ciegas.
5. **Aliviar conexiones.** Si FastAPI/workers saturan el pool, reducir tareas ECS y `max_connections` de la aplicación, habilitar RDS Proxy o ProxySQL si existe, y escalar RDS una clase si la CPU es de cómputo y no de locks. Aplicar `apply-immediately` solo con ventana confirmada.
6. **Comunicar**: estado, impacto, próxima actualización y mitigación. Mantener la DLQ intacta para el replay controlado.

Comandos de referencia (no ejecutados):

```bash
aws sqs get-queue-attributes --queue-url "$DLQ_URL" --attribute-names ApproximateNumberOfMessages,VisibilityTimeout,MessageRetentionPeriod
aws ecs update-service --cluster "$CLUSTER" --service "$SIGNER_SERVICE" --desired-count 1
aws cloudwatch get-metric-statistics --namespace AWS/RDS --metric-name CPUUtilization \
  --dimensions Name=DBInstanceIdentifier,Value="$DB" --start-time ... --end-time ... --period 60 --statistics Average
aws rds modify-db-instance --db-instance-identifier "$DB" --db-instance-class db.r6g.2xlarge --apply-immediately
```

### 6.2 Diagnóstico: ¿bloqueo de índices en RDS o saturación de conexiones desde FastAPI?

| Señal | Bloqueo de índices / locks | Saturación de conexiones |
| --- | --- | --- |
| CPU RDS | Alta, con `Threads_running` alto y wait `lock`/`io` | Alta o moderada, con `DatabaseConnections` cerca de `max_connections` |
| `Innodb_row_lock_waits` / `Innodb_row_lock_time` | Suben; hay transacciones esperando | Pueden no subir; el cuello está en adquirir conexión |
| `Aborted_connects` / `Too many connections` | No necesariamente | Suben; timeouts de pool y errores de conexión en FastAPI |
| Performance Insights | Top SQL con locks, DDL, índice faltante o transacción larga | Top wait en conexión/CPU; consultas cortas pero muchas |
| FastAPI | Pool libre, latencia por espera de lock | Pool agotado, cola de espera de conexión, 5xx/timeout |

Consultas de diagnóstico (solo lectura):

```sql
SHOW ENGINE INNODB STATUS;
SHOW PROCESSLIST;
SELECT * FROM information_schema.innodb_trx ORDER BY trx_started;
SELECT * FROM performance_schema.data_lock_waits;
SELECT * FROM performance_schema.metadata_locks WHERE lock_status = 'PENDING';
EXPLAIN SELECT ...; -- consulta lenta concreta
SHOW INDEX FROM invoices;
```

Decisión:

- Si dominan locks: identificar la transacción/DDL bloqueante, terminarla con aprobación, revertir la migración y crear el índice con `ALGORITHM=INPLACE, LOCK=NONE` (MySQL) en ventana; después reanudar consumidores.
- Si dominan conexiones: reducir tareas/concurrencia, corregir pools (tamaño, leaks, timeouts), usar RDS Proxy y aumentar `max_connections` solo si la memoria lo permite; no escalar FastAPI sin capacidad de RDS.

### 6.3 Reinyectar las 40.000 facturas de la DLQ sin tumbar el sistema

1. **Validar** el esquema y la identidad de cada mensaje; descartar duplicados por `invoice_id` consultando la tabla de idempotencia. El objetivo es 40.000 únicos; reconciliar el conteo.
2. **Aislar el replay**: cola/consumidor separado del tráfico vivo, con `batch_size` pequeño (10) y concurrencia baja (2). No usar el mismo pool sin límite.
3. **Arrancar al 5-10% de la capacidad** (por ejemplo, 50-80 facturas/s) y aumentar por escalones solo si RDS < 70% CPU, p95 estable y tasa de error < 1%.
4. **Reintentos con backoff y jitter**; devolver a la DLQ los que fallen; no bloquear el replay por un mensaje veneno.
5. **Monitorear** CPU/latencia de RDS, profundidad de cola, errores de FastAPI, circuit breaker y DLQ. Pausar automáticamente si se cruza el umbral.
6. **Reconciliar** al final: `40.000 = firmadas + fallidas + pendientes`; verificar que no haya doble firma y que el outbox/estado final sea consistente.
7. **Cerrar** con postmortem: causa raíz, índice/consulta corregida, capacidad, alarmas y cambios.

Comando nativo de SQS para mover mensajes (referencia, no ejecutado):

```bash
aws sqs start-message-move-task \
  --source-arn "$DLQ_ARN" \
  --destination-arn "$REPLAY_QUEUE_ARN" \
  --max-number-of-messages-per-second 50
```

`$REPLAY_QUEUE_ARN` es una cola dedicada con su propio consumidor; no es la cola principal. El replay no compite con el tráfico vivo. No se debe: purgar la DLQ, reinyectar las 40k de golpe, reiniciar RDS sin diagnóstico, aumentar workers sin medir RDS ni desactivar la idempotencia.

---

## 7. Métricas exactas

> Valores de la corrida real. Lo que no se midió se indica expresamente; no se estima.

| Métrica | Valor | Evidencia |
| --- | --- | --- |
| Entorno de medición | Windows, Docker Desktop; CPU y RAM no registradas | `docker version` |
| Dispatch: tiempo total de pared | 91,491 s | README raíz, tabla de los tres procesos |
| Dispatch: consultas SQL totales (suma de 3 procesos) | 1.523 | JSON de cada proceso |
| Dispatch: pico PHP por proceso | 27.262.976 B (26 MiB) | `peak_memory_bytes` |
| Dispatch: RAM del contenedor | no medida | — |
| Facturas reclamadas | 250.000 | `SUM(dispatch_count)` |
| Duplicados de outbox | 0 | consulta |
| Deadlocks observados | 0 | logs + `deadlock_retries` |
| Firma end-to-end: tiempo | no medido con precisión; `--wait=1800` venció con 83.900 firmadas | logs |
| Facturas firmadas | 250.000 | `verify --require-signed` |
| Llamadas al proveedor | 3.789 | `/metrics` mock |
| 503 / 429 / corruptos / timeouts | 893 / 0 / 93 / 95 | `/metrics` mock |
| Contingencia: creadas / recuperadas / fallidas | 100 / 100 / 0 | `contingency_invoices` |
| Caos Redis: pérdidas | 0 | verificación final |
| Caos FastAPI: pérdidas | 0 | verificación final |

---

## 8. Logs reales

### 8.1 Tres procesos de dispatch

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 8.2 Verificación SQL

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 8.3 Idempotencia 5x

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 8.4 Caos Redis

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

### 8.5 Caos FastAPI

```text
[EVIDENCIA: ver README raíz y docs/evidencias/]
```

---

## 9. Reproducción

1. Requisitos: Docker Desktop con Compose v2, PowerShell y libres los puertos 3307 (MySQL host), 6380 (Redis host), 8080 (Laravel), 8000 (FastAPI) y 8001 (mock). Son configurables con `MYSQL_HOST_PORT`, `REDIS_HOST_PORT`, `APP_HTTP_PORT`, `FASTAPI_PORT` y `MOCK_DIAN_PORT`.
2. Copiar los archivos raíz (ver `docs/ENTREGA/COMANDOS.md`).
3. `docker-compose up --build -d`; esperar `setup`.
4. Ejecutar las pruebas de la sección 3 en tres terminales.
5. Ejecutar la firma end-to-end y las pruebas de caos.
6. Ejecutar `invoices:verify --expect=250000 --require-signed`.
7. Verificar que el `README.md` raíz y `docs/evidencias/` contienen las salidas reales. Este informe describe el diseño y no se copia sobre el README raíz.

La base es desechable. Para reiniciar: `docker-compose down -v` (destructivo, solo demo) y volver a levantar. No hay secretos reales; las credenciales del compose son locales.

---

## 10. Limitaciones y supuestos

- **Evidencia de la corrida**: las salidas reales están en el `README.md` raíz y en `docs/evidencias/`. Este informe describe el diseño y las decisiones; no repite cada log.
- **Exactly-once**: el transporte es at-least-once. La **firma persistida** es única por factura por idempotencia y unicidad; un reintento HTTP puede existir. En timeout→contingencia el proveedor puede recibir una segunda presentación con otra clave; el mock devuelve una firma determinista, pero no se garantiza una única llamada externa. Es un riesgo residual documentado.
- **Una instancia FastAPI** para el rate limiter y el circuit breaker en memoria. Escalar horizontalmente exige estado distribuido (Redis) o un gateway; queda fuera del alcance de la demo.
- **Compose v2** es obligatorio (`service_completed_successfully` y `deploy.replicas`). El worker corre 3 réplicas; si el runtime ignora `deploy`, usar `--scale worker=3`.
- **MySQL 8.0** obligatorio por `SKIP LOCKED`; MariaDB 10.4 no es compatible con este diseño.
- **Proveedor simulado**: el mock no es la DIAN real; reproduce latencia, 503, 429, corrupción y timeout.
- **32 MB**: el pico reportado es el heap de PHP (`memory_get_peak_usage(true)`); el RSS del contenedor puede ser mayor. El requisito se cumple si el comando termina sin error bajo `memory_limit=32M`.
- **Cobertura de integración**: la suite MySQL es explícita (`tests/phpunit.integration.xml` + `RUN_MYSQL_INTEGRATION=1`) y se ejecuta en Docker; no forma parte de `phpunit.xml` para no exigir MySQL en los tests unitarios. La carrera de 3 workers y `READ COMMITTED` se demuestran con la corrida real de las tres terminales.
- **DDD pragmático**: el agregado `Invoice` no se hidrata en el camino masivo; el SQL por lotes es la fuente de verdad y aplica las transiciones con condiciones y unicidad. El agregado protege invariantes en unitarios. Es un trade-off deliberado por el techo de 32 MB, no una capa decorativa.
- **Timeout del job**: 180 s; el worker usa 180 s y `REDIS_QUEUE_RETRY_AFTER=240`. El lote de 500 (5 sub-lotes de 100) cabe; un lote de 1000 puede excederlo y no es el valor por defecto de la evidencia.
- **Tiempo de firma**: depende del host y de la simulación (latencia + fallos). La firma por lotes permite terminar en minutos; la firma individual tardaría horas.
- **Git**: el proyecto se entrega como repositorio o zip preparado por el autor; no se crearon commits.
- **AWS**: el runbook es procedimental; no se ejecutó en una cuenta real.
- **Seguridad**: no se usan datos reales, credenciales de producción ni secretos; el entorno es local y desechable.

---

## 11. Anexos

### 11.1 Archivos principales

- `app/Domain/Invoices/**`: dominio.
- `app/Application/Invoices/**`: casos de uso y puertos.
- `app/Infrastructure/Invoices/**`: MySQL, Redis, HTTP, job.
- `app/Interfaces/Console/Commands/**`: comandos.
- `app/Database/Migrations/**`: esquema.
- `app/Python/app/**`: FastAPI, mock y worker.
- `app/Docker/**`: Dockerfiles, compose raíz y notas.
- `tests/**`: pruebas PHP.
- `app/Python/tests/**`: pruebas Python.
- `docs/contratos/prueba-tecnica-contratos.md`: contrato.
- `docs/ENTREGA/COMANDOS.md`: ejecución y evidencias.

### 11.2 Consultas útiles

```sql
SELECT status, COUNT(*) FROM invoices GROUP BY status;
SELECT COUNT(*) FROM dispatch_outbox;
SELECT COUNT(*) FROM signature_requests WHERE status = 'signed';
SELECT COUNT(*) FROM contingency_invoices WHERE status IN ('pending','processing');
SELECT id, status, processing_started_at FROM invoices WHERE status = 'processing';
```
