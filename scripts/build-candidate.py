#!/usr/bin/env python3
"""Build or smoke-check a deterministic whitelist FeiMail SMTP candidate ZIP."""

from __future__ import annotations

import argparse
import hashlib
import io
import os
from pathlib import Path
import re
import subprocess
import time
import zipfile

PLUGIN_SLUG = "feimail-smtp"
MAIN_FILE = "feimail-smtp.php"
EXPECTED_UPDATE_URI = "https://updates.wenpai.net/feimail-smtp"

RUNTIME_ROOTS = (
    "assets/",
    "includes/",
    "languages/",
    "lib/wenpai-admin-ui/",
)
REQUIRED_RUNTIME_ROOTS = (
    "assets/",
    "includes/",
    "lib/wenpai-admin-ui/",
)
RUNTIME_FILES = {
    "feimail-smtp.php",
    "readme.txt",
    "uninstall.php",
    "LICENSE",
}
KIT_SKIP_PREFIXES = (
    "lib/wenpai-admin-ui/scripts/",
)
SKIP_FILES = {
    "lib/wenpai-admin-ui/phpcs.xml.dist",
}
FORBIDDEN_PREFIXES = (
    "tests/",
    "scripts/",
    ".git/",
    ".forgejo/",
    ".github/",
    "node_modules/",
    "vendor/",
    "docs/",
    "dist/",
    "prototypes/",
    "lib/plugin-update-checker/",
    "lib/updatepulse-updater/",
)
REQUIRED_RUNTIME_PATHS = (
    "feimail-smtp.php",
    "readme.txt",
    "uninstall.php",
    "LICENSE",
    "lib/wenpai-admin-ui/VERSION",
    "lib/wenpai-admin-ui/php/load.php",
    "lib/wenpai-admin-ui/core/VERSION",
    "lib/wenpai-admin-ui/core/load.php",
    "lib/wenpai-admin-ui/core/Updater/UpdaterClient.php",
    "includes/Abilities.php",
    "includes/Config.php",
    "includes/Db.php",
    "includes/NetworkAdmin.php",
    "includes/NetworkConfig.php",
    "includes/Setting-Page.php",
)


def git(repo: Path, *args: str) -> bytes:
    return subprocess.check_output(("git", "-C", str(repo), *args))


def is_runtime_path(name: str) -> bool:
    if name in SKIP_FILES or name.startswith(KIT_SKIP_PREFIXES) or name.startswith(FORBIDDEN_PREFIXES):
        return False
    if name.endswith((".bak", ".pyc")) or "__pycache__" in name.split("/"):
        return False
    if any(part.startswith(".") for part in name.split("/")):
        return False
    return name in RUNTIME_FILES or name.startswith(RUNTIME_ROOTS)


def collect_runtime_files(repo: Path) -> list[str]:
    selected_set: set[str] = set()
    raw = git(repo, "ls-files", "-z")
    for entry in raw.decode("utf-8").split("\0"):
        if not entry:
            continue
        if is_runtime_path(entry) and (repo / entry).is_file():
            selected_set.add(entry)

    # Also walk untracked runtime roots/files so --check works before git add.
    for rel_file in RUNTIME_FILES:
        if is_runtime_path(rel_file) and (repo / rel_file).is_file():
            selected_set.add(rel_file)
    for root in RUNTIME_ROOTS:
        root_dir = repo / root.rstrip("/")
        if root_dir.is_dir():
            for p in root_dir.rglob("*"):
                if p.is_file():
                    rel = p.relative_to(repo).as_posix()
                    if is_runtime_path(rel):
                        selected_set.add(rel)

    selected = sorted(selected_set, key=lambda p: p.encode("utf-8"))
    for req in REQUIRED_RUNTIME_PATHS:
        if req not in selected:
            raise SystemExit(f"candidate zip missing required runtime file: {req}")
    for root in REQUIRED_RUNTIME_ROOTS:
        if not any(p.startswith(root) for p in selected):
            raise SystemExit(f"candidate zip missing runtime directory: {root}")
    for p in selected:
        if p.startswith(FORBIDDEN_PREFIXES) or p.startswith(KIT_SKIP_PREFIXES) or p in SKIP_FILES:
            raise SystemExit(f"refusing forbidden path in candidate zip: {p}")
    return selected


