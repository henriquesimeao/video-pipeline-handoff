#!/bin/sh
# T21 animation spike: downloads the pinned libraries of libs.lock.json with `npm pack`, checks the sha256 of every
# tarball and of every file taken from it, and copies those files (with their LICENSE) into each composition's
# lib/ folder (gitignored). Compositions load them from lib/ only: nothing comes from a CDN at render time.
#
# Runs inside the renderer image (npm, node). /srv/renderer is a read-only bind mount, so:
#
# - with the spike folder mounted writable, the files go straight into place:
#     docker compose run --rm --no-deps -v "$PWD/renderer/spikes/animation:/srv/renderer/spikes/animation" \
#       renderer sh spikes/animation/fetch-libs.sh
#
# - otherwise they are staged on the media volume (FETCH_LIBS_STAGE, default
#   /var/www/html/storage/app/spikes/animation/libs) and the app container, which mounts the checkout read-write,
#   copies them into place:
#     docker compose run --rm --no-deps renderer sh spikes/animation/fetch-libs.sh
#     docker compose run --rm --no-deps app cp -R storage/app/spikes/animation/libs/. renderer/spikes/animation/
#
# run.mjs checks the lib/ files against the same sha256 values before every render, so a copy that went wrong is
# never rendered. A lock entry with an empty sha256 is reported with the value found and nothing is copied.
set -eu

here=$(cd "$(dirname "$0")" && pwd)
lock="$here/libs.lock.json"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT INT TERM

if [ -w "$here" ]; then
  target="$here"
else
  target="${FETCH_LIBS_STAGE:-/var/www/html/storage/app/spikes/animation/libs}"
  mkdir -p "$target"
fi

# "<index> <name> <version> <tarball sha256 or ->", one line per package.
node -e '
  const lock = JSON.parse(require("fs").readFileSync(process.argv[1], "utf8"));
  lock.packages.forEach((p, i) => console.log([i, p.name, p.version, p.tarball_sha256 || "-"].join(" ")));
' "$lock" > "$work/packages.txt"

# "<index> <source> <sha256 or -> <destination>", one line per file. Destinations stay inside <composition>/lib/.
node -e '
  const lock = JSON.parse(require("fs").readFileSync(process.argv[1], "utf8"));
  const safe = /^[a-z0-9_]+\/lib\/[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/;
  lock.packages.forEach((p, i) => p.files.forEach((f) => {
    if (!safe.test(f.dest) || f.dest.split("/").includes("..") || f.src.split("/").includes("..")) {
      console.error("unsafe path in lock: " + f.src + " -> " + f.dest);
      process.exit(1);
    }
    console.log([i, f.src, f.sha256 || "-", f.dest].join(" "));
  }));
' "$lock" > "$work/files.txt"

missing=0
while read -r index name version expected; do
  mkdir -p "$work/tgz/$index" "$work/pkg/$index"
  npm pack --silent --cache "$work/npm-cache" --pack-destination "$work/tgz/$index" "$name@$version" > /dev/null
  tarball=$(find "$work/tgz/$index" -name '*.tgz' | head -n 1)
  actual=$(sha256sum "$tarball" | cut -d ' ' -f 1)
  if [ "$expected" = "-" ]; then
    echo "unpinned: $name@$version tarball_sha256 = $actual"
    missing=1
  elif [ "$actual" != "$expected" ]; then
    echo "sha256 mismatch: $name@$version tarball: expected $expected, got $actual" >&2
    exit 1
  else
    echo "ok: $name@$version $(basename "$tarball") sha256 $actual"
  fi
  # npm tarballs keep everything under package/.
  tar -xzf "$tarball" -C "$work/pkg/$index" --strip-components=1
done < "$work/packages.txt"

while read -r index src expected dest; do
  file="$work/pkg/$index/$src"
  if [ ! -f "$file" ]; then
    echo "missing in the tarball: $src" >&2
    exit 1
  fi
  actual=$(sha256sum "$file" | cut -d ' ' -f 1)
  if [ "$expected" = "-" ]; then
    echo "unpinned: $src -> $dest sha256 = $actual"
    missing=1
  elif [ "$actual" != "$expected" ]; then
    echo "sha256 mismatch: $src: expected $expected, got $actual" >&2
    exit 1
  fi
done < "$work/files.txt"

if [ "$missing" -ne 0 ]; then
  echo "libs.lock.json has unpinned entries: fill in the values above; nothing was copied." >&2
  exit 2
fi

# Every check passed: replace the lib/ folders with the verified files.
cut -d ' ' -f 4 "$work/files.txt" | cut -d '/' -f 1-2 | sort -u | while read -r libdir; do
  rm -rf "${target:?}/$libdir"
done
while read -r index src expected dest; do
  mkdir -p "$(dirname "$target/$dest")"
  cp "$work/pkg/$index/$src" "$target/$dest"
  echo "copied: $target/$dest"
done < "$work/files.txt"

if [ "$target" != "$here" ]; then
  echo "staged on the media volume (the spike folder is read-only here); copy into place with:"
  echo "  docker compose run --rm --no-deps app cp -R storage/app/spikes/animation/libs/. renderer/spikes/animation/"
fi
