# Orquestación Docker — 250k facturas

Plantillas para el entorno local de demostración. El agente no puede escribir en
la raíz del repositorio, así que el usuario copia estos archivos.

> **Estado:** el entorno se ejecutó con Docker Compose. Los resultados reales y
> las evidencias están en el `README.md` raíz y en `docs/evidencias/`. Los
> comandos de este README son reproducibles en una máquina limpia.

## 1. Copia de archivos (PowerShell, desde la raíz del proyecto)

```powershell
Copy-Item app\Docker\docker-compose.root.yml docker-compose.yml
Copy-Item app\Docker\dockerignore.root .dockerignore
```

`docker-compose.yml` y `.dockerignore` quedan en la raíz y no se versionan en
este repositorio (no hay Git inicializado). Las plantillas se conservan en
`app/Docker/`.

## 2. Requisitos

- Docker Desktop con Docker Compose v2 (`docker compose version`).
- Imágenes base `mysql:8.0`, `redis:7`, `php:8.2-cli`, `composer:2` y
  `python:3.12-slim` (se descargan en el primer build).
- **Dependencia dura:** el Otro Backend debe haber creado las cuatro tablas
  (`app/Database/Migrations`) y los comandos `invoices:seed`, `invoices:dispatch`,
  `invoices:relay-outbox`, `invoices:reconcile`, además del job y del cliente
  FastAPI. `setup` ejecuta `php artisan migrate --force` y
  `php artisan invoices:seed --count=250000 --chunk=1000 --if-empty`. Si el
  build se hizo antes de que existieran, hay que reconstruir (`--build`).

## 3. Arranque

```powershell
docker-compose up --build -d
docker-compose ps
docker-compose logs -f setup
```

`setup` es one-shot: migra y siembra 250.000 facturas. Los servicios `app`,
`worker`, `relay`, `reconciler`, `fastapi` y `contingency-worker` esperan a que
termine (`service_completed_successfully`) y a que MySQL/Redis estén sanos.
FastAPI y el worker de contingencia no arrancan antes de que existan
`signature_requests` y `contingency_invoices`; `setup` solo depende de MySQL y
Redis, así que no hay ciclo.

Puertos del host (configurables por variables de entorno):

| Servicio | Variable | Default | Nota |
| --- | --- | --- | --- |
| MySQL | `MYSQL_HOST_PORT` | `3307` | La MariaDB local usa 3306; por eso 3307 |
| Redis | `REDIS_HOST_PORT` | `6380` | Evita choque con un Redis local |
| Laravel (`app`) | `APP_HTTP_PORT` | `8080` | Solo inspección |
| FastAPI | `FASTAPI_PORT` | `8000` | Endpoint del contrato |
| Mock DIAN | `MOCK_DIAN_PORT` | `8001` | Proveedor simulado |

Dentro de la red Docker se usan siempre `mysql:3306` y `redis:6379`; los puertos
del host solo sirven para inspección con un cliente local.

## 4. Evidencias (comandos del contrato)

```powershell
# 3 procesos de dispatch simultáneos (una terminal por comando)
docker-compose exec app php -d memory_limit=32M artisan invoices:dispatch --batch=500 --json

# Verificación de 250k reclamadas
docker-compose exec app php artisan invoices:verify --expect=250000 --json

# Firma end-to-end (máximo 30 min de espera)
docker-compose exec app php artisan invoices:verify --require-signed --wait=1800

# Métricas
curl http://localhost:8000/metrics      # FastAPI
curl http://localhost:8001/metrics      # Mock DIAN

# Logs por servicio
docker-compose logs -f relay
docker-compose logs -f worker
docker-compose logs -f reconciler
docker-compose logs -f fastapi
docker-compose logs -f contingency-worker
docker-compose logs -f mock-dian
```

## 5. Tests unitarios (sin MySQL ni Redis)

```powershell
docker-compose run --rm --no-deps fastapi pytest -q
```

Los tests de integración opcionales requieren el stack arriba:

```powershell
docker-compose run --rm -e RUN_INTEGRATION=1 fastapi pytest -q tests/test_integration_optional.py
```

## 6. Pruebas de caos

