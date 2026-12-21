#!/usr/bin/env bash

set -euo pipefail

plugin_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
project_dir=$(cd "$plugin_dir/../.." && pwd)
cd "$project_dir"

test_db="blitz_test_$(openssl rand -hex 6)"
test "${#test_db}" -eq 23
mysql() {
    ddev exec --service db --raw -- mysql --user=root --password=root "$@"
}

mysql --execute="CREATE DATABASE $test_db CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
trap 'mysql --execute="DROP DATABASE $test_db"' EXIT
mysql --execute="GRANT ALL PRIVILEGES ON $test_db.* TO 'db'@'%'"

run() {
    ddev exec --raw -- env APP_ENV=testing DB_CONNECTION=mysql DB_DATABASE="$test_db" CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync BLITZ_TEST_REDIS_HOST="${BLITZ_TEST_REDIS_HOST:-}" php "$@"
}
run plugins/craft-blitz/tests/Native/bootstrap-database.php
run vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php plugins/craft-blitz/tests/Native "$@"
