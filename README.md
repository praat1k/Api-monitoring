# HealthAlpha API Monitoring & Testing Platform

Web-Based Automated API Health Observability, Synthetic Endpoint Testing, SLA Analytics & Incident Alerting System (**SRS v1.0 — HA-SRS-APIMON-2026-01**).

## Quick Start
1. Audit all installed tools:
   ```bash
   "./healthalpha tools/check_tools.sh"
   ```
2. Start MySQL 8.0, PHP-FPM, Apache 2.4 (`127.0.0.1:8080`), and the 60s Monitor Worker:
   ```bash
   "./healthalpha tools/start_platform.sh"
   ```
3. Open **http://127.0.0.1:8080** in your browser.

## Default Demo RBAC Accounts (Password: `HealthAlpha@2026`)
- **Super Admin**: `admin@healthalpha.in`
- **Developer / Architect**: `dev@healthalpha.in`
- **QA / Test Engineer**: `qa@healthalpha.in`
- **DevOps / SRE**: `sre@healthalpha.in`
- **Viewer / Stakeholder**: `viewer@healthalpha.in`

## Cron / Task Scheduler
To run via system cron (every minute + nightly cleanup):
```cron
* * * * * "/Users/apple/Desktop/API Monitoring & Testing Platform/healthalpha tools/php/bin/php" "/Users/apple/Desktop/API Monitoring & Testing Platform/worker/monitor_runner.php" >> "/Users/apple/Desktop/API Monitoring & Testing Platform/storage/logs/worker.log" 2>&1
0 2 * * * "/Users/apple/Desktop/API Monitoring & Testing Platform/healthalpha tools/php/bin/php" "/Users/apple/Desktop/API Monitoring & Testing Platform/worker/cleanup_runner.php" >> "/Users/apple/Desktop/API Monitoring & Testing Platform/storage/logs/cleanup.log" 2>&1
```
