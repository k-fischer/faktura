#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Validates the e-invoice samples written by the unit tests (build/samples/)
# with Mustang (veraPDF for PDF/A-3, XSD and EN 16931 / XRechnung Schematron).
#   composer test:unit && build-tools/validate-samples.sh path/to/Mustang-CLI.jar
# Needs Java 17+.
set -eu

JAR="${1:?usage: $0 Mustang-CLI.jar}"
DIR="$(cd "$(dirname "$0")/.." && pwd)/build/samples"
failed=0
count=0
for f in "$DIR"/*.pdf "$DIR"/*.xml; do
	[ -e "$f" ] || continue
	count=$((count + 1))
	out=$(java -jar "$JAR" --no-notices --action validate --source "$f" 2>&1 || true)
	if printf '%s' "$out" | grep -q '<summary status="valid"/>'; then
		echo "valid    $(basename "$f")"
	else
		echo "INVALID  $(basename "$f")"
		printf '%s\n' "$out" | grep -E '<error|<warning|status=' | head -20
		failed=1
	fi
done
if [ "$count" -eq 0 ]; then
	echo "No samples in $DIR, run the unit tests first" >&2
	exit 1
fi
exit $failed
