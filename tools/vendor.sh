#!/bin/bash
# Third-party libraries of the plugin AI-agent WP Landing Builder: composer + Strauss (namespaces prefixed with
# AsiaDevTeam\LandingBuilder\Vendor\) run on the local PHP (8.5) in a temporary folder; the result
# (vendor-prefixed/ and composer.lock) comes back into the plugin (the repository root). Composer does not need to be
# installed: its latest stable phar is downloaded into the temporary folder and checked by its published SHA-256.
# Usage: tools/vendor.sh [install|update] (default: install from composer.lock; update — resolve versions again
# from composer.json)
set -euo pipefail
cd "$(dirname "$0")/.."
P=$PWD
MODE=${1:-install}
[ "$MODE" = install ] || [ "$MODE" = update ] || { echo "usage: $0 [install|update]" >&2; exit 2; }
FILES=(composer.json)
if [ -f "$P/composer.lock" ] && [ "$MODE" = install ]; then FILES+=(composer.lock); fi

d=$(mktemp -d "${TMPDIR:-/tmp}/trl-vendor.XXXXXX")
trap 'rm -rf -- "$d"' EXIT
trap "exit 130" INT; trap "exit 143" TERM
mkdir "$d/p"
tar -C "$P" -cf - "${FILES[@]}" | tar -C "$d/p" -xf -
(
  cd "$d"
  curl -fsSLo composer.phar https://getcomposer.org/download/latest-stable/composer.phar
  sum=$(curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar.sha256sum | sed "s/ .*//")
  if command -v sha256sum >/dev/null 2>&1; then echo "$sum  composer.phar" | sha256sum -c - >/dev/null
  else echo "$sum  composer.phar" | shasum -a 256 -c - >/dev/null; fi
  cd p
  export COMPOSER_HOME="$d/home"
  php ../composer.phar "$MODE" --no-interaction --no-progress -q >&2
  php vendor/bin/strauss >&2
)
rm -rf "$P/vendor-prefixed"
tar -C "$d/p" -cf - composer.lock vendor-prefixed | tar -C "$P" -xf -
# Strauss misses one class name written as a string in matthiasmullie/minify (JS::__construct): prefix it too
python3 - "$P/vendor-prefixed/matthiasmullie/minify/src/JS.php" <<'PY'
import sys
p = sys.argv[1]
s = open(p).read()
old = "'\\\\MatthiasMullie\\Minify\\\\Minify'"
new = "'\\\\AsiaDevTeam\\LandingBuilder\\Vendor\\MatthiasMullie\\Minify\\\\Minify'"
if old in s:
    open(p, 'w').write(s.replace(old, new))
PY
echo "vendor-prefixed: $(find "$P/vendor-prefixed" -name '*.php' | wc -l | tr -d ' ') php files; composer.lock written"
