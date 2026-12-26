#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Updates Faktura like the button on the apps page does: Nextcloud downloads
# the package from an App Store, replaces the files and runs the migrations in
# one web request. Unlike with occ, PHP's opcache still holds the code of the
# old version then, which stopped updates halfway (#268).
#   build-tools/test-web-update.sh new.tar.gz old.tar.gz
# The App Store and its certificate authority are throwaway ones inside the
# container. DB selects the database (sqlite, pgsql, mysql), NC_IMAGE the
# Nextcloud version (default nextcloud:35-apache).
set -eu

NEW="$(realpath "${1:?usage: $0 new.tar.gz old.tar.gz}")"
OLD="$(realpath "${2:?usage: $0 new.tar.gz old.tar.gz}")"
NC_IMAGE="${NC_IMAGE:-nextcloud:35-apache}"
DB="${DB:-sqlite}"
TOOLS="$(cd "$(dirname "$0")" && pwd)"
P="faktura-webupdate-$$"
WORK="$(mktemp -d)"

cleanup() {
	docker rm -fv "$P" "$P-db" >/dev/null 2>&1 || true
	docker network rm "$P" >/dev/null 2>&1 || true
	rm -rf "$WORK"
}
trap cleanup EXIT

occ() {
	docker exec -u www-data "$P" php occ "$@"
}

fail() {
	echo "$1" >&2
	docker exec "$P" sh -c 'grep -E "\"level\":[34]" /var/www/html/data/nextcloud.log | tail -3 | cut -c1-1500' >&2 || true
	exit 1
}

version_of() {
	tar -xzOf "$1" faktura/appinfo/info.xml | sed -n 's:.*<version>\(.*\)</version>.*:\1:p' | head -1
}
OLD_VERSION="$(version_of "$OLD")"
NEW_VERSION="$(version_of "$NEW")"

# App Store with one app, signed by a certificate authority of its own
(
	cd "$WORK"
	mkdir ca store
	: > ca/index.txt
	echo 01 > ca/crlnumber
	cat > ca.cnf <<-EOF
		[ca]
		default_ca = test
		[test]
		database = ca/index.txt
		crlnumber = ca/crlnumber
		default_md = sha512
		default_crl_days = 30
		crl_extensions = crl
		[crl]
		authorityKeyIdentifier = keyid
	EOF
	openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj '/CN=Test CA' -keyout ca.key -out ca.crt 2>/dev/null
	openssl ca -config ca.cnf -gencrl -keyfile ca.key -cert ca.crt -out ca.crl 2>/dev/null
	openssl req -newkey rsa:2048 -nodes -subj '/CN=faktura' -keyout app.key -out app.csr 2>/dev/null
	openssl x509 -req -in app.csr -CA ca.crt -CAkey ca.key -set_serial 4711 -days 30 -out app.crt 2>/dev/null
	cp "$NEW" store/faktura.tar.gz
	openssl dgst -sha512 -sign app.key -out app.sig "$NEW"
	python3 - "$NEW_VERSION" <<-'EOF'
		import base64, json, sys
		text = {'name': 'Faktura', 'summary': '', 'description': ''}
		json.dump([{
		    'id': 'faktura', 'categories': ['office'], 'authors': [{'name': 'Test'}], 'translations': {'en': text},
		    'certificate': open('app.crt').read(), 'screenshots': [], 'isFeatured': False, 'website': '', 'issueTracker': '',
		    'adminDocs': '', 'userDocs': '', 'developerDocs': '', 'ratingOverall': 0, 'ratingNumOverall': 0,
		    'releases': [{
		        'version': sys.argv[1], 'isNightly': False, 'licenses': ['agpl'], 'translations': {'en': {'changelog': ''}},
		        'rawPlatformVersionSpec': '>=30 <=99', 'rawPhpVersionSpec': '*', 'phpExtensions': [], 'databases': [],
		        'download': 'http://localhost/test-store/faktura.tar.gz',
		        'signature': base64.b64encode(open('app.sig', 'rb').read()).decode(),
		    }],
		}], open('store/apps.json', 'w'))
	EOF
	echo '[]' > store/categories.json
	# Puts the old code of every class into the opcache, as if the app had just been used
	cat > store/warm.php <<-'EOF'
		<?php
		$files = 0;
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('/var/www/html/custom_apps/faktura/lib')) as $file) {
			$files += str_ends_with((string)$file, '.php') && @opcache_compile_file((string)$file) ? 1 : 0;
		}
		echo $files;
	EOF
	printf 'Alias /test-store /opt/test-store\n<Directory /opt/test-store>\n\tRequire all granted\n</Directory>\n' > store.conf
)