```powershell
# Redis 15 s
docker stop <redis-container>
# esperar 15 s
docker start <redis-container>

# FastAPI
docker kill <fastapi-container>
docker start <fastapi-container>

# Estado final
docker-compose exec app php artisan invoices:verify --expect=250000 --require-signed --wait=600
```

El relay absorbe la caída de Redis con el outbox MySQL; el worker de
contingencia sigue consultando MySQL aunque Redis esté caído; los jobs
reintentan cuando FastAPI vuelve.

## 7. Reinicio limpio

```powershell
docker-compose down -v
docker-compose up --build -d
```

`down -v` borra los volúmenes `mysql_data`, `redis_data` y `contingency_data`.
Es destructivo sobre el entorno demo; no afecta a bases locales.

## 8. Rendimiento esperado

El servicio `worker` arranca con **3 réplicas** (`deploy.replicas: 3`), de modo
que `docker-compose ps` debe mostrar tres contenedores `...-worker-1`, `-2` y
`-3`. Compose v2 respeta `deploy.replicas` en `up`; si el runtime lo ignora, el
equivalente es `docker-compose up -d --scale worker=3` (no hay `container_name`).

Con un solo worker, 2.500 llamadas × 0,55 s ya son ~23 min y, con el 25 % de 503
y el 5 % de corrupto/timeout (más reintentos), el total ronda 30–40 min, por
encima de `--wait=1800`. Con tres workers el cuello de botella pasa a ser el
token bucket de FastAPI (18 req/s), que sigue acotando la presión sobre el
proveedor. Los tres procesos de `invoices:dispatch` son independientes de esta
decisión.

El job Laravel pasa a `$timeout=180` (REV-LAR-010) y el worker arranca con
`--timeout=180`; `REDIS_QUEUE_RETRY_AFTER=240` se mantiene por encima para no
reintentar jobs aún vivos. Con `--batch=500` el job procesa 5 sub-lotes de 100:
el peor caso por sub-lote (5 intentos × 2 s + backoff ≈ 15 s) da ~75 s, que cabe
en 180 s. Con `--batch=1000` serían 10 sub-lotes (~150 s) y podría excederlo con
latencia y escritura; 500 es el valor por defecto y el usado en la evidencia.

## 9. Solución de problemas

- **`setup` falla con "There are no commands defined"**: las migraciones o los
  comandos Laravel aún no existen en la imagen. Reconstruir con `--build`.
- **MySQL no arranca / puerto ocupado**: cambiar `MYSQL_HOST_PORT` (por defecto
  3307) o detener el servicio local que use ese puerto.
- **`SQLSTATE[HY000] [2054]` al conectar**: MySQL 8.0 usa
  `caching_sha2_password`; el contenedor Python instala `cryptography` para
  aiomysql. Si se cambia la imagen, mantener esa dependencia.
- **`fastapi` unhealthy**: revisar `docker-compose logs fastapi`; `/health`
  devuelve 503 si MySQL no responde.
- **`contingency-worker` unhealthy**: el healthcheck lee
  `/tmp/contingency-worker.heartbeat`; si no se actualiza en 60 s, revisar sus
  logs (¿MySQL caído? ¿payload inválido?).
- **Permisos en `/data`**: el volumen se inicializa con el dueño de la imagen
  (`appuser`). Si se reutiliza un volumen antiguo, `docker-compose down -v`.
- **APP_KEY**: la del compose decodifica a 32 bytes exactos
  (`demo-invoices-app-key-32-bytes!!`); es demo y no debe usarse en producción.
  El Dockerfile usa la misma para `composer install` (el runtime la sobrescribe).

## 10. Decisiones del entorno

- `mysql:8.0` con `--transaction-isolation=READ-COMMITTED`,
  `--max-connections=300` y `--innodb-buffer-pool-size=256M`.
- `redis:7` con AOF (`appendonly yes`).
- `QUEUE_CONNECTION=redis`, cola `signing`, `REDIS_QUEUE_RETRY_AFTER=240` (mayor
  que el `--timeout=180` del job para no reintentar jobs aún vivos).
- `worker` con `deploy.replicas: 3` para la fase de firma; `docker-compose ps`
  debe listar tres workers.
