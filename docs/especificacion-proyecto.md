# Especificación del proyecto

> Escaneo actualizado: 2026-12-01. Solo tecnologías usadas o configuradas por el proyecto; no herramientas de la máquina. El arquitecto añade, modifica o elimina bloques según corresponda.
>
> Estados: `Solicitado`, `En implementación`, `Usado`, `No detectado`.

## Lenguajes

- PHP
  - Versión: 8.2 (contenedor de la corrida: 8.2.36)
  - Evidencia: `composer.json`; `artisan`; `app/`; salida de PHPUnit de la corrida
  - Estado: Usado
- Python
  - Versión: 3.12 (imagen Docker)
  - Evidencia: `app/Python/requirements.txt`; `app/Python/app/**`; `app/Docker/python/Dockerfile`; 51 pruebas Python y 250.000 firmas en la corrida
  - Estado: Usado

## Frameworks

- Laravel
  - Versión: 12 (`laravel/framework: ^12.0`)
  - Evidencia: `composer.json`; `artisan`; `bootstrap/app.php`; `app/`; `vendor/`
  - Estado: Usado
- FastAPI
  - Versión: rango `>=0.115,<0.120` en `app/Python/requirements.txt`
  - Evidencia: `app/Python/app/main.py`; `app/Python/requirements.txt`; contrato en `docs/contratos/prueba-tecnica-contratos.md`; servicio ejecutado y `250.000` firmas verificadas
  - Estado: Usado

## Bases de datos

- MariaDB
  - Versión: 10.4.32 (registro TEST)
  - Evidencia: `seguridad/bases-de-datos/test-database.md`; base `agents-test-bd`, `127.0.0.1:3306`, conexión `mariadb`
  - Estado: Registrada en TEST; sin conexión activa en esta tarea
- MySQL
  - Versión: 8.0 (imagen `mysql:8.0`)
  - Evidencia: `app/Docker/docker-compose.root.yml`; migraciones `app/Database/Migrations`; 250.000 facturas y firmas verificadas; integración 4 tests/29 aserciones
  - Estado: Usado
- Redis
  - Versión: 7 (imagen `redis:7`)
  - Evidencia: `app/Docker/docker-compose.root.yml`; cola `redis` de Laravel y stream de contingencia; caos Redis con 0 pérdidas
  - Estado: Usado

No se detectaron otras bases de datos activas.
