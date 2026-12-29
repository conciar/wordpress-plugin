#!/usr/bin/env bash
# Prints the next version tag for a commit, from the highest v* tag and the commit
# subjects since then (semantic versioning, Conventional Commits style):
#   "feat!: …", "fix(x)!: …" or "BREAKING CHANGE" in a body → major  (v1.4.2 → v2.0.0)
#   "feat: …" / "feat(x): …"                                 → minor  (v1.4.2 → v1.5.0)
#   anything else                                            → patch  (v1.4.2 → v1.4.3)
# With no tag yet it prints v1.0.0. Usage: scripts/next-version.sh [commit]  (default HEAD)
set -euo pipefail

target="${1:-HEAD}"
# Not "git describe": a tag is on a commit of its own next to main (see "Tag and release").
last="$(git tag --list 'v[0-9]*.[0-9]*.[0-9]*' --sort=-v:refname | sed -n 1p)"

if [ -z "$last" ]; then
    echo "v1.0.0"
    exit 0
fi

if [[ ! "$last" =~ ^v([0-9]+)\.([0-9]+)\.([0-9]+)$ ]]; then
    echo "Latest tag '$last' is not vMAJOR.MINOR.PATCH" >&2
    exit 1
fi
major="${BASH_REMATCH[1]}" minor="${BASH_REMATCH[2]}" patch="${BASH_REMATCH[3]}"

subjects="$(git log --format=%s "$last..$target")"
bodies="$(git log --format=%b "$last..$target")"

if [ -z "$subjects" ]; then
    echo "No commits since $last" >&2
    exit 1
fi

if grep -qE '^[a-z]+(\([^)]*\))?!:' <<<"$subjects" || grep -q 'BREAKING CHANGE' <<<"$bodies"; then
    echo "v$((major + 1)).0.0"
elif grep -qE '^feat(\([^)]*\))?:' <<<"$subjects"; then
    echo "v${major}.$((minor + 1)).0"
else
    echo "v${major}.${minor}.$((patch + 1))"
fi
