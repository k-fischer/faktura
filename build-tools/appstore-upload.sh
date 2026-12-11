#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Publishes a signed release in the Nextcloud App Store. The App Store
# downloads the tarball itself from the public URL and checks it against the
# signature (see sign-release.sh) and the app's certificate.
#   APPSTORE_TOKEN=... build-tools/appstore-upload.sh <download-url> <tarball.sig>
# API: https://nextcloudappstore.readthedocs.io/en/latest/restapi.html#publish-a-new-app-release
set -eu

URL="${1:?usage: $0 download-url signature-file}"
SIG="$(cat "${2:?signature file missing}")"
: "${APPSTORE_TOKEN:?APPSTORE_TOKEN is not set}"

case "$URL" in
	https://*) ;;
	*) echo "The download URL must be https" >&2; exit 1 ;;
esac

BODY="$(jq -n --arg download "$URL" --arg signature "$SIG" '{download: $download, signature: $signature, nightly: false}')"
OUT="$(mktemp)"
CODE="$(curl -sS -o "$OUT" -w '%{http_code}' -X POST https://apps.nextcloud.com/api/v1/apps/releases \
	-H "Authorization: Token $APPSTORE_TOKEN" -H 'Content-Type: application/json' --data-binary "$BODY")"
cat "$OUT"
echo
rm -f "$OUT"
case "$CODE" in
	200) echo "App Store: release updated" ;;
	201) echo "App Store: release created" ;;
	*) echo "App Store upload failed: HTTP $CODE" >&2; exit 1 ;;
esac
