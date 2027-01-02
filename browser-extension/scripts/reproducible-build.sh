#!/usr/bin/env bash
# SPDX-License-Identifier: EUPL-1.2
# Builds the Firefox package twice from a clean output directory and fails when
# the two zips differ, so a store reviewer who rebuilds a release gets the same file.
# Run from browser-extension/ after `npm ci` and `npx wxt prepare`.
set -euo pipefail

cd "$(dirname "$0")/.."

hash_package() {
	rm -rf .output
	npx wxt zip -b firefox >/dev/null
	sha256sum .output/*-firefox.zip | cut -d' ' -f1
}

first="$(hash_package)"
sleep 2
second="$(hash_package)"

if [ "$first" != "$second" ]; then
	echo "::error::Two builds of the Firefox package differ: $first and $second"
	exit 1
fi

echo "Two builds of the Firefox package match: $first"
