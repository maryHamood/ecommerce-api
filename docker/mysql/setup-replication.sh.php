#!/bin/sh
set -e

# إنشاء مستخدم النسخ على الأساسي (آمن للتكرار)
mysql -h 172.25.0.10 -uroot -p"$DB_ROOT_PASSWORD" -e "
CREATE USER IF NOT EXISTS 'repl'@'%' IDENTIFIED WITH mysql_native_password BY 'repl_pass';
GRANT REPLICATION SLAVE ON *.* TO 'repl'@'%';
FLUSH PRIVILEGES;"

# إذا الـ Replication شغال أصلاً لا نفعل شيئاً
STATUS=$(mysql -h 172.25.0.12 -uroot -p"$DB_ROOT_PASSWORD" -e "SHOW REPLICA STATUS\G" | grep -c "Replica_IO_Running: Yes" || true)
if [ "$STATUS" -eq 1 ]; then
echo "Replication already running."
exit 0
fi

mysql -h 172.25.0.12 -uroot -p"$DB_ROOT_PASSWORD" -e "
CHANGE REPLICATION SOURCE TO
SOURCE_HOST='172.25.0.10',
SOURCE_USER='repl',
SOURCE_PASSWORD='repl_pass',
SOURCE_AUTO_POSITION=1,
GET_SOURCE_PUBLIC_KEY=1;
START REPLICA;"
echo "Replication configured."
