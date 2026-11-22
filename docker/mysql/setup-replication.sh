#!/bin/sh
set -e

echo "Waiting for databases..."
until mysqladmin ping -h db -uroot -p"$DB_ROOT_PASSWORD" --silent; do sleep 2; done
until mysqladmin ping -h db_replica -uroot -p"$DB_ROOT_PASSWORD" --silent; do sleep 2; done

mysql -h db -uroot -p"$DB_ROOT_PASSWORD" -e "CREATE USER IF NOT EXISTS 'repl'@'%' IDENTIFIED WITH mysql_native_password BY 'repl_pass'; GRANT REPLICATION SLAVE ON *.* TO 'repl'@'%'; FLUSH PRIVILEGES;"

RUNNING=$(mysql -h db_replica -uroot -p"$DB_ROOT_PASSWORD" -e "SHOW REPLICA STATUS\G" | grep -Ec "Replica_(IO|SQL)_Running: Yes" || true)
if [ "$RUNNING" -ge 2 ]; then
  echo "Replication already configured and running."
  exit 0
fi

mysql -h db_replica -uroot -p"$DB_ROOT_PASSWORD" -e "STOP REPLICA; CHANGE REPLICATION SOURCE TO SOURCE_HOST='db', SOURCE_USER='repl', SOURCE_PASSWORD='repl_pass', SOURCE_AUTO_POSITION=1, SOURCE_CONNECT_RETRY=5, GET_SOURCE_PUBLIC_KEY=1; START REPLICA;"
echo "Replication configured."