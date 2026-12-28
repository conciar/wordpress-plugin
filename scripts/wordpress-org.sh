#!/usr/bin/env bash
# Publishes dist/conciar (made by scripts/build.sh) in the WordPress.org directory.
# Usage: SVN_USERNAME=... SVN_PASSWORD=... scripts/wordpress-org.sh v1.2.3
set -euo pipefail

version="${1:?Usage: scripts/wordpress-org.sh v1.2.3}"
version="${version#v}"
url="${SVN_URL:-https://plugins.svn.wordpress.org/conciar}"

cd "$(dirname "$0")/.."
grep -qx "Stable tag: $version" dist/conciar/readme.txt || { echo "dist/conciar is not version $version" >&2; exit 1; }

if svn ls "$url/tags/$version" >/dev/null 2>&1; then
    echo "$version is already on WordPress.org."
    exit 0
fi

svn_dir="$(mktemp -d)"
trap 'rm -rf "$svn_dir"' EXIT
svn checkout -q --depth immediates "$url" "$svn_dir"
svn update -q --set-depth infinity "$svn_dir/trunk" "$svn_dir/assets"

rsync -rc --delete --exclude=.svn dist/conciar/ "$svn_dir/trunk/"
rsync -rc --delete --exclude=.svn .wordpress-org/ "$svn_dir/assets/"

cd "$svn_dir"
svn status | sed -n 's/^! *//p' | while IFS= read -r file; do svn delete -q "$file@"; done
svn add -q --force trunk assets
find assets -name '*.png' -exec svn propset -q svn:mime-type image/png {} +
find assets -name '*.jpg' -exec svn propset -q svn:mime-type image/jpeg {} +
svn copy -q trunk "tags/$version"
svn status

printf '%s' "${SVN_PASSWORD:?}" | svn commit -m "Version $version" --username "${SVN_USERNAME:?}" \
    --password-from-stdin --no-auth-cache --non-interactive
