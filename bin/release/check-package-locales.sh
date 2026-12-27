#!/usr/bin/env bash
#
# Prints what is wrong with a package's translations, one problem per line, and
# exits 1 when there is any.
#
#   check-package-locales.sh <the package's languages directory> <slug>
#
# Skipping the compile step is invisible: the site simply renders English, and
# the first report arrives weeks later from a user.
#
# Deliberately iterating the **source** catalogs rather than the archive's. The
# archive ships no .po file — WordPress never reads one — so a loop over its
# own would match nothing and report success over a release with no translations
# in it at all.
#
# An unreviewed locale is refused by name, in either compiled form: it is
# machine wording no reader of the language has seen.

set -euo pipefail

cd "$(dirname "$0")/../.."

packaged="${1:?usage: check-package-locales.sh <languages directory> <slug>}"
slug="${2:?usage: check-package-locales.sh <languages directory> <slug>}"
status=0

problem() {
	echo "$1"
	status=1
}

if [ ! -d "${packaged}" ]; then
	problem "languages/ is missing from the archive"
elif ! reviewed=$(bash bin/i18n/reviewed-locales.sh); then
	problem "the list of reviewed locales could not be read"
else
	while IFS= read -r po; do
		catalog="$(basename "${po}" .po)"

		if grep -qxF "${catalog#"${slug}-"}" <<< "${reviewed}"; then
			[ -f "${packaged}/${catalog}.mo" ] || problem "languages/${catalog}.mo is missing from the archive"
		elif [ -n "$(find "${packaged}" -name "${catalog}.mo" -o -name "${catalog}-*.json")" ]; then
			problem "${catalog} is in the archive and is not in languages/reviewed-locales.txt"
		fi
	done < <(find languages -maxdepth 1 -name '*.po')
fi

exit "${status}"
