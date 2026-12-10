#!/bin/bash
# Runs once, when the MySQL data volume is first created. Accounts are limited to the private network.
set -euo pipefail
mysql -uroot -p"$MYSQL_ROOT_PASSWORD" <<SQL
CREATE USER 'dso_migrator'@'10.0.47.%' IDENTIFIED BY '${DB_MIGRATION_PASSWORD}';
GRANT ALL PRIVILEGES ON dso.* TO 'dso_migrator'@'10.0.47.%' WITH GRANT OPTION;
-- dso_app starts with no rights; "php artisan dso:db:grant" gives it only what the API needs.
CREATE USER 'dso_app'@'10.0.47.%' IDENTIFIED BY '${DB_PASSWORD}';
FLUSH PRIVILEGES;
SQL
