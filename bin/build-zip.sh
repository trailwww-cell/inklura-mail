#!/usr/bin/env bash
#
# build-zip.sh — package inklura-mail into a WordPress-installable ZIP whose
# top-level folder is `inklura-mail/` (so WP installs/updates it into
# wp-content/plugins/inklura-mail/). Used to attach the asset to a GitHub
# release (the updater's download_url points at the release ZIP).
#
#   bin/build-zip.sh [output.zip]     # default: ./inklura-mail.zip
#
set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$REPO/inklura-mail.zip}"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

mkdir -p "$STAGE/inklura-mail"

# Runtime files + the docs users want; no dev tooling.
rsync -a \
	--exclude '.git' \
	--exclude '.github' \
	--exclude 'tests' \
	--exclude 'bin' \
	--exclude 'node_modules' \
	--exclude 'vendor' \
	--exclude 'composer.json' \
	--exclude 'composer.lock' \
	--exclude 'phpcs.xml' \
	--exclude '.gitignore' \
	--exclude '*.zip' \
	"$REPO"/ "$STAGE/inklura-mail/"

rm -f "$OUT"
( cd "$STAGE" && zip -qr "$OUT" inklura-mail )

VER="$(grep -m1 "Version:" "$REPO/inklura-mail.php" | tr -dc '0-9.')"
echo "Built $OUT (inklura-mail v$VER)"
unzip -l "$OUT" | tail -n +2 | head -12
