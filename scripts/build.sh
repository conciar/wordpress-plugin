#!/usr/bin/env bash
# Makes dist/conciar.zip, the file merchants install. Usage: scripts/build.sh v1.2.3
# The version is written into the copy only: in the repository it stays as it is, the tag decides.
set -euo pipefail

version="${1:?Usage: scripts/build.sh v1.2.3}"
version="${version#v}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Not a version: $version" >&2; exit 1; }

cd "$(dirname "$0")/.."
rm -rf dist
mkdir -p dist/conciar
cp -R assets src conciar.php uninstall.php readme.txt LICENSE dist/conciar/
find dist -name .DS_Store -delete

stamp() { # file, sed expression, what must be there afterwards
    sed -E "$2" "$1" > "$1.new" && mv "$1.new" "$1"
    grep -qF -- "$3" "$1" || { echo "Version not found in $1" >&2; exit 1; }
}
stamp dist/conciar/conciar.php "s/^( \* Version: +).*/\1$version/" "Version:           $version"
stamp dist/conciar/conciar.php "s/(define\( 'CONCIAR_VERSION', ')[^']*/\1$version/" "'CONCIAR_VERSION', '$version'"
stamp dist/conciar/readme.txt "s/^(Stable tag: ).*/\1$version/" "Stable tag: $version"

(cd dist && zip -qrX conciar.zip conciar)
echo "dist/conciar.zip ($version)"
