#!/usr/bin/env bash
#
# Scan what is about to be committed for secrets, and refuse the commit if any
# are found.
#
# The quality gate runs gitleaks over the history, which is too late for this:
# the gate is run before the commit, when what was just written is not in the
# history yet, and CI runs after the push, when it is already on the remote.
# This is the one point where a secret can be stopped before it leaves the
# machine.
#
# Enabled per clone with `git config core.hooksPath .githooks` (SETUP.md). The
# setting is shared by every worktree of the clone.
#
# Exit code: 1 when gitleaks finds a secret or logs an error. It passes over some
# files without a word, such as those with a NUL byte. The quality gate and CI
# scan the history, and read those too. 0 when gitleaks is not installed, matching
# the quality gate, which skips it in that case too.

set -uo pipefail

if ! command -v gitleaks > /dev/null 2>&1; then
    echo 'pre-commit: gitleaks is not installed, so the staged changes were not scanned for secrets.' >&2
    echo '  https://github.com/gitleaks/gitleaks/releases' >&2
    exit 0
fi

# gitleaks cannot read a diff with colors, and reports no leaks. Run as an alias
# so that the git it starts gets these last, after what the user has set. The
# name is long because git prefers a git-<name> on PATH to an alias.
output=$(git -c color.ui=false -c color.diff=false \
    -c alias.sloop-scan-staged-secrets='!gitleaks git --staged --no-banner --no-color --redact --verbose' \
    sloop-scan-staged-secrets 2>&1)
status=$?
printf '%s\n' "$output" >&2

# gitleaks reports no leaks, with exit code 0, when the git it runs fails or
# warns. Only its log tells.
if [ "$status" -eq 0 ] && grep -q ' ERR ' <<< "$output"; then
    echo 'pre-commit: gitleaks could not read the staged changes, see ERR above.' >&2
    exit 1
fi

exit "$status"
