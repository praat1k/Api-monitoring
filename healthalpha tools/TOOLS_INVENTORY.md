# HealthAlpha Tools Inventory (`healthalpha tools/`)

This directory stores all runtime tools and verified dependencies required by the **HealthAlpha API Monitoring & Testing Platform (SRS v1.0)**.

## System Tools Verified Installed
- **Apache 2.4.69 (`httpd`)**: `/usr/local/opt/httpd/bin/httpd` (Configured with `mod_rewrite`, `mod_deflate`, `mod_headers`, `mod_proxy_fcgi` in `apache/httpd.conf`)
- **cURL (`8.22.0`) & OpenSSL**: `/usr/local/opt/curl`, `/usr/local/opt/openssl`
- **Git (`2.52.0`)**: `/usr/local/opt/git`

## Tools Installed & Bundled Inside `healthalpha tools/`
- **PHP 8.4.23 (CLI & PHP-FPM)** (`php/bin/php`, `php/bin/php-fpm`): Built with `pdo_mysql`, `curl`, `openssl`, `json`, `mbstring`, `sodium` (Argon2id), `gd`, `dom`.
- **MySQL 8.0.35 Community Server** (`mysql/bin/mysqld`, `mysql/bin/mysql`, `mysql-data/`): InnoDB relational & time-series store.
- **Composer 2.11.4** (`composer.phar`): Installed `phpmailer/phpmailer` (v7.5.0) and `dompdf/dompdf` (v3.1.6) into `vendor/`.
- **Frontend Vendor Libraries** (`frontend-libs/` & `public/assets/vendor/`): Tailwind CSS 3.4, Chart.js 4.4.7, CodeMirror 5.65.18, Lucide Icons 0.469.0.

## Quick Commands
- Audit tools: `./check_tools.sh`
- Start all services: `./start_platform.sh` (serves at `http://127.0.0.1:8080`)
- Stop all services: `./stop_platform.sh`
