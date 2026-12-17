#!/usr/bin/env bash
# Baut das Installationspaket telegramplaner-<Version>.tar.gz und die SHA-256-Prüfsumme.
# Aufruf aus dem Repository nach „npm ci && npm run build“:  scripts/package.sh [Zielordner]
set -euo pipefail
cd "$(dirname "$0")/.."
VERSION=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -1)
[ -n "$VERSION" ] || { echo "Keine Version in appinfo/info.xml gefunden." >&2; exit 1; }
[ -f js/telegramplaner-main.mjs ] || { echo "Die Oberfläche ist nicht gebaut. Erst: npm ci && npm run build" >&2; exit 1; }
OUT=${1:-dist}
mkdir -p "$OUT"
STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT
mkdir "$STAGE/telegramplaner"
tar --exclude=./node_modules --exclude=./.git --exclude=./.github --exclude=./dist \
	--exclude='./js/*.map' --exclude='*.tar.gz' --exclude='*.sha256' -cf - . | tar -xf - -C "$STAGE/telegramplaner"
NAME="telegramplaner-$VERSION.tar.gz"
tar -C "$STAGE" --owner=0 --group=0 --numeric-owner --sort=name --mode='u+rwX,go+rX,go-w' -czf "$OUT/$NAME" telegramplaner
( cd "$OUT" && sha256sum "$NAME" > "$NAME.sha256" )
echo "$OUT/$NAME"
