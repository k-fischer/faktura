#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Validates the XML samples written by the unit tests with the KoSIT
# validator (schema, EN 16931 and CIUS Schematron, acceptance):
#   build/samples/*.xml        with the XRechnung configuration
#   build/samples/peppol/*.xml with the Peppol BIS Billing 3.0 configuration
#   composer test:unit && build-tools/validate-kosit.sh validator.jar config-dir [peppol]
# Needs Java 17+.
set -eu

JAR="${1:?usage: $0 validator-standalone.jar configuration-dir}"
CONF="${2:?usage: $0 validator-standalone.jar configuration-dir}"
DIR="$(cd "$(dirname "$0")/.." && pwd)/build/samples${3:+/$3}"
OUT="$(mktemp -d)"
set -- "$DIR"/*.xml
[ -e "$1" ] || { echo "No samples in $DIR, run the unit tests first" >&2; exit 1; }
java -jar "$JAR" -s "$CONF/scenarios.xml" -r "$CONF" -o "$OUT" "$@" > "$OUT/log.txt" 2>&1 || true
sed -n '/^Results:/,$p' "$OUT/log.txt"
if grep -q 'Rejected:  0' "$OUT/log.txt" && ! grep -q 'REJECTED' "$OUT/log.txt"; then
	exit 0
fi
grep -h -o '<rep:message[^>]*>[^<]*' "$OUT"/*.xml 2>/dev/null | head -20 || true
exit 1