def validate_metadata(repo: Path, expected_version: str | None = None) -> str:
    plugin_text = (repo / MAIN_FILE).read_text(encoding="utf-8")

    header_ver_m = re.search(r"^\s*\*\s*Version:\s*(\S+)\s*$", plugin_text, re.MULTILINE)
    const_ver_m = re.search(
        r"define\(\s*['\"]FEIMAIL_SMTP_VERSION['\"]\s*,\s*['\"]([^'\"]+)['\"]\s*\)\s*;",
        plugin_text,
    )
    update_uri_m = re.search(r"^\s*\*\s*Update URI:\s*(\S+)\s*$", plugin_text, re.MULTILINE)

    if not header_ver_m:
        raise SystemExit(f"missing Version header in {MAIN_FILE}")
    version = header_ver_m.group(1)
    if not re.fullmatch(r"\d+\.\d+\.\d+(?:\.[0-9]+)?(?:-[0-9A-Za-z.-]+)?", version):
        raise SystemExit(f"invalid semantic version in {MAIN_FILE}: {version}")
    if expected_version and version != expected_version:
        raise SystemExit(f"plugin header Version mismatch: expected {expected_version}, got {version}")

    const_ver = const_ver_m.group(1) if const_ver_m else "<missing>"
    if const_ver != version:
        raise SystemExit(f"FEIMAIL_SMTP_VERSION mismatch: expected {version}, got {const_ver}")

    update_uri = update_uri_m.group(1) if update_uri_m else "<missing>"
    if update_uri != EXPECTED_UPDATE_URI:
        raise SystemExit(f"Update URI must be {EXPECTED_UPDATE_URI}, got {update_uri}")

    return version


def zip_datetime(epoch: int) -> tuple[int, int, int, int, int, int]:
    epoch = max(epoch, 315532800)
    utc = time.gmtime(epoch)
    return (utc.tm_year, utc.tm_mon, utc.tm_mday, utc.tm_hour, utc.tm_min, utc.tm_sec - utc.tm_sec % 2)


def write_deterministic_zip(
    target: Path | io.BytesIO,
    repo: Path,
    files: list[str],
    timestamp: tuple[int, int, int, int, int, int],
) -> list[str]:
    manifest_rows: list[str] = []
    with zipfile.ZipFile(target, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
        for rel in files:
            src = repo / rel
            data = src.read_bytes()
            arcname = f"{PLUGIN_SLUG}/{rel}"
            info = zipfile.ZipInfo(arcname, timestamp)
            info.create_system = 3
            mode = 0o755 if os.access(src, os.X_OK) else 0o644
            info.external_attr = (mode & 0xFFFF) << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            zf.writestr(info, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
            manifest_rows.append(f"{hashlib.sha256(data).hexdigest()}  {len(data)}  {arcname}")
    return manifest_rows


def verify_zip_archive(source: Path | io.BytesIO) -> list[str]:
    with zipfile.ZipFile(source, "r") as zf:
        bad_crc = zf.testzip()
        if bad_crc is not None:
            raise SystemExit(f"corrupted zip entry failed CRC check: {bad_crc}")
        entries = zf.namelist()

    prefix = f"{PLUGIN_SLUG}/"
    for entry in entries:
        if not entry.startswith(prefix):
            raise SystemExit(f"unexpected zip entry outside {prefix}: {entry}")
        rel = entry[len(prefix) :]
        if not rel:
            continue
        if rel in SKIP_FILES or rel.startswith(FORBIDDEN_PREFIXES) or rel.startswith(KIT_SKIP_PREFIXES):
            raise SystemExit(f"forbidden path leaked into zip: {entry}")
        if rel == "README.md" or any(part.startswith(".") for part in rel.split("/")):
            raise SystemExit(f"hidden or non-runtime path leaked into zip: {entry}")
    for req in REQUIRED_RUNTIME_PATHS:
        if f"{prefix}{req}" not in entries:
            raise SystemExit(f"verified zip missing required path: {prefix}{req}")
    return entries


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--version", default=None, help="Assert plugin Version header matches this version.")
    ap.add_argument("--output", "-o", type=Path, default=None, help="Output ZIP path.")
    ap.add_argument("--check", action="store_true", help="Smoke-check whitelist & in-memory ZIP without writing files.")
    args = ap.parse_args(argv)

    repo = Path(__file__).resolve().parents[1]
    version = validate_metadata(repo, args.version)
    files = collect_runtime_files(repo)

    epoch = int(os.environ.get("SOURCE_DATE_EPOCH") or git(repo, "log", "-1", "--format=%ct").decode().strip())
    ts = zip_datetime(epoch)

    if args.check:
        buf = io.BytesIO()
        write_deterministic_zip(buf, repo, files, ts)
        buf.seek(0)
        entries = verify_zip_archive(buf)
        print(f"OK build-candidate --check: slug={PLUGIN_SLUG} version={version} files={len(entries)}")
        return 0

    out = args.output or (repo / "dist" / f"{PLUGIN_SLUG}-{version}-candidate.zip")
    out.parent.mkdir(parents=True, exist_ok=True)
    if out.exists():
        out.unlink()

    manifest_rows = write_deterministic_zip(out, repo, files, ts)
    entries = verify_zip_archive(out)
    zip_sha = hashlib.sha256(out.read_bytes()).hexdigest()

    sha_path = out.with_name(out.name + ".sha256")
    sha_path.write_text(f"{zip_sha}  {out.name}\n", encoding="utf-8")

    manifest_path = out.with_suffix(".manifest.txt")
    manifest_path.write_text("\n".join(manifest_rows) + "\n", encoding="utf-8")

    print(f"Built {out} (version={version}, files={len(entries)}, sha256={zip_sha})")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