- `APP_KEY` demo de exactamente 32 bytes
  (`demo-invoices-app-key-32-bytes!!`); el Dockerfile define la misma para el
  build de Composer y el compose la sobrescribe en runtime.
- `CACHE_STORE=array`, `SESSION_DRIVER=array`, `LOG_CHANNEL=stderr`.
- FastAPI y mock con un único worker de uvicorn (contrato).
- El servicio `app` ejecuta `php artisan serve` con `PHP_CLI_SERVER_WORKERS=4`;
  es un servidor de desarrollo para la demo, no producción.

## 11. Base de pruebas Laravel (`mysql-test`)

Servicio MySQL 8.0 aislado para que el usuario ejecute los tests de Laravel sin
tocar la base `invoices` de la demo. No está en las dependencias de `app`,
`worker`, `relay`, `reconciler`, `fastapi` ni `setup`: solo arranca cuando se
pide.

```powershell
docker-compose up -d mysql-test
docker-compose ps mysql-test

# Tests en un contenedor one-off: no arranca ni siembra la demo.
docker-compose run --rm --no-deps `
  -e DB_CONNECTION=mysql `
  -e DB_HOST=mysql-test `
  -e DB_PORT=3306 `
  -e DB_DATABASE=estupendo-test `
  -e DB_USERNAME=root `
  -e DB_PASSWORD= `
  app php artisan test
```

Si la demo ya está arriba, el equivalente sin contenedor nuevo es
`docker-compose exec` con los mismos `-e`. El contenedor one-off requiere la
imagen PHP construida (`docker-compose build app` si aún no existe).

- **Aislamiento:** otro contenedor, otro volumen (`mysql_test_data`) y otro
  puerto de host (`MYSQL_TEST_HOST_PORT`, `3308` por defecto). La base
  `invoices` y sus 250.000 filas no se tocan: los tests apuntan a
  `estupendo-test`.
- **MySQL 8.0 obligatorio** por `SELECT ... FOR UPDATE SKIP LOCKED`; la MariaDB
  10.4 local no sirve para estos tests.
- **Credenciales demo:** root sin contraseña (`MYSQL_ALLOW_EMPTY_PASSWORD=yes`)
  y `MYSQL_ROOT_HOST=%` para que el contenedor `app` conecte por la red Docker.
- **No es la base TEST registrada de la política de seguridad:** es una base
  demo desechable del compose; no se registra en
  `seguridad/bases-de-datos/test-database.md` ni se usa para operaciones
  destructivas fuera de este entorno.
- Para limpiar solo la base de test: `docker-compose rm -sf mysql-test` y
  `docker volume rm <proyecto>_mysql_test_data`; `docker-compose down -v`
  borra también los volúmenes de la demo.

## 12. Perfil TEST en el contenedor `app` (`.env.TEST`)

El wrapper `bin/test-db.php` se ejecuta dentro de `app` y carga `.env.TEST`.
Como `.dockerignore` excluye `.env.*`, el archivo no se hornea en la imagen: se
monta en **solo lectura** únicamente en el servicio `app`.

Antes de `docker-compose up`:

1. Crea `.env.TEST` en la raíz del proyecto (junto al `docker-compose.yml`).
   Debe apuntar a la base TEST verificada que uses para el wrapper, nunca a
   `invoices`, y no debe contener secretos reales (credenciales demo/test). No
   se versiona. Si el archivo no existe al arrancar, Docker crea un directorio
   en su lugar; créalo primero.
2. Asegúrate de que existen `bin/test-db.php` y
   `database/seeders/TestDatabaseSeeder.php` (son código, no secretos). Se
   copian a la imagen en el build; si los creaste después, reconstruye:
   `docker-compose up -d --build app`.

Montaje (solo en `app`):

```yaml
    volumes:
      - ./.env.TEST:/var/www/html/.env.TEST:ro
```

- `setup`, `worker`, `relay`, `reconciler`, `fastapi` y el resto de servicios
  **no** reciben este montaje.
- `:ro` impide que el contenedor modifique el archivo del host.
- Es un archivo de perfil TEST, sin secretos reales; la base `invoices` y sus
  250.000 filas no se tocan.
- La plantilla de variables de TEST está en `seguridad/frameworks/laravel.md`
  (sección 2); no copies secretos a la imagen ni al repositorio.
