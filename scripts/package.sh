#!/bin/sh
# Builds altly.zip exactly as a release does. Usage: scripts/package.sh [output folder]
set -eu
cd "$(dirname "$0")/.."
OUT=$(mkdir -p "${1:-dist}" && cd "${1:-dist}" && pwd)
STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT

test -f build/index.js || { echo "Run 'npm ci && npm run build' first." >&2; exit 1; }
mkdir "$STAGE/altly"
cp -R altly.php uninstall.php includes build languages readme.txt CHANGELOG.md LICENSE composer.json composer.lock "$STAGE/altly/"
(cd "$STAGE/altly" && composer install --no-dev --no-interaction --no-progress --prefer-dist --quiet && rm -f composer.json composer.lock)
find "$STAGE/altly" \( -name .git -o -name .DS_Store -o -name '*.map' -o -name .gitkeep \) -exec rm -rf {} +
rm -f "$OUT/altly.zip"
(cd "$STAGE" && find altly -type f | LC_ALL=C sort | zip -qX "$OUT/altly.zip" -@)
unzip -tq "$OUT/altly.zip"
