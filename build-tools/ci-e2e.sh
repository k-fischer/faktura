#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Browser tests (Playwright, tests/e2e) against a throw-away Nextcloud
# container with the app as built in this folder. Used by CI; works locally:
#   npm ci && npm run build && composer install --no-dev
#   build-tools/ci-e2e.sh            # runs the tests with the local Playwright
#   E2E_DOCKER=1 build-tools/ci-e2e.sh   # runs Playwright in its Docker image
#   E2E_KEEP=1 build-tools/ci-e2e.sh     # keeps Nextcloud running afterwards
# Extra arguments go to "playwright test", e.g. a spec file or --headed.
set -eu

NC_IMAGE="${NC_IMAGE:-nextcloud:34-apache}"
PORT="${E2E_PORT:-8099}"
PW_VERSION="$(node -p "require('./node_modules/@playwright/test/package.json').version" 2>/dev/null || echo 1.66.0)"
P="faktura-e2e-$$"
APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"

cleanup() {
	if [ "${E2E_KEEP:-}" = 1 ]; then
		echo "Nextcloud keeps running on http://localhost:$PORT (admin/admin): docker rm -f $P-nc"
		return
	fi
	docker rm -f "$P-nc" >/dev/null 2>&1 || true
}
trap cleanup EXIT

if [ ! -f "$APP_DIR/js/faktura-main.mjs" ]; then
	echo "Build the frontend first (npm run build)" >&2
	exit 1
fi

docker run -d --name "$P-nc" -p "127.0.0.1:$PORT:80" -e SQLITE_DATABASE=nextcloud \
	-e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD=admin \
	-v "$APP_DIR:/var/www/html/custom_apps/faktura:ro" "$NC_IMAGE" >/dev/null

# Wait for the installation and for the entrypoint to hand over to Apache
i=0
until docker exec "$P-nc" sh -c 'grep -qs apache2 /proc/1/cmdline' \
	&& docker exec -u www-data "$P-nc" php occ status --output=json 2>/dev/null | grep -q '"installed":true'; do
	i=$((i + 1))
	if [ "$i" -gt 120 ]; then
		docker logs "$P-nc" | tail -50
		echo "Nextcloud did not finish installing" >&2
		exit 1
	fi
	sleep 2
done
occ() {
	docker exec -u www-data "$P-nc" php occ "$@" >/dev/null
}
occ background:cron
occ config:system:set sqlite.journal_mode --value=WAL
occ config:system:set default_language --value=de
occ config:system:set default_locale --value=de_AT
# Welcome dialogs would cover the app
occ app:disable firstrunwizard || true
occ app:disable recommendations || true
occ app:enable faktura

export E2E_BASE_URL="http://localhost:$PORT"
if [ "${E2E_DOCKER:-}" = 1 ]; then
	docker run --rm --network host --ipc host -u "$(id -u):$(id -g)" -e HOME=/tmp -e CI="${CI:-}" -e E2E_BASE_URL \
		-v "$APP_DIR:/app" -w /app "mcr.microsoft.com/playwright:v$PW_VERSION-noble" \
		npx playwright test "$@"
else
	npx playwright test "$@"
fi
