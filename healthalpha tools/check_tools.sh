#!/usr/bin/env bash
set -u
TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$TOOLS_DIR")"

echo "================================================================="
echo " HealthAlpha API Monitoring & Testing Platform - Tools Audit"
echo "================================================================="
printf "%-24s %-12s %s\n" "Tool / Dependency" "Status" "Version / Location"
echo "-----------------------------------------------------------------"

check_bin() {
  local label="$1"
  local bin="$2"
  local vcmd="$3"
  if [ -x "$bin" ] || command -v "$bin" >/dev/null 2>&1; then
    local ver
    ver=$(eval "$vcmd" 2>/dev/null | head -n 1)
    printf "%-24s %-12s %s\n" "$label" "INSTALLED" "$ver"
  else
    printf "%-24s %-12s %s\n" "$label" "MISSING" "-"
  fi
}

check_bin "PHP 8.2+ (CLI)" "$TOOLS_DIR/php/bin/php" "\"$TOOLS_DIR/php/bin/php\" -v"
check_bin "PHP-FPM" "$TOOLS_DIR/php/bin/php-fpm" "\"$TOOLS_DIR/php/bin/php-fpm\" -v"
check_bin "MySQL 8.0 Server" "$TOOLS_DIR/mysql/bin/mysqld" "\"$TOOLS_DIR/mysql/bin/mysqld\" --version"
check_bin "MySQL Client" "$TOOLS_DIR/mysql/bin/mysql" "\"$TOOLS_DIR/mysql/bin/mysql\" --version"
check_bin "Apache 2.4 (httpd)" "/usr/local/opt/httpd/bin/httpd" "/usr/local/opt/httpd/bin/httpd -v"
check_bin "Composer" "$TOOLS_DIR/composer.phar" "\"$TOOLS_DIR/php/bin/php\" \"$TOOLS_DIR/composer.phar\" --version"
check_bin "System cURL" "/usr/local/opt/curl/bin/curl" "/usr/local/opt/curl/bin/curl --version"
check_bin "System OpenSSL" "/usr/local/opt/openssl/bin/openssl" "/usr/local/opt/openssl/bin/openssl version"
check_bin "Git" "git" "git --version"

echo "-----------------------------------------------------------------"
echo "PHP Required Extensions:"
"$TOOLS_DIR/php/bin/php" -m | grep -iE '^(pdo_mysql|curl|openssl|json|mbstring|sodium|dom|gd)$' | tr '\n' ' '
echo ""
echo "Composer Packages:"
[ -d "$PROJECT_DIR/vendor/phpmailer/phpmailer" ] && echo "  - PHPMailer: INSTALLED" || echo "  - PHPMailer: MISSING"
[ -d "$PROJECT_DIR/vendor/dompdf/dompdf" ] && echo "  - Dompdf (PDF Reports): INSTALLED" || echo "  - Dompdf: MISSING"
echo "Frontend Libraries ($TOOLS_DIR/frontend-libs):"
ls -1 "$TOOLS_DIR/frontend-libs" | sed 's/^/  - /'
