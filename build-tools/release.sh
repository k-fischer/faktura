#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Packs the installable app: build/release/faktura-<version>.tar.gz with a
# top-level folder "faktura" (what Nextcloud expects in custom_apps/).
# Contains only what runs on the server: no tests, dev tools, sources of the
# frontend or source maps.
#
# Prerequisites (CI does this, see .github/workflows/release.yml):
#   composer install   (runs "composer scope" -> vendor-scoped/)
#   npm ci && npm run build   (-> js/)
#   build-tools/release.sh [expected-version]
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
VERSION="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -1)"
if [ -n "${1:-}" ] && [ "${1#v}" != "$VERSION" ]; then
	echo "Tag ${1} does not match the version in appinfo/info.xml ($VERSION)" >&2
	exit 1
fi
for required in js/faktura-main.mjs vendor-scoped/vendor/autoload.php; do
	if [ ! -f "$required" ]; then
		echo "Missing $required: build the frontend and run composer install first" >&2
		exit 1
	fi
done

OUT="$ROOT/build/release"
rm -rf "$OUT"
mkdir -p "$OUT/faktura"
for path in appinfo img js l10n lib resources templates vendor-scoped LICENSE README.md CHANGELOG.md; do
	cp -R "$path" "$OUT/faktura/"
done
# Dev leftovers
find "$OUT/faktura/js" -name '*.map' -delete
rm -f "$OUT/faktura/vendor-scoped/composer.json"

TARBALL="$OUT/faktura-$VERSION.tar.gz"
# Stable order and owner, so the archive does not depend on the build machine.
# File times are the release commit's time, never a fixed date: PHP's opcache
# only re-reads a file whose mtime changed, so equal times in two releases
# would keep serving the old code after an update.
MTIME="@$(git -C "$ROOT" log -1 --format=%ct 2>/dev/null || date +%s)"
tar -C "$OUT" --sort=name --owner=0 --group=0 --numeric-owner --mtime="$MTIME" -czf "$TARBALL" faktura
rm -rf "$OUT/faktura"
( cd "$OUT" && sha256sum "faktura-$VERSION.tar.gz" > "faktura-$VERSION.tar.gz.sha256" )
echo "$TARBALL ($(du -h "$TARBALL" | cut -f1))"
