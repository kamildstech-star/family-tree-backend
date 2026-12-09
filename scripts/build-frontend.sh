#!/usr/bin/env bash
# Build a separate frontend checkout for this same-origin Laravel application.
set -euo pipefail
backend=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
frontend=$(cd -- "${1:-$backend/../family-tree-frontend}" && pwd)
if [[ ! -f "$frontend/package-lock.json" || ! -f "$frontend/src/app.ts" ]]; then
  echo "Pass the path to the Family Tree frontend checkout." >&2
  exit 1
fi
stage=$(mktemp -d "${TMPDIR:-/tmp}/family-tree-assets.XXXXXX")
manifest_tmp=""
trap 'rm -rf -- "$stage"; if [[ -n "$manifest_tmp" ]]; then rm -f -- "$manifest_tmp"; fi' EXIT
(cd "$frontend"; npm ci --include=dev; FT_BUILD_DIR="$stage" npm run build)
node --input-type=module - "$stage/manifest.json" <<'JS'
import fs from 'node:fs';
const manifest = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
if (!manifest['src/app.ts']?.isEntry) throw new Error('Missing src/app.ts entry in the frontend manifest');
JS
install -d "$backend/public/build"
# Keep assets from the previous release for browser tabs that are still open.
cp -R -- "$stage/assets" "$backend/public/build/"
manifest_tmp=$(mktemp "$backend/public/build/.manifest.XXXXXX")
install -m 644 "$stage/manifest.json" "$manifest_tmp"
mv -f -- "$manifest_tmp" "$backend/public/build/manifest.json"
manifest_tmp=""
printf 'Family Tree frontend assets installed.\n'
