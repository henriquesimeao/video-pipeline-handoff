#!/bin/bash
# Runs once, on the first start of an empty mysql-data volume (docker-entrypoint-initdb.d).
# The official entrypoint already created ${MYSQL_DATABASE} and ${MYSQL_USER}; this adds the
# testing database (decision 22) and grants the application user every database whose name starts
# with "${MYSQL_DATABASE}_" (per-task databases for parallel agents, decision 33, e.g. video_pipeline_testing_t03).
# Keep this file executable (chmod 755): the entrypoint executes it when the bit is set.
set -euo pipefail

# LIKE pattern with escaped underscores: video_pipeline -> video\_pipeline\_%
PREFIX_PATTERN="${MYSQL_DATABASE//_/\\_}\\_%"

MYSQL_PWD="${MYSQL_ROOT_PASSWORD}" mysql --protocol=socket -uroot <<-EOSQL
    CREATE DATABASE IF NOT EXISTS \`${MYSQL_DATABASE}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE DATABASE IF NOT EXISTS \`${MYSQL_DATABASE}_testing\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    GRANT ALL PRIVILEGES ON \`${MYSQL_DATABASE}\`.* TO '${MYSQL_USER}'@'%';
    GRANT ALL PRIVILEGES ON \`${PREFIX_PATTERN}\`.* TO '${MYSQL_USER}'@'%';
    FLUSH PRIVILEGES;
EOSQL
