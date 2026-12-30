#!/usr/bin/env bash
# Builds dist/turmite.zip, the file for "Upload Extension" in the admin area of Paymenter.
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p dist
rm -f dist/turmite.zip
cp LICENSE Turmite/LICENSE
trap 'rm -f Turmite/LICENSE' EXIT
find Turmite -type f ! -name .DS_Store | LC_ALL=C sort | zip -qX dist/turmite.zip -@
echo dist/turmite.zip
