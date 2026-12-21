#!/usr/bin/env bash
set -euo pipefail

# Release Plugin Check for FeiMail SMTP (self-hosted Update URI: https://updates.wenpai.net/feimail-smtp).
PLUGIN_SLUG="feimail-smtp"
IGNORE_CODES="plugin_updater_detected"
ZIP_PATH=""
UNPACK_ONLY=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    feimail-smtp) PLUGIN_SLUG="$1"; shift ;;
    --zip=*) ZIP_PATH="${1#--zip=}"; shift ;;
    --zip) ZIP_PATH="${2:-}"; shift 2 ;;
    --unpack-only) UNPACK_ONLY=1; shift ;;
    *) shift ;;
  esac
done

REPO_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP_BASE="${TMPDIR:-/tmp}"
TMP_BASE="${TMP_BASE%/}"
STAGE=""
BUILT_TMP_ZIP=""

cleanup() {
  if [[ -n "$BUILT_TMP_ZIP" ]]; then
    rm -f "$BUILT_TMP_ZIP" "${BUILT_TMP_ZIP}.sha256" "${BUILT_TMP_ZIP%.zip}.manifest.txt"
  fi
  if [[ -n "$STAGE" && -d "$STAGE" ]]; then
    python3 -c "import shutil, sys; shutil.rmtree(sys.argv[1], ignore_errors=True)" "$STAGE"
  fi
}
trap cleanup EXIT

audit_unpacked_tree() {
  local dir="$1"
  [[ -f "$dir/feimail-smtp.php" ]] || { echo "unpacked zip missing feimail-smtp.php" >&2; exit 2; }
  [[ -f "$dir/uninstall.php" ]] || { echo "unpacked zip missing uninstall.php" >&2; exit 2; }
  [[ -f "$dir/LICENSE" ]] || { echo "unpacked zip missing LICENSE" >&2; exit 2; }
  [[ -f "$dir/lib/wenpai-admin-ui/php/load.php" ]] || { echo "unpacked zip missing lib/wenpai-admin-ui/php/load.php" >&2; exit 2; }
  [[ -f "$dir/lib/wenpai-admin-ui/core/load.php" ]] || { echo "unpacked zip missing lib/wenpai-admin-ui/core/load.php" >&2; exit 2; }
  [[ -f "$dir/lib/wenpai-admin-ui/core/Updater/UpdaterClient.php" ]] || { echo "unpacked zip missing UpdaterClient.php" >&2; exit 2; }

  local forbidden
  for forbidden in tests scripts docs .git .forgejo .github node_modules vendor dist prototypes README.md lib/plugin-update-checker lib/updatepulse-updater lib/wenpai-admin-ui/scripts lib/wenpai-admin-ui/phpcs.xml.dist; do
    if [[ -e "$dir/$forbidden" ]]; then
      echo "forbidden non-runtime entry found in unpacked candidate zip: $forbidden" >&2
      exit 2
    fi
  done

  if find "$dir" -name '.*' -print -quit | grep -q .; then
    echo "hidden dotfile found in unpacked candidate zip" >&2
    exit 2
  fi
}

if [[ -z "$ZIP_PATH" ]]; then
  ver="$(php -r 'preg_match("/^\s*\*\s*Version:\s*(\S+)/m", file_get_contents($argv[1]), $m); echo $m[1] ?? "";' "$REPO_ROOT/feimail-smtp.php")"
  [[ -n "$ver" ]] || { echo "failed to read Version from feimail-smtp.php" >&2; exit 2; }
  BUILT_TMP_ZIP="${TMP_BASE}/${PLUGIN_SLUG}-${ver}-pcp-$$.zip"
  ZIP_PATH="$BUILT_TMP_ZIP"
  python3 "$REPO_ROOT/scripts/build-candidate.py" --version "$ver" --output "$ZIP_PATH" >/dev/null
fi
[[ -f "$ZIP_PATH" ]] || { echo "candidate zip missing: $ZIP_PATH" >&2; exit 2; }

STAGE="$(mktemp -d "${TMP_BASE}/feimail-smtp-pcp.XXXXXX")"
unzip -q -o "$ZIP_PATH" -d "$STAGE"
[[ -d "$STAGE/$PLUGIN_SLUG" ]] || { echo "zip missing $PLUGIN_SLUG/ root directory" >&2; exit 2; }
audit_unpacked_tree "$STAGE/$PLUGIN_SLUG"
FILE_COUNT="$(find "$STAGE/$PLUGIN_SLUG" -type f | wc -l | tr -d ' ')"
echo "OK (--unpack-only=${UNPACK_ONLY}): $ZIP_PATH unpacked cleanly ($FILE_COUNT runtime files, ignore-codes=$IGNORE_CODES)"
