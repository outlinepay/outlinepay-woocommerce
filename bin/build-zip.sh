#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT_DIR="${1:-$ROOT_DIR/dist}"
SLUG="outlinepay-for-woocommerce"
MAIN_FILE="$ROOT_DIR/$SLUG.php"

if [[ ! -f "$MAIN_FILE" ]]; then
	echo "error: missing $MAIN_FILE" >&2
	exit 1
fi

VERSION="$(sed -n 's/^ \* Version:[[:space:]]*//p' "$MAIN_FILE" | head -n 1 | tr -d '[:space:]')"
if [[ -z "$VERSION" ]]; then
	echo "error: could not parse Version header from $MAIN_FILE" >&2
	exit 1
fi

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

ARCHIVE_DIR="$TMP_DIR/archive"
STAGE_ROOT="$TMP_DIR/stage"
STAGE_DIR="$STAGE_ROOT/$SLUG"
mkdir -p "$ARCHIVE_DIR" "$STAGE_DIR" "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"

git -C "$ROOT_DIR" archive HEAD | tar -x -C "$ARCHIVE_DIR"

rsync -a --exclude-from="$ROOT_DIR/.distignore" "$ARCHIVE_DIR/" "$STAGE_DIR/"

DOTFILES="$(find "$STAGE_DIR" -name '.*' -print)"
if [[ -n "$DOTFILES" ]]; then
	echo "error: staged plugin contains dotfiles:" >&2
	echo "$DOTFILES" >&2
	exit 1
fi

ZIP_PATH="$OUT_DIR/$SLUG-$VERSION.zip"
rm -f "$ZIP_PATH"

if command -v zip >/dev/null 2>&1; then
	(cd "$STAGE_ROOT" && zip -qr "$ZIP_PATH" "$SLUG")
else
	python3 - "$STAGE_ROOT" "$SLUG" "$ZIP_PATH" <<'PY'
import os
import sys
import zipfile

stage_root, slug, zip_path = sys.argv[1], sys.argv[2], sys.argv[3]
target = os.path.join(stage_root, slug)

with zipfile.ZipFile(zip_path, "w", compression=zipfile.ZIP_DEFLATED) as zf:
    for dirpath, dirnames, filenames in os.walk(target):
        dirnames.sort()
        filenames.sort()
        for name in filenames:
            full = os.path.join(dirpath, name)
            rel = os.path.relpath(full, stage_root)
            zf.write(full, rel)
PY
fi

echo "$ZIP_PATH"
