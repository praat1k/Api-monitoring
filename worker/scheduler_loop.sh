#!/usr/bin/env bash
set -u
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
PHP_BIN="$PROJECT_DIR/healthalpha tools/php/bin/php"
LOG_FILE="$PROJECT_DIR/storage/logs/worker.log"

echo "[$(date)] HealthAlpha Scheduler Loop started (60s interval)" >> "$LOG_FILE"
while true; do
  "$PHP_BIN" "$SCRIPT_DIR/monitor_runner.php" >> "$LOG_FILE" 2>&1
  sleep 60
done
