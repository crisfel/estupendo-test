#requires -Version 5.1

# Runner de evidencias para TECH-250K-001.
# Uso: powershell -ExecutionPolicy Bypass -File tests\run-laravel-tests.ps1
#
# Requiere Docker Compose con los servicios del proyecto ya levantados.
#
# IMPORTANTE:
# - Las pruebas usan la base demo separada `estupendo-test` en el servicio
#   `mysql-test` (root sin password, credencial demo local).
# - La base `invoices` de la demo de 250k NO se toca.
# - `mysql-test` puede tardar en estar sano por el healthcheck. Si `migrate`
#   falla, espera y vuelve a ejecutar el script: es idempotente y no usa
#   migrate:fresh ni destruye datos existentes.
# - No contiene credenciales reales ni ejecuta PHP fuera de Docker.

$ErrorActionPreference = 'Continue'

$projectRoot = Split-Path -Parent $PSScriptRoot
Set-Location -LiteralPath $projectRoot

New-Item -ItemType Directory -Force -Path 'docs\evidencias' | Out-Null

$migrateOutput = Join-Path $projectRoot 'docs\evidencias\laravel-test-migrate.txt'
$unitFeatureOutput = Join-Path $projectRoot 'docs\evidencias\laravel-unit-feature.txt'
$integrationOutput = Join-Path $projectRoot 'docs\evidencias\laravel-integration.txt'

# Overrides de conexión para la base demo de pruebas; nunca la base `invoices`.
$testEnv = @(
    '-e', 'DB_CONNECTION=mysql',
    '-e', 'DB_HOST=mysql-test',
    '-e', 'DB_PORT=3306',
    '-e', 'DB_DATABASE=estupendo-test',
    '-e', 'DB_USERNAME=root',
    '-e', 'DB_PASSWORD='
)

Write-Host 'Arrancando el servicio mysql-test...'
docker-compose up -d mysql-test
$mysqlTestUpExitCode = $LASTEXITCODE
if ($null -eq $mysqlTestUpExitCode) {
    $mysqlTestUpExitCode = 1
}
Write-Host 'Comprueba con "docker-compose ps" que mysql-test está healthy antes de continuar.'
Write-Host 'Si migrate falla por el healthcheck, espera y vuelve a ejecutar este script.'

Write-Host 'Ejecutando migrate sobre estupendo-test...'
docker-compose exec -T @testEnv app php artisan migrate --force *> $migrateOutput
$migrateExitCode = $LASTEXITCODE
if ($null -eq $migrateExitCode) {
    $migrateExitCode = 1
}

Write-Host 'Ejecutando suite Unit/Feature sobre estupendo-test...'
docker-compose exec -T @testEnv app php artisan test --stop-on-failure *> $unitFeatureOutput
$unitFeatureExitCode = $LASTEXITCODE
if ($null -eq $unitFeatureExitCode) {
    $unitFeatureExitCode = 1
}

Write-Host 'Ejecutando integración MySQL sobre estupendo-test...'
docker-compose exec -T @testEnv -e RUN_MYSQL_INTEGRATION=1 app vendor/bin/phpunit -c tests/phpunit.integration.xml *> $integrationOutput
$integrationExitCode = $LASTEXITCODE
if ($null -eq $integrationExitCode) {
    $integrationExitCode = 1
}

Write-Host ''
Write-Host '=== Resumen de pruebas ==='
Write-Host ("mysql-test up: exit {0}" -f $mysqlTestUpExitCode)
Write-Host ("Migrate:       {0} (exit {1})" -f $migrateOutput, $migrateExitCode)
Write-Host ("Unit/Feature:  {0} (exit {1})" -f $unitFeatureOutput, $unitFeatureExitCode)
Write-Host ("Integración:   {0} (exit {1})" -f $integrationOutput, $integrationExitCode)

if ($migrateExitCode -ne 0 -or $unitFeatureExitCode -ne 0 -or $integrationExitCode -ne 0) {
    Write-Host 'Resultado: hay fallos. Revisar los archivos de evidencia.'
    exit 1
}

Write-Host 'Resultado: migrate y ambas suites terminaron con exit 0.'
exit 0
