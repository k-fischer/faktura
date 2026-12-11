#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Installs a release tarball into a fresh Nextcloud (SQLite) like a user
# would: unpack into custom_apps/, occ app:enable, open the app page. With a
# second, older tarball it first installs that one, creates a company, and
# then updates to the new tarball (occ upgrade runs the new migrations).
#   build-tools/test-release.sh build/release/faktura-0.3.0.tar.gz [old.tar.gz]
# NC_IMAGE selects the Nextcloud version (default nextcloud:35-apache).
set -eu

NEW="$(realpath "${1:?usage: $0 new.tar.gz [old.tar.gz]}")"
OLD="${2:+$(realpath "$2")}"
NC_IMAGE="${NC_IMAGE:-nextcloud:35-apache}"
P="faktura-release-$$"

cleanup() {
	docker rm -f "$P" >/dev/null 2>&1 || true
}
[ -n "${KEEP:-}" ] || trap cleanup EXIT

occ() {
	docker exec -u www-data "$P" php occ "$@"
}

# The web server caches the list of enabled apps for a few seconds
wait_for_app() {
	i=0
	while :; do
		CODE="$(docker exec "$P" curl -s -o /dev/null -w "%{http_code}" -u admin:admin http://localhost/apps/faktura/)"
		i=$((i + 1))
		if [ "$CODE" = 200 ] || [ "$i" -gt 30 ]; then
			return
		fi
		sleep 2
	done
}

install_tarball() {
	docker exec "$P" rm -rf /var/www/html/custom_apps/faktura
	docker cp "$1" "$P:/tmp/faktura.tar.gz"
	docker exec "$P" sh -c 'tar -xzf /tmp/faktura.tar.gz -C /var/www/html/custom_apps && chown -R www-data:www-data /var/www/html/custom_apps/faktura'
}

docker run -d --name "$P" -e SQLITE_DATABASE=nextcloud \
	-e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD=admin -e NEXTCLOUD_TRUSTED_DOMAINS=localhost \
	"$NC_IMAGE" >/dev/null
i=0
until docker exec "$P" sh -c 'grep -qs apache2 /proc/1/cmdline' && occ status --output=json 2>/dev/null | grep -q '"installed":true'; do
	i=$((i + 1))
	if [ "$i" -gt 120 ]; then
		docker logs "$P" | tail -50
		echo "Nextcloud did not finish installing" >&2
		exit 1
	fi
	sleep 2
done
# Apache may need a moment more until it accepts connections
i=0
until docker exec "$P" curl -sf -o /dev/null http://localhost/status.php; do
	i=$((i + 1))
	if [ "$i" -gt 60 ]; then
		echo "Nextcloud does not answer HTTP" >&2
		exit 1
	fi
	sleep 1
done
echo "Nextcloud $(occ status --output=json | sed -n 's/.*"versionstring":"\([^"]*\)".*/\1/p')"

if [ -n "$OLD" ]; then
	install_tarball "$OLD"
	occ app:enable faktura
	echo "installed $(occ app:list --output=json | grep -o '"faktura":"[^"]*"')"
	wait_for_app
	# Some data that the update has to keep
	docker exec "$P" sh -c "curl -sf -u admin:admin -H 'OCS-APIRequest: true' -H 'Content-Type: application/json' \
		-X POST -d '{\"name\":\"Update-Test GmbH\",\"countryCode\":\"AT\"}' http://localhost/apps/faktura/api/companies" >/dev/null
fi

install_tarball "$NEW"
if [ -n "$OLD" ]; then
	occ upgrade
else
	occ app:enable faktura
fi
echo "installed $(occ app:list --output=json | grep -o '"faktura":"[^"]*"')"

# The app page and the API answer
wait_for_app
[ "$CODE" = 200 ] || { echo "App page failed: HTTP $CODE" >&2; docker exec "$P" tail -20 /var/www/html/data/nextcloud.log; exit 1; }
JS="$(docker exec "$P" curl -s -o /dev/null -w "%{http_code}" http://localhost/custom_apps/faktura/js/faktura-main.mjs)"
[ "$JS" = 200 ] || { echo "Frontend bundle not served: HTTP $JS" >&2; exit 1; }
# After an update Apache may still run the previous release's PHP code for up
# to opcache.revalidate_freq (60 s in the Nextcloud image), e.g. an entity class
# that does not know a new column yet. `occ upgrade` cannot reset Apache's
# opcache, so wait for the new code instead of failing on the first request.
i=0
until COMPANIES="$(docker exec "$P" curl -sf -u admin:admin -H 'OCS-APIRequest: true' http://localhost/apps/faktura/api/companies)"; do
	i=$((i + 1))
	if [ "$i" -gt 45 ]; then
		echo "Companies API failed" >&2
		docker exec "$P" tail -5 /var/www/html/data/nextcloud.log >&2
		exit 1
	fi
	sleep 2
done
if [ -n "$OLD" ] && ! printf '%s' "$COMPANIES" | grep -q 'Update-Test GmbH'; then
	echo "Data lost in the update: $COMPANIES" >&2
	exit 1
fi
if docker exec "$P" grep -qs '"app":"faktura".*"level":[34]' /var/www/html/data/nextcloud.log; then
	echo "Errors of the app in nextcloud.log:" >&2
	docker exec "$P" grep '"app":"faktura"' /var/www/html/data/nextcloud.log | tail -5 >&2
	exit 1
fi
echo "OK"
