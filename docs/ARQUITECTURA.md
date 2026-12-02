# Arquitectura y organización del proyecto

Este documento explica de qué está compuesto el proyecto y cómo está organizado el código. La guía para levantarlo y ejecutar los requerimientos está en el `README.md` raíz.

## 1. Vista general

El proyecto tiene dos aplicaciones, un proveedor simulado y dos piezas de infraestructura:

- **Laravel 12 / PHP 8.2**: orquesta el despacho de facturas, el outbox transaccional, la cola de firma y la reconciliación.
- **FastAPI / Python 3.12**: firma contra el proveedor, aplica idempotencia, rate limit, circuit breaker y contingencia.
- **MySQL 8.0**: fuente de verdad de facturas, outbox, firmas y contingencias.
- **Redis 7**: transporte de la cola de firma y aviso de contingencias.
- **mock-dian**: proveedor simulado que reproduce latencia, 503, 429, JSON corrupto y timeouts.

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

## 2. Servicios Docker

| Servicio | Base | Puerto host | Responsabilidad |
| --- | --- | ---: | --- |
| `mysql` | `mysql:8.0` | 3307 | Base `invoices`: facturas, outbox, firmas y contingencias. |
| `mysql-test` | `mysql:8.0` | 3308 | Base `estupendo-test` para pruebas; no forma parte del pipeline. |
| `redis` | `redis:7` | 6380 | Cola `signing` de Laravel y stream `invoices:contingency`. |
| `setup` | Imagen PHP | — | One-shot: migra y siembra 250.000 facturas. |
| `app` | Imagen PHP | 8080 | `php artisan serve` y comandos de inspección. |
| `worker` | Imagen PHP | — | Tres `queue:work redis --queue=signing`; consumen los jobs de firma. |
| `relay` | Imagen PHP | — | `invoices:relay-outbox --watch`; publica el outbox en Redis. |
| `reconciler` | Imagen PHP | — | `invoices:reconcile --watch`; recupera `processing`, sincroniza firmas y cierra outbox. |
| `fastapi` | Imagen Python | 8000 | API de firma: `POST /api/v1/sign-invoice`, `/health`, `/metrics`. |
| `mock-dian` | Imagen Python | 8001 | Proveedor simulado hostil. |
| `contingency-worker` | Imagen Python | — | `python -m app.contingency_worker`; reprocesa contingencias. |

Los puertos del host son configurables con `MYSQL_HOST_PORT`, `MYSQL_TEST_HOST_PORT`, `REDIS_HOST_PORT`, `APP_HTTP_PORT`, `FASTAPI_PORT` y `MOCK_DIAN_PORT`. Dentro de la red Docker se usan siempre `mysql:3306`, `redis:6379`, `fastapi:8000` y `mock-dian:8000`.

## 3. Organización del backend Laravel

Laravel sigue una separación pragmática tipo DDD/hexagonal, sin capas decorativas. La dependencia apunta hacia dentro: `Domain` no conoce Laravel ni MySQL; `Application` define puertos; `Infrastructure` implementa esos puertos; `Interfaces` expone la CLI.

| Carpeta | Rol | Ejemplos |
| --- | --- | --- |
| `app/Domain/Invoices` | Entidad, value objects, enum de estados e interfaz del repositorio. | `Invoice`, `InvoiceStatus`, `BatchSize`, `InvoiceRepository`. |
| `app/Application/Invoices` | Casos de uso, DTOs, puertos y excepciones de aplicación. | `DispatchPendingInvoices`, `RelayOutbox`, `ReconcileInvoices`, `RecoverStaleInvoices`, `InvoiceSigner`. |
| `app/Infrastructure/Invoices` | Adaptadores concretos: MySQL, HTTP, jobs, consultas y siembra. | `MySqlInvoiceRepository`, `MySqlOutboxRepository`, `FastApiInvoiceSigner`, `SignInvoiceBatchJob`, `InvoiceVerificationQuery`. |
| `app/Interfaces/Console/Commands` | Entrada por CLI. | `DispatchInvoicesCommand`, `RelayOutboxCommand`, `ReconcileInvoicesCommand`, `RecoverStaleInvoicesCommand`, `VerifyInvoicesCommand`, `SeedInvoicesCommand`. |
| `app/Providers/InvoiceServiceProvider.php` | Composición del módulo de facturas. | Une puertos con adaptadores y registra los comandos de facturas. |
| `app/Providers/TestDatabaseGuardServiceProvider.php` | Composición de las herramientas TEST. | Registra los comandos `TestDatabase*` y sus dependencias. |
| `app/Providers/AppServiceProvider.php` | Punto de entrada de providers. | Registra `InvoiceServiceProvider` y `TestDatabaseGuardServiceProvider`. |
| `app/Database/Migrations` | Esquema real de las cuatro tablas. | `invoices`, `dispatch_outbox`, `signature_requests`, `contingency_invoices`. |
| `app/Console/Commands` | Herramientas de la base TEST. | `TestDatabaseCheck`, `TestDatabaseMigrate`, `TestDatabaseSeed`, `TestDatabaseTest`, `TestDatabaseVerify`. |
| `app/Python` | Microservicio FastAPI y sus pruebas. | `app/` y `tests/`. |
| `tests` | Pruebas PHP. | `Unit`, `Feature`, `Integration`. |

