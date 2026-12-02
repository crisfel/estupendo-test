# Comandos de ejecución y evidencias

> Estos comandos se ejecutan en la máquina del candidato. No inventes salidas: guarda las salidas reales en los archivos indicados.
>
> Entorno: Windows + Docker Desktop + PowerShell. Si tu instalación no tiene `docker-compose`, usa `docker compose` (equivalente). El reto pide `docker-compose up --build`.

## 0. Copiar los archivos raíz (una vez)

Desde la raíz del proyecto:

```powershell
Copy-Item app\Docker\docker-compose.root.yml docker-compose.yml -Force
Copy-Item app\Docker\dockerignore.root .dockerignore -Force
Copy-Item docs\ENTREGA\README.md README.md -Force
New-Item -ItemType Directory -Force docs\evidencias | Out-Null
```

El `README.md` raíz es el informe técnico que se entrega. El original de Laravel se reemplaza; el proyecto no lo necesita.

## 1. Levantar todo

```powershell
docker-compose up --build -d
docker-compose ps
```

Con el compose actual, `worker` tiene `deploy.replicas: 3`; `docker-compose ps` debe mostrar tres workers. Si tu runtime ignora `deploy`, ejecuta `docker-compose up --build -d --scale worker=3`.

Espera a que `setup` termine con código 0:

```powershell
docker-compose logs -f setup
```

El `setup` ejecuta migraciones y `invoices:seed --count=250000 --if-empty`. Si la base ya tiene datos, no vuelve a sembrar. Para una corrida limpia, borra el volumen (destructivo, solo entorno demo):

```powershell
docker-compose down -v
docker-compose up --build -d
```

## 1.5. Smoke de build y pruebas unitarias

Ejecuta esto mientras termina la revisión; no requiere las 250k todavía:

```powershell
docker-compose exec app php artisan list | Select-String "invoices:"
docker-compose exec app php artisan test --testsuite=Unit
docker-compose exec app php artisan test --testsuite=Feature
docker-compose run --rm --no-deps fastapi python -m compileall -q app tests
docker-compose run --rm --no-deps fastapi pytest -q
docker-compose exec -e RUN_MYSQL_INTEGRATION=1 app vendor/bin/phpunit -c tests/phpunit.integration.xml
```

La última línea es la suite MySQL real: usa la base demo y `DatabaseTransactions`, así que no debe dejar datos. Ejecútala con el stack arriba y después del `setup`.

