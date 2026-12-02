-- Alternativa manual a `php artisan invoices:seed`.
--
-- NO se ejecuta desde el agente ni forma parte del arranque de Docker.
-- Requiere que las migraciones de `app/Database/Migrations` ya se hayan
-- aplicado y que `invoices` esté vacía. Si se ejecuta sobre una tabla con
-- filas, la clave única uq_invoices_number hará fallar el INSERT.
--
-- Uso (ejecutado manualmente por el usuario contra la base demo MySQL 8.0):
--   mysql -h 127.0.0.1 -P 3306 -u invoices -pinvoices invoices < app/Database/Sql/generate_invoices.sql
--
-- MySQL 8.0 limita las CTE recursivas a 1000 filas por defecto; esta sesión
-- eleva el límite solo para esta conexión.

SET SESSION cte_max_recursion_depth = 300000;

INSERT INTO invoices (
    invoice_number,
    customer_tax_id,
    amount,
    currency,
    issued_at,
    status,
    dispatch_count
)
WITH RECURSIVE seq (n) AS (
    SELECT 1
    UNION ALL
    SELECT n + 1 FROM seq WHERE n < 250000
)
SELECT
    CONCAT('INV-2026-', LPAD(n, 9, '0')),
    CONCAT('NIT-', LPAD((n % 900000000) + 100000000, 9, '0')),
    CAST(1000 + ((n % 90000000) / 100) AS DECIMAL(15, 2)),
    'COP',
    TIMESTAMP('2026-01-01 00:00:00') + INTERVAL (n % 31536000) SECOND,
    'pending',
    0
FROM seq;
