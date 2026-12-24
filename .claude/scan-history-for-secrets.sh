#!/usr/bin/env bash
#
# Scan every commit for secrets. The quality gate and CI both run this, so that
# they judge the scan the same way.
#
# Exit code: 0 only when gitleaks read the whole history and found nothing.

set -uo pipefail

cd "$(dirname "$0")/.." || exit 1

output=$(gitleaks git --no-banner --no-color --redact . 2>&1)
status=$?
printf '%s\n' "$output"
[ "$status" -eq 0 ] || exit "$status"

# When the git it runs fails or only warns, gitleaks stops reading, reports no
# leaks and exits with 0. Its log tells.
if grep -q ' ERR ' <<< "$output"; then
    echo 'gitleaks could not read the whole history, see ERR above.' >&2
    exit 1
fi
if ! grep -qE '(^|[^0-9])[1-9][0-9]* commits scanned' <<< "$output"; then
    echo 'gitleaks read no commit.' >&2
    exit 1
fi
