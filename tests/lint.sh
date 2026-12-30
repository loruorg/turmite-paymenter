#!/usr/bin/env bash
# Checks the code style and the types with the tools and the rules of Paymenter.
#
#   lint.sh DIR    DIR has a Paymenter checkout with its dev packages (composer install). The script copies the extension into it.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
cd "${1:?folder of a Paymenter checkout}"
rm -rf extensions/Gateways/Turmite
cp -R "$root/Turmite" extensions/Gateways/Turmite
cp "$root/phpstan.neon" phpstan-turmite.neon
vendor/bin/pint --test extensions/Gateways/Turmite
vendor/bin/pint --test --config pint.json "$root/tests"
vendor/bin/phpstan analyse --no-progress --memory-limit=2G -c phpstan-turmite.neon