La dirección de dependencias es:

```text
Interfaces (CLI) ──> Application ──> Domain
                         ▲
Infrastructure ──────────┘
        (implementa los puertos)
```

`Domain` no depende de nadie. `Application` depende de `Domain`. `Infrastructure` e `Interfaces` dependen de `Application`/`Domain`. `InvoiceServiceProvider` compone el módulo de facturas, `TestDatabaseGuardServiceProvider` compone las herramientas de la base TEST y `AppServiceProvider` registra ambos.

## 4. Organización del microservicio FastAPI

| Módulo | Responsabilidad |
| --- | --- |
| `app/Python/app/main.py` | Crea la app FastAPI, registra endpoints, middleware de correlación y manejadores de error. |
| `app/Python/app/schemas.py` | Contrato Pydantic de entrada y salida. |
| `app/Python/app/service.py` | Orquesta la firma idempotente: admisión, claim por `invoice_id`, ganadores/perdedores y persistencia. |
| `app/Python/app/repository.py` | MySQL de `signature_requests` y `contingency_invoices`; nunca escribe `invoices`. |
| `app/Python/app/provider_client.py` | Cliente HTTP del proveedor, reintentos, backoff y clasificación de errores. |
| `app/Python/app/rate_limiter.py` | Token bucket y semáforo para no superar el límite del proveedor. |
| `app/Python/app/circuit_breaker.py` | Circuit breaker `closed`/`open`/`half-open`. |
| `app/Python/app/contingency.py` | Aviso de contingencia en Redis Stream y JSONL; la persistencia MySQL la hace `repository.py`. |
| `app/Python/app/contingency_worker.py` | Reprocesa contingencias desde MySQL y reintenta contra FastAPI. |
| `app/Python/app/mock_provider.py` | Proveedor DIAN simulado y hostil. |
| `app/Python/app/metrics.py`, `config.py`, `db.py`, `logging_utils.py` | Métricas, configuración, conexión y logging. |

El flujo interno del servicio es: `main.py` recibe la petición, `schemas.py` valida, `service.py` decide quién llama al proveedor, `provider_client.py` habla con el proveedor, `repository.py` persiste el resultado y `contingency.py` publica el aviso de contingencia; el worker lo reprocesa.

## 5. Flujo técnico de una factura

1. **Dispatch.** `invoices:dispatch` abre una transacción, reclama un lote `pending` con `FOR UPDATE SKIP LOCKED`, lo pasa a `queued` y escribe una fila por factura en `dispatch_outbox`. No usa Redis ni FastAPI.
2. **Relay.** `invoices:relay-outbox` lee filas `pending` del outbox, las agrupa por `batch_id`, publica un job en la cola `signing` de Redis y las marca `published` en la misma transacción.
3. **Worker.** Cada `queue:work` consume un job, marca las facturas `processing` con un token y parte el lote en sub-lotes de 100 para llamar a FastAPI.
4. **FastAPI.** `POST /api/v1/sign-invoice` valida el contrato, aplica rate limit y circuit breaker, reclama cada `invoice_id` en `signature_requests` y llama al proveedor con una `Idempotency-Key` derivada de los IDs ordenados.
5. **Resultado.** FastAPI guarda `signature_requests` como `signed`, `failed` o `contingency`. Laravel actualiza `invoices` y el outbox; si una factura queda en `processing`, el reconciliador la recupera por timeout.
6. **Contingencia.** Si se agotan los reintentos, el worker de contingencia reprocesa desde MySQL y FastAPI vuelve a intentar la firma. Laravel reconcilia el estado final.

## 6. Estructura de directorios