Guarda las salidas en `docs\evidencias\` con `Tee-Object` si quieres conservarlas. Si algo falla, pégame el error completo antes de continuar; no lo ocultes ni cambies la prueba para que pase.

## 2. Línea base

```powershell
docker-compose exec mysql mysql -uinvoices -pinvoices invoices -e "SELECT status, COUNT(*) AS total FROM invoices GROUP BY status;"
docker-compose exec app php artisan invoices:verify --expect=250000 --json
```

Guarda la salida en `docs\evidencias\00-linea-base.txt`.

## 3. Prueba de concurrencia: 3 procesos simultáneos

Abre **tres terminales PowerShell** en la raíz. Ejecuta el mismo comando en las tres, lo más cerca posible en el tiempo:

```powershell
docker-compose exec app php -d memory_limit=32M artisan invoices:dispatch --batch=500 --json
```

Cada proceso imprime una línea JSON con `claimed`, `queries`, `elapsed_ms`, `peak_memory_bytes`, `deadlock_retries`, `final_pending`.

Guarda cada salida:

```powershell
# Terminal 1
docker-compose exec app php -d memory_limit=32M artisan invoices:dispatch --batch=500 --json | Tee-Object docs\evidencias\dispatch-1.json
# Terminal 2
docker-compose exec app php -d memory_limit=32M artisan invoices:dispatch --batch=500 --json | Tee-Object docs\evidencias\dispatch-2.json
# Terminal 3
docker-compose exec app php -d memory_limit=32M artisan invoices:dispatch --batch=500 --json | Tee-Object docs\evidencias\dispatch-3.json
```

Nota: `Tee-Object` escribe el archivo; ejecútalo tú. Si prefieres no usarlo, copia la salida manualmente.

## 4. Verificación de cero duplicados y SQL

```powershell
docker-compose exec app php artisan invoices:verify --expect=250000 --json | Tee-Object docs\evidencias\verify-dispatch.json
```

```powershell
docker-compose exec mysql mysql -uinvoices -pinvoices invoices -e "SELECT COUNT(*) AS total, COUNT(DISTINCT invoice_number) AS distinct_numbers, SUM(dispatch_count) AS total_dispatches, MAX(dispatch_count) AS max_dispatches, SUM(status='pending') AS pending, SUM(status='queued') AS queued, SUM(status='processing') AS processing, SUM(status='signed') AS signed, SUM(status='failed') AS failed, SUM(status='dead_letter') AS dead_letter FROM invoices;"
```

```powershell
docker-compose exec mysql mysql -uinvoices -pinvoices invoices -e "SELECT COUNT(*) AS outbox_rows, COUNT(DISTINCT invoice_id) AS distinct_invoices FROM dispatch_outbox;"
docker-compose exec mysql mysql -uinvoices -pinvoices invoices -e "SELECT COUNT(*) AS duplicate_outbox FROM (SELECT invoice_id FROM dispatch_outbox GROUP BY invoice_id HAVING COUNT(*) > 1) d;"
```

Guarda las salidas en `docs\evidencias\verify-dispatch.txt` y `docs\evidencias\verify-sql.txt`.

## 5. Firma end-to-end de las 250.000

Espera a que termine el pipeline. El comando siguiente bloquea hasta que las 250k estén firmadas o venza el tiempo:

```powershell
docker-compose exec app php artisan invoices:verify --expect=250000 --require-signed --wait=1800 --json | Tee-Object docs\evidencias\verify-final.json
```

Métricas del proveedor y de FastAPI:

```powershell
Invoke-RestMethod http://localhost:8001/metrics | ConvertTo-Json -Depth 5 | Tee-Object docs\evidencias\mock-metrics-final.json
Invoke-RestMethod http://localhost:8000/metrics | ConvertTo-Json -Depth 5 | Tee-Object docs\evidencias\fastapi-metrics-final.json
```

## 6. Idempotencia: 5 peticiones simultáneas de la misma factura

Usa un `invoice_id` sintético que no exista en `invoices` (no interfiere con las 250k). El mock debe recibir **una sola clave única y una sola firma**; puede recibir reintentos por 503, corrupción o timeout. Las otras peticiones devuelven el resultado original.

```powershell
$body = '{"batch_id":"3f1c2b4a-9d2e-4c1a-8b7a-1c2d3e4f5a6b","invoices":[{"invoice_id":999000001,"invoice_number":"IDEM-0001","customer_tax_id":"NIT-999","amount":"100.00","currency":"COP","issued_at":"2026-12-01T00:00:00Z"}]}'
$before = Invoke-RestMethod -Uri http://localhost:8001/metrics
$jobs = 1..5 | ForEach-Object {
  Start-Job -ScriptBlock {
    param($b)
    Invoke-RestMethod -Uri http://localhost:8000/api/v1/sign-invoice -Method Post -Body $b -ContentType 'application/json' -TimeoutSec 60
  } -ArgumentList $body
}
$results = $jobs | Wait-Job | Receive-Job
$jobs | Remove-Job
$after = Invoke-RestMethod -Uri http://localhost:8001/metrics
$before | ConvertTo-Json -Depth 5 | Tee-Object docs\evidencias\idem-mock-before.json
$results | ConvertTo-Json -Depth 10 | Tee-Object docs\evidencias\idem-results.json
$after | ConvertTo-Json -Depth 5 | Tee-Object docs\evidencias\idem-mock-after.json
```

Comprueba que `unique_keys` aumentó exactamente en 1 (una sola clave/firma del lote) y que todas las respuestas usaron el mismo `batch_id`. `requests` puede ser ≥1 porque el mock también cuenta los reintentos 503/corruptos/timeout. Las respuestas pueden ser `200 signed` o `202` si el ganador tarda más de 10 s; en ese caso, reintenta las pendientes y verifica que la firma no se duplica.

## 7. Caos 1: Redis detenido 15 segundos

Con el pipeline de firma en curso (los workers y el relay están procesando):

```powershell
docker-compose stop redis
Start-Sleep -Seconds 15
docker-compose start redis
```

Captura el estado del outbox durante la caída (MySQL sigue arriba):

```powershell
docker-compose exec mysql mysql -uinvoices -pinvoices invoices -e "SELECT status, COUNT(*) AS total FROM dispatch_outbox GROUP BY status;"
```

Logs:

```powershell
docker-compose logs --no-color --timestamps --since 10m relay reconciler worker fastapi contingency-worker | Tee-Object docs\evidencias\caos-redis.log
```

Al volver Redis, espera la reconciliación y ejecuta la verificación final:

```powershell
docker-compose exec app php artisan invoices:verify --expect=250000 --require-signed --wait=1800 --json | Tee-Object docs\evidencias\verify-post-redis.json
```

La evidencia debe mostrar: el comando de Laravel no se detuvo por excepción no controlada; el outbox/contingencia absorbió las facturas; al volver Redis se reconciliaron; 0 pérdidas.

## 8. Caos 2: matar FastAPI

Con el pipeline en curso:

```powershell
docker kill (docker-compose ps -q fastapi)
Start-Sleep -Seconds 10
docker-compose start fastapi
```

Logs:

```powershell
docker-compose logs --no-color --timestamps --since 10m worker relay reconciler fastapi | Tee-Object docs\evidencias\caos-fastapi.log
```

Verificación final:

```powershell
docker-compose exec app php artisan invoices:verify --expect=250000 --require-signed --wait=1800 --json | Tee-Object docs\evidencias\verify-post-fastapi.json
```

La evidencia debe mostrar: los jobs reintentaron, las facturas "en el aire" se recuperaron, no hubo doble firma y no se perdió ninguna.

## 9. Recuperación de `processing` atascado (demostración)

Antes del dispatch, o sobre una factura de prueba, marca una fila como `processing` antigua y ejecuta la recuperación:

```powershell
docker-compose exec mysql mysql -uinvoices -pinvoices invoices -e "UPDATE invoices SET status='processing', processing_started_at=NOW(3) - INTERVAL 10 MINUTE WHERE id=1;"
docker-compose exec app php artisan invoices:recover-stale --timeout=300
docker-compose exec mysql mysql -uinvoices -pinvoices invoices -e "SELECT id, status, processing_started_at FROM invoices WHERE id=1;"
```

Si lo haces después de la corrida, devuelve la fila a `pending` para no alterar los conteos finales:

```powershell
docker-compose exec mysql mysql -uinvoices -pinvoices invoices -e "UPDATE invoices SET status='pending', processing_started_at=NULL WHERE id=1;"
```

Guarda la salida en `docs\evidencias\recover-stale.txt`.

## 10. Capturas de pantalla opcionales

Guarda en `docs\evidencias\`:

1. `01-docker-ps.png`: `docker-compose ps` con todos los contenedores.
2. `02-docker-stats.png`: `docker stats --no-stream`.
3. `03-dispatch-terminales.png`: las tres terminales con la salida del dispatch.
4. `04-verify-sql.png`: la consulta SQL final con los conteos.
5. `05-mock-metrics.png`: métricas del mock antes/después de idempotencia.
6. `06-caos-redis.png`: logs/estado durante y después del `docker stop redis`.
7. `07-caos-fastapi.png`: logs/estado durante y después del `docker kill fastapi`.
8. `08-final-signed.png`: `invoices:verify --require-signed` con 250k.

## 11. Cierre de evidencias

- El `README.md` raíz es la guía final y ya contiene los resultados de la corrida y las evidencias en `docs/evidencias/`.
- `docs/ENTREGA/README.md` es el informe de diseño y apunta al README raíz; no copies ese informe sobre el README raíz.
- No pegues credenciales, tokens ni datos personales. Las credenciales de la demo son locales (`invoices/invoices`).
- Crea el repositorio GitHub o el `.zip`; no incluyas `.env`, `vendor/` ni volúmenes. El `.gitignore` de Laravel ya excluye `.env` y `vendor/`.
- Git y la publicación del repositorio los hace el autor de la entrega.

## 12. Troubleshooting

- **`setup` falla**: revisa `docker-compose logs setup`; confirma que MySQL está sano y que las migraciones están en `app/Database/Migrations`.
- **Comandos no encontrados**: el `InvoiceServiceProvider` debe estar registrado por `AppServiceProvider`; verifica `docker-compose exec app php artisan list | Select-String invoices`.
- **`SKIP LOCKED` no soportado**: estás usando MariaDB o MySQL < 8.0. La demo exige MySQL 8.0.
- **Puertos ocupados**: cambia `MYSQL_HOST_PORT`, `REDIS_HOST_PORT`, `APP_HTTP_PORT`, `FASTAPI_PORT` o `MOCK_DIAN_PORT` en el compose, o detén el servicio que ocupa el puerto. Por defecto el host usa MySQL 3307 y Redis 6380 para no chocar con servicios locales.
- **El pipeline no termina**: revisa `worker`, `relay`, `reconciler`, `fastapi`, `mock-dian`, `contingency-worker`; `invoices:verify --wait` reporta el estado.
- **Redis caído**: el relay debe loguear `redis_unavailable` y el outbox debe conservar `pending`; no borres el volumen de MySQL.
- **FastAPI caído**: los jobs reintentan; no borres `signature_requests` ni `contingency_invoices`; el worker de contingencia reintenta.
- **Memoria**: si el dispatch se acerca a 32M, usa `--batch=250`; no eleves el límite. Reporta el pico real.
