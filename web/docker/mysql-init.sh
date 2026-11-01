#!/bin/sh
# Databases of the test suite, created once with the data volume: the migrated
# one, and an empty one for the tests that build their own tables.
set -e
mysql -uroot -p"$MYSQL_ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS \`${MYSQL_DATABASE}_test\`;
CREATE DATABASE IF NOT EXISTS \`${MYSQL_DATABASE}_test_scratch\`;
GRANT ALL ON \`${MYSQL_DATABASE}_test\`.* TO '${MYSQL_USER}'@'%';
GRANT ALL ON \`${MYSQL_DATABASE}_test_scratch\`.* TO '${MYSQL_USER}'@'%';
SQL
