# Litoral Web

Código web del POS Litoral (PHP) — login local/web, dashboard, ABMs, facturación, stock, ARCA, MP in-app.

## Entrada

- Local: `loginLitoral.php` (config fuera del webroot: `litoral_config.php`)
- Web multi-empresa: `loginLitoralWeb.php` (config: `litoral_web_config.php` fuera del webroot)

## Requisitos fuera de este repo

- PHP + SQL Server (ODBC/sqlsrv)
- `litoral_vendor` (PDF/QR, Composer) junto al webroot
- Configs y certificados **no** van en git (ver `.gitignore`)

## Nota

Este repositorio no incluye portal de pagos Mercado Pago, Coscal/Cooplus producto, ni dumps/logs/secretos.
