#!/usr/bin/env bash
set -u
TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$TOOLS_DIR")"

# 1. Start MySQL 8.0.35 if port 3306 is not listening
if lsof -i :3306 -sTCP:LISTEN >/dev/null 2>&1; then
  echo "[OK] MySQL 8.0.35 is already running on port 3306."
else
  nohup "$TOOLS_DIR/mysql/bin/mysqld" --defaults-file="$TOOLS_DIR/mysql/my.cnf" --user="$(whoami)" >/dev/null 2>&1 &
  for _ in $(seq 1 20); do
    if lsof -i :3306 -sTCP:LISTEN >/dev/null 2>&1; then
      break
    fi
    sleep 0.5
  done
  echo "[STARTED] MySQL 8.0.35 on port 3306."
fi

# 2. Start PHP-FPM if port 9000 is not listening
if lsof -i :9000 -sTCP:LISTEN >/dev/null 2>&1; then
  echo "[OK] PHP-FPM is already running on port 9000."
else
  "$TOOLS_DIR/php/bin/php-fpm" -p "$TOOLS_DIR" -y "$TOOLS_DIR/php/php-fpm.conf"
  echo "[STARTED] PHP-FPM on port 9000."
fi

# 3. Start Apache 2.4 if port 8080 is not listening
if lsof -i :8080 -sTCP:LISTEN >/dev/null 2>&1; then
  echo "[OK] Apache 2.4 is already running on port 8080."
else
  /usr/local/opt/httpd/bin/httpd -f "$TOOLS_DIR/apache/httpd.conf"
  echo "[STARTED] Apache 2.4 on port 8080."
fi

# 4. Start Background Synthetic Monitor Scheduler (60s interval)
if pgrep -f "$PROJECT_DIR/worker/scheduler_loop.sh" >/dev/null 2>&1; then
  echo "[OK] Background monitor scheduler is already running."
else
  nohup "$PROJECT_DIR/worker/scheduler_loop.sh" >/dev/null 2>&1 &
  echo $! > "$TOOLS_DIR/logs/scheduler.pid"
  echo "[STARTED] Background monitor scheduler (60s loop)."
fi

echo ""
echo "HealthAlpha Platform is ready at: http://127.0.0.1:8080/"
echo "Public Status Page:               http://127.0.0.1:8080/status/healthalpha-core"
