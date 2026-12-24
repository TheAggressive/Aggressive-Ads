#!/usr/bin/env bash
#
# CI parity gate.
#
# Every `ci:*` script in package.json must be run verbatim by a job in
# .github/workflows/ci.yml, and must be reached by the local rehearsal.
#
# The documentation has claimed "each maps 1:1 onto a GitHub Actions job" since
# before any workflow existed. A claim about process that nothing checks is a
# claim that quietly stops being true — which is the same argument the rest of
# this directory makes about conventions in general.
#
# The second half of that used to be a grep against verify.sh, which held its
# own copy of the list. It no longer does: verify.sh runs whatever
# bin/ci/lanes.mjs reads out of the workflow, so the question is not "did
# somebody remember to add it there too" but "does the derivation actually reach
# it". A lane that resolves to nothing locally is a lane only CI runs, which is
# the drift this file exists to refuse.
#
# ci:verify is exempt: it is the local aggregate that runs every lane, and a CI
# job running it would run every other job again inside one.
#
# The scheduled lanes are exempt for a different reason, and the exemption is
# narrow on purpose. ci:php:forward asks "will this still work on the next PHP"
# and ci:wp:current "does this work on the WordPress released this week" —
# neither is a question about the change in front of you, so each lives on a
# schedule in its own workflow and is absent from the local rehearsal. What is
# asserted instead is that each workflow exists, still runs on a schedule, and
# still calls the canonical lane rather than inlining shell nobody can run
# locally.

set -euo pipefail

# Overridable so the guard can be pointed at a fixture tree. See
# check-ci-parity.test.mjs — the parity claim this enforces was itself an
# unchecked claim for a long time, which is the argument for checking it.
cd "${AGGR_CI_PARITY_ROOT:-$(dirname "$0")/../..}"

WORKFLOW=.github/workflows/ci.yml
# Scheduled lane, then the workflow that owns it.
SCHEDULED_LANES=(
	'ci:php:forward .github/workflows/php-forward-compatibility.yml'
	'ci:wp:current .github/workflows/wordpress-current.yml'
)
VERIFY=bin/ci/verify.sh

if [ ! -f "$WORKFLOW" ]; then
	echo "check-ci-parity: no workflow at ${WORKFLOW}" >&2
	exit 1
fi

# verify.sh must still be the thing that runs them, and must still get its list
# from the workflow rather than from a copy somebody has to maintain.
if ! grep -q 'bin/ci/lanes.mjs' "$VERIFY"; then
	echo "check-ci-parity: ${VERIFY} no longer derives its lanes from the workflow" >&2
	exit 1
fi

# lanes.mjs lives beside this script, not in the tree being checked, so a
# fixture run still uses the real parser against the fixture's workflow.
LANES_PARSER="$(cd "$(dirname "$0")" && pwd)/lanes.mjs"

# The parser's own failure is reported as its own failure.
#
# `set -o pipefail` already stops the script when `lanes.mjs` exits non-zero,
# but it stops it *silently*: the assignment dies before anything is echoed, so
# the gate exits 1 having printed nothing at all and the reader is left to guess
# which of a dozen checks in the same command chain went wrong.
#
# There is no separate branch for "parsed fine, found nothing": `lanes.mjs`
# already exits 1 on an empty result, and its own stderr says why. A branch for
# a state the parser cannot produce would be code that never runs and therefore
# never gets checked, in a guard whose whole job is noticing that.
if ! lanes_output=$( AGGR_LANES_ROOT="$(pwd)" node "$LANES_PARSER" ); then
	echo "check-ci-parity: bin/ci/lanes.mjs failed, so no lane list could be read" >&2
	echo "  This is a parser failure, not a workflow that runs nothing." >&2
	echo "  Run it directly to see why: AGGR_LANES_ROOT=\"\$(pwd)\" node bin/ci/lanes.mjs" >&2
	exit 1
fi

local_lanes=$( printf '%s\n' "$lanes_output" | cut -f2 )

# Reported as its own failure, like the parser above. Under `set -e` a bare
# assignment would abort the script with node's exit code and nothing saying
# which of the two node calls stopped it.
if ! lanes=$(
	node -e "
		const s = require('./package.json').scripts;
		console.log(
			Object.keys(s)
				.filter((k) => k.startsWith('ci:'))
				.filter((k) => k !== 'ci:verify' && k !== 'ci:php:forward' && k !== 'ci:wp:current')
				.join('\n')
		);
	"
); then
	echo "check-ci-parity: could not read the ci:* scripts from package.json" >&2
	exit 1
fi

# An empty lane list is the one input this guard cannot survive: the loop below
# is the whole check, and over no lanes it does nothing and reports ok. That is
# not hypothetical — it passed green over a package.json carrying no ci:* script
# at all, which is a repository whose CI runs nothing. A guard that stops
# matching has to fail rather than go quiet, so the count is asserted here and
# printed on success.
lane_count=$( printf '%s\n' "$lanes" | grep -c . || true )
local_count=$( printf '%s\n' "$local_lanes" | grep -c . || true )

if [ "$lane_count" -eq 0 ]; then
	echo "check-ci-parity: package.json declares no ci:* lane, so this guard" >&2
	echo "  would compare nothing and pass. Either the scripts were removed or" >&2
	echo "  the name they start with changed; both need a person." >&2
	exit 1
fi

status=0

# Each scheduled lane's own contract, since it is exempt from the one above.
# Without these three assertions the exemption would be a hole rather than a
# considered exception: the workflow could be deleted, moved off its schedule,
# or rewritten as inline shell, and nothing would notice.
for entry in "${SCHEDULED_LANES[@]}"; do
	read -r scheduled owner <<<"$entry"

	if [ ! -f "$owner" ]; then
		echo "check-ci-parity: ${scheduled} is exempt only while ${owner} exists" >&2
		status=1
	elif ! grep -q 'schedule:' "$owner"; then
		echo "check-ci-parity: ${owner} must stay on a schedule — coverage that" >&2
		echo "  only runs on demand is coverage nobody runs" >&2
		status=1
	elif ! grep -qE "pnpm ${scheduled}( |\$)" "$owner"; then
		echo "check-ci-parity: ${owner} must call the canonical ${scheduled}" >&2
		echo "  lane rather than inline shell, so it stays runnable locally" >&2
		status=1
	fi
done

for lane in $lanes; do
	# Anchored so ci:php does not match ci:php:wp.
	if ! grep -qE "pnpm ${lane}( |$)" "$WORKFLOW"; then
		echo "  ${lane}: no job runs it in ${WORKFLOW}" >&2
		status=1
	fi

	# A here-string: piping into `grep -q` under `pipefail` can report a
	# lane missing that is present. See check-pipefail-grep.mjs.
	if ! grep -qxF "$lane" <<< "$local_lanes"; then
		echo "  ${lane}: the workflow runs it, but bin/ci/lanes.mjs does not reach it" >&2
		echo "    (a publishing job, or a step shape the parser does not read)" >&2
		status=1
	fi
done

if [ "$status" -ne 0 ]; then
	echo >&2
	echo "Every ci:* lane runs in both the workflow and verify.sh, or neither." >&2
	echo "See docs/build-and-release.md." >&2
	exit 1
fi

echo "check-ci-parity: ok (${lane_count} lanes, ${local_count} reached by the parser)"
