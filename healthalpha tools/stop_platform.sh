#!/usr/bin/env bash
set -u
TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$TOOLS_DIR")"

pkill -f "$PROJECT_DIR/worker/scheduler_loop.sh" 2>/dev/null || true
rm -f "$TOOLS_DIR/logs/scheduler.pid"

for pidfile in "$TOOLS_DIR/logs/httpd.pid" "$TOOLS_DIR/logs/php-fpm.pid" "$TOOLS_DIR/mysql-data/mysqld.pid"; do
  if [ -f "$pidfile" ]; then
    pid=$(cat "$pidfile" 2>/dev/null || true)
    [ -n "$pid" ] && kill "$pid" 2>/dev/null || true
    rm -f "$pidfile"
  fi
done

# Fallback cleanup for any remaining project processes
pkill -f "$TOOLS_DIR/apache/httpd.conf" 2>/dev/null || true
pkill -f "$TOOLS_DIR/php/php-fpm.conf" 2>/dev/null || true
sleep 1
echo "HealthAlpha Platform stopped."
