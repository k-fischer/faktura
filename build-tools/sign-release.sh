#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Signs a release tarball for the Nextcloud App Store, in place:
#  1. code signature: occ integrity:sign-app writes faktura/appinfo/signature.json
#     (runs in a throwaway Nextcloud container), then integrity:check-app
#     verifies it against Nextcloud's root certificate
#  2. the tarball is packed again and its .sha256 renewed
#  3. tarball signature: SHA-512 with the app key, base64, written to
#     <tarball>.sig (the App Store upload needs it)
#
#   build-tools/sign-release.sh build/release/faktura-0.4.4.tar.gz faktura.key faktura.crt
# NC_IMAGE selects the Nextcloud image (default nextcloud:35-apache).
set -eu

TARBALL="$(realpath "${1:?usage: $0 tarball private-key certificate}")"
KEY="$(realpath "${2:?private key missing}")"
CERT="$(realpath "${3:?certificate missing}")"
NC_IMAGE="${NC_IMAGE:-nextcloud:35-apache}"
P="faktura-sign-$$"

cleanup() {
	docker rm -f "$P" >/dev/null 2>&1 || true
}
trap cleanup EXIT

occ() {
	docker exec -u www-data "$P" php occ "$@"
}

# The certificate has to belong to the key, or the signature is worthless
if [ "$(openssl x509 -in "$CERT" -noout -pubkey | openssl pkey -pubin -outform DER | sha256sum)" != \
	"$(openssl pkey -in "$KEY" -pubout -outform DER | sha256sum)" ]; then
	echo "The certificate does not match the private key" >&2
	exit 1
fi

docker run -d --name "$P" -e SQLITE_DATABASE=nextcloud \
	-e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD=admin \
	"$NC_IMAGE" >/dev/null
i=0
until occ status --output=json 2>/dev/null | grep -q '"installed":true'; do
	i=$((i + 1))
	if [ "$i" -gt 120 ]; then
		docker logs "$P" | tail -50
		echo "Nextcloud did not finish installing" >&2
		exit 1
	fi
	sleep 2
done

docker cp "$TARBALL" "$P:/tmp/faktura.tar.gz"
docker cp "$KEY" "$P:/tmp/app.key"
docker cp "$CERT" "$P:/tmp/app.crt"
docker exec "$P" sh -c 'mkdir /tmp/sign && tar -xzf /tmp/faktura.tar.gz -C /tmp/sign \
	&& rm -f /tmp/sign/faktura/appinfo/signature.json \
	&& chown -R www-data:www-data /tmp/sign /tmp/app.key /tmp/app.crt && chmod 600 /tmp/app.key'

occ integrity:sign-app --path=/tmp/sign/faktura --privateKey=/tmp/app.key --certificate=/tmp/app.crt
docker exec "$P" rm -f /tmp/app.key
# Same file time as the rest of the release (see release.sh)
docker exec "$P" touch -r /tmp/sign/faktura/appinfo/info.xml /tmp/sign/faktura/appinfo/signature.json

# Verify like a server would: install the signed app and check it
docker exec "$P" sh -c 'cp -a /tmp/sign/faktura /var/www/html/custom_apps/'
RESULT="$(occ integrity:check-app faktura --output=json)"
case "$RESULT" in
	'[]' | '') ;;
	*)
		echo "Integrity check failed: $RESULT" >&2
		exit 1
		;;
esac
echo "Code signature verified"

docker exec "$P" tar -C /tmp/sign --sort=name --owner=0 --group=0 --numeric-owner -czf /tmp/signed.tar.gz faktura
docker cp "$P:/tmp/signed.tar.gz" "$TARBALL"
( cd "$(dirname "$TARBALL")" && sha256sum "$(basename "$TARBALL")" > "$(basename "$TARBALL").sha256" )
openssl dgst -sha512 -sign "$KEY" "$TARBALL" | openssl base64 -A > "$TARBALL.sig"
# Check the tarball signature the way the App Store does
openssl base64 -d -A -in "$TARBALL.sig" > "$TARBALL.sig.bin"
openssl x509 -in "$CERT" -noout -pubkey > "$TARBALL.pub"
openssl dgst -sha512 -verify "$TARBALL.pub" -signature "$TARBALL.sig.bin" "$TARBALL"
rm -f "$TARBALL.sig.bin" "$TARBALL.pub"
echo "$TARBALL signed"
