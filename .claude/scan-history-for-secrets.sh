#!/usr/bin/env bash
#
# Scan every commit for secrets. The quality gate and CI both run this, so that
# they judge the scan the same way.
#
# Exit code: 0 when gitleaks found nothing in the lines that each commit adds. It
# does not find every secret. Among those it misses are secrets that are put
# together over several commits, and secrets in messages, in file names, in
# files that are compressed or in UTF-16, and in files that it skips by name,
# such as images. A configuration or an ignore file in the repository can turn it
# off, and shows in the diff of the change. A gitleaks:allow comment does not
# count: it would work even after a later commit has removed it.

set -uo pipefail

cd "$(dirname "$0")/.." || exit 1

# gitleaks misreads the diff of a file whose name ends with a backslash, and can
# stop there without a word. git quotes such a name, as in "a\\".
names=$(git log --all --root --diff-merges=separate --no-renames --no-color --format= --name-only) || exit 1
if grep -q '\\\\"$' <<< "$names"; then
    echo 'gitleaks cannot read a history with a file name that ends with a backslash.' >&2
    exit 1
fi

# By default git leaves out what only a merge commit adds, and the content of
# files that .gitattributes or a NUL byte make binary. gitleaks skips some files
# by name, so a rename has to show the whole file under its new one.
output=$(gitleaks git --no-banner --no-color --redact --ignore-gitleaks-allow \
    --log-opts='--all --root --diff-merges=separate --text --no-textconv --no-renames' . 2>&1)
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
