#!/usr/bin/env bash
# Gate E - REST API coverage + catalogue, on a COMBO dev site (Free + Pro active).
#
#   bash bin/rest-api-gate.sh reach   every route has a permission_callback and
#                                     every GET answers without a 5xx
#                                     (tests/audit/rest-reachability.php)
#   bash bin/rest-api-gate.sh fresh   regenerate docs/api/openapi.json from the
#                                     live routes and fail if it changed
#                                     (bin/gen-openapi.php)
#
# Both run with bin/openapi-all-features.php preloaded, so feature-gated routes
# (Messages, competitions, connectors, stories, streaks) are covered whatever the
# site has switched on. That preload only adds filters for the one process.
#
# Environment (same as bin/boot-matrix-smoke.sh):
#   MVS_WP        command that runs WP-CLI on the site, e.g.
#                 "docker exec -i mv271-wpcli-1 wp --allow-root"
#   MVS_WP_PATH   shorthand for MVS_WP="wp --path=$MVS_WP_PATH"
#
# The site must load THIS checkout (bind mount or symlink): the generator writes
# into the plugin directory the site loads, and a probe file proves it is this one.
#
# Exit: 0 pass, 1 gate failed, 2 setup problem.
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MODE="${1:-}"
WP="${MVS_WP:-}"
if [ -z "$WP" ] && [ -n "${MVS_WP_PATH:-}" ]; then
	WP="wp --path=$MVS_WP_PATH"
fi
if [ -z "$WP" ]; then
	echo "rest-api-gate: set MVS_WP or MVS_WP_PATH" >&2
	exit 2
fi
case "$MODE" in reach|fresh) ;; *) echo "usage: rest-api-gate.sh reach|fresh" >&2; exit 2 ;; esac

# Where the site loads Free from, and proof that it is this checkout.
REMOTE="$($WP eval 'echo untrailingslashit( MVS_PLUGIN_DIR );' 2>/dev/null | tail -1)"
if [ -z "$REMOTE" ]; then
	echo "rest-api-gate: MVS_PLUGIN_DIR not defined on the site (is WPMediaVerse active?)" >&2
	exit 2
fi
PROBE="docs/api/.gate-e-probe"
TOKEN="$$-$RANDOM"
printf '%s' "$TOKEN" > "$ROOT/$PROBE"
# A shared folder (Docker on a Mac) can show a new file a moment late, so give it a few tries.
for _ in 1 2 3 4 5; do
	SEEN="$($WP eval "echo (string) @file_get_contents( '$REMOTE/$PROBE' );" 2>/dev/null | tail -1)"
	[ "$SEEN" = "$TOKEN" ] && break
	sleep 1
done
rm -f "$ROOT/$PROBE"
if [ "$SEEN" != "$TOKEN" ]; then
	echo "rest-api-gate: the site loads WPMediaVerse from $REMOTE, which is not this checkout ($ROOT)" >&2
	exit 2
fi

PRELOAD="--require=$REMOTE/bin/openapi-all-features.php"

if [ "$MODE" = "reach" ]; then
	$WP "$PRELOAD" eval-file "$REMOTE/tests/audit/rest-reachability.php"
	exit $?
fi

# fresh: compare against the working-tree copy (what gets committed), so an
# untracked or edited spec is judged too, not only the last commit.
SPEC="$ROOT/docs/api/openapi.json"
if [ ! -f "$SPEC" ]; then
	echo "docs/api/openapi.json is missing - generate it: $WP "$PRELOAD" eval-file $REMOTE/bin/gen-openapi.php" >&2
	exit 1
fi
BEFORE="$(mktemp)"
trap 'rm -f "$BEFORE"' EXIT
cp "$SPEC" "$BEFORE"
$WP "$PRELOAD" eval-file "$REMOTE/bin/gen-openapi.php" || exit 1
if ! diff -u "$BEFORE" "$SPEC" > /dev/null; then
	diff -u "$BEFORE" "$SPEC" | head -40
	echo "docs/api/openapi.json was stale: a route changed without a catalogue refresh. The regenerated file is in place; review and commit it." >&2
	exit 1
fi
echo "docs/api/openapi.json is fresh."
