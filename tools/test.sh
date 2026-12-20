#!/bin/bash
# Unit tests of the plugin AI-agent WP Landing Builder on the local PHP (8.5), in a temporary folder.
#   tools/test.sh                   — all tests (tests/unit)
#   tools/test.sh tests/unit/Core   — a test file or folder
#   tools/test.sh <filter>          — PHPUnit --filter: name of a test or class, a regular expression
#   tools/test.sh --<option> …      — PHPUnit arguments as they are (--testdox, --list-tests, --group …)
# Output and exit code — those of PHPUnit. Settings — phpunit.xml.dist, WordPress stubs — tests/stubs/.
set -euo pipefail
cd "$(dirname "$0")/.."

# PHPUnit 13.5 — the latest stable on 2026-12-19, requires PHP >= 8.4 (https://phpunit.de/supported-versions.html).
# SHA-256 — the one published on https://phar.phpunit.de/ for this file. A new version — update both lines.
PHPUNIT_VERSION=13.5.4
PHPUNIT_SHA256=e978f66df57964888cc98c6a7734b4a4cdde7b87110f4a387603ed186c144f0b
# folder of the plugin in the temporary copy: as in WordPress (plugin_basename() — ai-agent-wp-landing-builder/<main file>)
SLUG=ai-agent-wp-landing-builder

# 1. PHPUnit arguments: options as they are; an existing path — as a path; anything else — --filter.
ARGS=()
if [ $# -gt 0 ]; then
  first=${1#"$PWD"/}
  case "$first" in
    -*) ARGS=("$@") ;;
    *)  if [ -e "$first" ]; then ARGS=("$first" "${@:2}"); else ARGS=(--filter "$1" "${@:2}"); fi ;;
  esac
fi
[ -t 1 ] && ARGS=(--colors=always ${ARGS[@]+"${ARGS[@]}"})

# 2. What goes into the temporary copy: settings, tests and the code of the plugin (the repository root).
FILES=(phpunit.xml.dist tests "$SLUG.php" uninstall.php composer.json composer.lock src assets data languages vendor-prefixed)

# 3. PHPUnit from ~/.cache/trl (missing or a wrong checksum — download into a temporary file, check it and rename
#    it into place: mv is atomic, parallel runs do not disturb each other), run in a temporary folder. The temporary
#    file and folder are removed on any exit (also on Ctrl-C, hang-up, kill).
c=$HOME/.cache/trl; p=$c/phpunit-$PHPUNIT_VERSION.phar
t=""; d=""
cleanup() { if [ -n "$t" ]; then rm -f -- "$t"; fi; if [ -n "$d" ]; then rm -rf -- "$d"; fi; }
trap cleanup EXIT
trap "exit 129" HUP; trap "exit 130" INT; trap "exit 143" TERM
ok() {
  if command -v sha256sum >/dev/null 2>&1; then echo "$PHPUNIT_SHA256  $1" | sha256sum -c --status -
  else echo "$PHPUNIT_SHA256  $1" | shasum -a 256 -c --status -; fi
}
if ! { [ -f "$p" ] && ok "$p"; }; then
  mkdir -p "$c" && chmod 700 "$c" && t=$(mktemp "$c/.phpunit-$PHPUNIT_VERSION.XXXXXX") || exit 2
  if ! curl -fsSL --retry 2 -o "$t" "https://phar.phpunit.de/phpunit-$PHPUNIT_VERSION.phar" || ! ok "$t"; then
    echo "PHPUnit $PHPUNIT_VERSION: not downloaded from phar.phpunit.de or its SHA-256 differs from the published one" >&2; exit 2
  fi
  mv -f -- "$t" "$p" || exit 2
  t=""
fi
d=$(mktemp -d) || exit 2
mkdir "$d/$SLUG" || exit 2
COPYFILE_DISABLE=1 tar --exclude=.DS_Store -cf - "${FILES[@]}" | tar -xf - -C "$d/$SLUG" || exit 2
cd "$d/$SLUG" || exit 2
rc=0
php "$p" ${ARGS[@]+"${ARGS[@]}"} || rc=$?
exit $rc