docker network create "$P" >/dev/null
case "$DB" in
	sqlite)
		set -- -e SQLITE_DATABASE=nextcloud ;;
	pgsql)
		docker run -d --name "$P-db" --network "$P" -e POSTGRES_USER=nc -e POSTGRES_PASSWORD=nc -e POSTGRES_DB=nc postgres:17 >/dev/null
		set -- -e POSTGRES_HOST="$P-db" -e POSTGRES_USER=nc -e POSTGRES_PASSWORD=nc -e POSTGRES_DB=nc ;;
	mysql)
		docker run -d --name "$P-db" --network "$P" -e MARIADB_USER=nc -e MARIADB_PASSWORD=nc -e MARIADB_DATABASE=nc -e MARIADB_RANDOM_ROOT_PASSWORD=1 mariadb:11.4 >/dev/null
		set -- -e MYSQL_HOST="$P-db" -e MYSQL_USER=nc -e MYSQL_PASSWORD=nc -e MYSQL_DATABASE=nc ;;
	*)
		echo "Unknown database $DB" >&2; exit 1 ;;
esac
[ "$DB" = sqlite ] || sleep 15
docker run -d --name "$P" --network "$P" -p 127.0.0.1::80 "$@" \
	-e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD=admin -e NEXTCLOUD_TRUSTED_DOMAINS="localhost 127.0.0.1" \
	"$NC_IMAGE" >/dev/null
URL="http://$(docker port "$P" 80 | head -1)"
i=0
until docker exec "$P" sh -c 'grep -qs apache2 /proc/1/cmdline' && curl -sf "$URL/status.php" 2>/dev/null | grep -q '"installed":true'; do
	i=$((i + 1))
	[ "$i" -le 120 ] || { docker logs "$P" 2>&1 | tail -30 >&2; echo "Nextcloud did not finish installing" >&2; exit 1; }
	sleep 2
done

docker cp -q "$WORK/store" "$P:/opt/test-store"
docker cp -q "$WORK/store.conf" "$P:/etc/apache2/conf-enabled/test-store.conf"
docker cp -q "$WORK/ca.crt" "$P:/var/www/html/resources/codesigning/root.crt"
docker cp -q "$WORK/ca.crl" "$P:/var/www/html/resources/codesigning/root.crl"
docker cp -q "$OLD" "$P:/tmp/old.tar.gz"
docker exec "$P" sh -c 'chmod -R a+rX /opt/test-store /etc/apache2/conf-enabled /var/www/html/resources/codesigning \
	&& tar -xzf /tmp/old.tar.gz -C /var/www/html/custom_apps && chown -R www-data:www-data /var/www/html/custom_apps/faktura \
	&& apache2ctl graceful' 2>/dev/null
occ config:system:set appstoreurl --value http://localhost/test-store >/dev/null
occ config:system:set allow_local_remote_servers --value true --type boolean >/dev/null
occ app:enable faktura >/dev/null

# Data that the update has to keep. The web server caches the list of enabled apps for a few seconds
i=0
until curl -sf -o /dev/null -u admin:admin -H 'OCS-APIRequest: true' "$URL/apps/faktura/api/companies"; do
	i=$((i + 1))
	[ "$i" -le 30 ] || fail "The old version does not answer"
	sleep 2
done
python3 "$TOOLS/demo-data.py" "$URL" >/dev/null || fail "Could not create the test data"
companies() {
	curl -s -u admin:admin -H 'OCS-APIRequest: true' "$URL/apps/faktura/api/companies" | python3 -c 'import json,sys; print([(c["id"], c["name"]) for c in json.load(sys.stdin)])'
}
BEFORE="$(companies)"

WARM="$(curl -s "$URL/test-store/warm.php")"
[ "$WARM" -gt 100 ] 2>/dev/null || fail "The opcache does not hold the old code: $WARM"
CODE="$(curl -s -o "$WORK/answer" -w '%{http_code}' -u admin:admin -H 'OCS-APIRequest: true' -H 'Content-Type: application/json' -H 'Accept: application/json' \
	-X POST -d '{"appId":"faktura"}' "$URL/ocs/v2.php/apps/appstore/api/v1/apps/update")"
[ "$CODE" = 200 ] || fail "The update failed: HTTP $CODE $(head -c 300 "$WORK/answer")"
[ "$(occ config:app:get faktura installed_version)" = "$NEW_VERSION" ] || fail "Not updated to $NEW_VERSION"
curl -sf "$URL/status.php" | grep -q '"maintenance":false,"needsDbUpgrade":false' || fail "Nextcloud is still in maintenance mode or needs an upgrade"
AFTER="$(companies)"
[ "$BEFORE" = "$AFTER" ] || fail "Data differs after the update: $BEFORE / $AFTER"
occ faktura:audit:verify >/dev/null || fail "The audit log does not verify"
if docker exec "$P" sh -c 'grep "\"level\":[34]" /var/www/html/data/nextcloud.log | grep -qi faktura'; then
	fail "Errors of the app in nextcloud.log"
fi
echo "OK: $OLD_VERSION -> $NEW_VERSION ($DB, $NC_IMAGE)"
