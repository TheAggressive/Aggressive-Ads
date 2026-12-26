#!/usr/bin/env bash
#
# Prints the locales that may ship, one per line.
#
# package.sh and verify-package.sh both read the list through here, so what is
# packaged and what is checked cannot come from two readings of the file. A
# listed locale with no catalog is refused: a typo would otherwise leave a
# reviewed language out of the release without a word.

set -euo pipefail

cd "$(dirname "$0")/../.."

LIST=languages/reviewed-locales.txt

[ -f "${LIST}" ] || { echo "Missing ${LIST}" >&2; exit 1; }

while IFS= read -r line || [ -n "${line}" ]; do
	locale="${line%%#*}"
	locale="${locale//[[:space:]]/}"
	[ -n "${locale}" ] || continue

	if [ ! -f "languages/aggressive-ads-${locale}.po" ]; then
		echo "${LIST} names ${locale}, which has no catalog in languages/." >&2
		exit 1
	fi

	echo "${locale}"
done < "${LIST}"
