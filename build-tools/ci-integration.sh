#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Runs the integration tests in a throw-away Nextcloud container against
# sqlite, pgsql or mysql (MariaDB). Used by CI; works locally as well:
#   composer install && build-tools/ci-integration.sh pgsql
# Needs Docker. Containers and the network are removed afterwards.
set -eu

DB="${1:-sqlite}"
NC_IMAGE="${NC_IMAGE:-nextcloud:34-apache}"
P="faktura-ci-$$"
APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"

cleanup() {
	docker rm -f "$P-nc" "$P-db" "$P-imap" >/dev/null 2>&1 || true
	docker network rm "$P" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker network create "$P" >/dev/null
# IMAP/SMTP test server for the receipt inbox (accepts any login)
docker run -d --name "$P-imap" --network "$P" --network-alias imap greenmail/standalone:2.1.3 >/dev/null
case "$DB" in
	sqlite)
		DB_ENV="-e SQLITE_DATABASE=nextcloud"
		;;
	pgsql)
		docker run -d --name "$P-db" --network "$P" --network-alias db \
			-e POSTGRES_DB=nextcloud -e POSTGRES_USER=nextcloud -e POSTGRES_PASSWORD=nextcloud postgres:17 >/dev/null
		DB_ENV="-e POSTGRES_HOST=db -e POSTGRES_DB=nextcloud -e POSTGRES_USER=nextcloud -e POSTGRES_PASSWORD=nextcloud"
		;;
	mysql)
		docker run -d --name "$P-db" --network "$P" --network-alias db \
			-e MARIADB_DATABASE=nextcloud -e MARIADB_USER=nextcloud -e MARIADB_PASSWORD=nextcloud -e MARIADB_ROOT_PASSWORD=root mariadb:11.4 >/dev/null
		DB_ENV="-e MYSQL_HOST=db -e MYSQL_DATABASE=nextcloud -e MYSQL_USER=nextcloud -e MYSQL_PASSWORD=nextcloud"
		;;
	*)
		echo "usage: $0 sqlite|pgsql|mysql" >&2
		exit 2
		;;
esac

# shellcheck disable=SC2086 # DB_ENV holds several options on purpose
docker run -d --name "$P-nc" --network "$P" $DB_ENV \
	-e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD=admin \
	-v "$APP_DIR:/var/www/html/custom_apps/faktura:ro" "$NC_IMAGE" >/dev/null

# The image installs Nextcloud on first start (the database may need a moment)
i=0
until docker exec -u www-data "$P-nc" php occ status --output=json 2>/dev/null | grep -q '"installed":true'; do
	i=$((i + 1))
	if [ "$i" -gt 90 ]; then
		docker logs "$P-nc" | tail -50
		echo "Nextcloud did not finish installing" >&2
		exit 1
	fi
	sleep 2
done

# "installed" is reported while the entrypoint is still running occ
# commands; with SQLite they would lock the database during the tests.
# Wait until the entrypoint has handed over to Apache.
i=0
until docker exec "$P-nc" sh -c 'grep -qs apache2 /proc/1/cmdline'; do
	i=$((i + 1))
	if [ "$i" -gt 90 ]; then
		docker logs "$P-nc" | tail -50
		echo "Nextcloud entrypoint did not finish" >&2
		exit 1
	fi
	sleep 2
done
# No AJAX cron jobs triggered by requests during the run
docker exec -u www-data "$P-nc" php occ background:cron >/dev/null
if [ "$DB" = sqlite ]; then
	# WAL lets readers and the writer work at the same time
	docker exec -u www-data "$P-nc" php occ config:system:set sqlite.journal_mode --value=WAL >/dev/null
fi
docker exec -u www-data "$P-nc" php occ app:enable faktura
# GreenMail runs in the Docker network, which Nextcloud treats as local
docker exec -u www-data "$P-nc" php occ config:system:set allow_local_remote_servers --value=true --type=boolean >/dev/null

run_tests() {
	docker exec -u www-data -e FAKTURA_TEST_IMAP_HOST=imap -w /var/www/html/custom_apps/faktura "$P-nc" \
		php vendor/bin/phpunit -c tests/phpunit.integration.xml
}
if [ "$DB" != sqlite ]; then
	run_tests
	exit
fi
# SQLite on slow CI disks occasionally reports "database is locked";
# repeat once in that case only, any other failure counts.
LOG="$(mktemp)"
if run_tests >"$LOG" 2>&1; then
	cat "$LOG"
	exit 0
fi
cat "$LOG"
if grep -q 'database is locked' "$LOG"; then
	echo "SQLite was locked, running the tests once more" >&2
	run_tests
	exit
fi
exit 1