```text
estupendo-test/
├── app/
│   ├── Domain/Invoices/
│   │   ├── Invoice.php
│   │   ├── InvoiceStatus.php
│   │   ├── InvoiceRepository.php
│   │   └── ValueObjects/
│   ├── Application/Invoices/
│   │   ├── DTO/
│   │   ├── Enums/
│   │   ├── Exceptions/
│   │   ├── Ports/
│   │   └── UseCases/
│   ├── Infrastructure/Invoices/
│   │   ├── Database/
│   │   ├── Http/
│   │   ├── Jobs/
│   │   ├── Persistence/
│   │   ├── Queries/
│   │   └── Seeding/
│   ├── Interfaces/Console/Commands/
│   ├── Providers/
│   ├── Database/Migrations/
│   ├── Console/Commands/
│   ├── Docker/
│   │   ├── php/
│   │   └── python/
│   └── Python/
│       ├── app/
│       └── tests/
├── tests/
│   ├── Unit/
│   ├── Feature/
│   └── Integration/
├── docs/
│   ├── ENTREGA/
│   ├── evidencias/
│   ├── contratos/
│   └── persistencia/
├── bin/
├── docker-compose.yml
└── README.md
```

Las carpetas estándar de Laravel (`bootstrap`, `config`, `database`, `public`, `resources`, `routes`, `storage`, `vendor`) se mantienen para el funcionamiento del framework. La lógica del ejercicio vive en `app/Domain`, `app/Application`, `app/Infrastructure`, `app/Interfaces`, `app/Database` y `app/Python`.

## 7. Dónde tocar cada cosa

| Si necesitas... | Mira en... |
| --- | --- |
| Añadir un comando CLI de facturas | `app/Interfaces/Console/Commands` y registrarlo en `InvoiceServiceProvider`. |
| Añadir un comando TestDatabase* | `app/Console/Commands` y registrarlo en `TestDatabaseGuardServiceProvider`. |
| Cambiar una regla de negocio | `app/Domain/Invoices` o `app/Application/Invoices/UseCases`. |
| Añadir una consulta o adaptador MySQL | `app/Infrastructure/Invoices/Persistence` y el puerto correspondiente en `Application/Invoices/Ports`. |
| Cambiar la integración HTTP con FastAPI | `app/Infrastructure/Invoices/Http/FastApiInvoiceSigner.php`. |
| Añadir un endpoint o regla de firma | `app/Python/app/main.py` y `app/Python/app/service.py`. |
| Cambiar el proveedor simulado | `app/Python/app/mock_provider.py`. |
| Cambiar rate limit o circuit breaker | `app/Python/app/rate_limiter.py` y `circuit_breaker.py`. |
| Cambiar la contingencia | `repository.py` (tabla MySQL), `contingency.py` (aviso Redis/JSONL) y `contingency_worker.py` (reproceso). |
| Añadir una tabla o columna | `app/Database/Migrations`. |
| Añadir pruebas PHP | `tests/Unit`, `tests/Feature` o `tests/Integration`. |
| Añadir pruebas Python | `app/Python/tests`. |

## 8. Decisiones de arquitectura

- **Outbox transaccional en MySQL.** La intención de enviar cada factura se guarda en la misma transacción que el claim. Redis es transporte, no fuente de verdad: si cae, el outbox conserva las notas.
- **`SKIP LOCKED` y lotes.** Tres procesos de dispatch reclaman lotes de 500 sin bloquearse entre sí. El orden por `id` y las transacciones cortas evitan deadlocks.
- **Idempotencia en dos niveles.** Laravel usa `invoices.invoice_number` único y `dispatch_outbox.invoice_id` único; en la corrida `dispatch_count` quedó en 1. FastAPI usa `signature_requests.invoice_id` como clave primaria y una `Idempotency-Key` estable hacia el proveedor.
- **Control de flujo.** El servicio limita peticiones y concurrencia, y el circuit breaker evita insistir contra un proveedor caído. Si se agota la capacidad, responde 429 sin romper el pipeline.
- **Contingencia durable.** La tabla `contingency_invoices` es la fuente de verdad; Redis Stream y el JSONL son avisos de baja latencia. El worker reprocesa y Laravel reconcilia.
- **Propiedad clara de las tablas.** Laravel escribe `invoices` y `dispatch_outbox`; FastAPI escribe `signature_requests` y `contingency_invoices`. No hay escrituras cruzadas: la comunicación es por `invoice_id` y por el reconciliador.
- **Docker Compose para reproducir.** Tres workers, un relay, un reconciliador, un FastAPI y un worker de contingencia. El rate limit y el circuit breaker viven en memoria de una instancia; escalar FastAPI horizontalmente exigiría estado distribuido.
- **Pruebas proporcionales al riesgo.** Unitarias y de feature en Laravel, integración MySQL, pruebas de API/idempotencia/contingencia en Python y verificación E2E por CLI/API. No hay E2E de navegador porque el alcance es CLI/API.
