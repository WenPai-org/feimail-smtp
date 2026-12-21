#!/usr/bin/env python3
"""Public docs gate for FeiMail SMTP: forbid internal drafts/runbooks in public repo trees."""

from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[1]
CANDIDATES = (
    Path.home() / "Projects/linuxjoy/scripts/wenpai/wenpai-public-docs-gate.py",
    Path("/Users/feibisi-studio/Projects/linuxjoy/scripts/wenpai/wenpai-public-docs-gate.py"),
)
FORBIDDEN_BASENAMES = {"APPROVAL.md", "HANDOFF.md", "MEMORY.md", "CLAUDE.md"}
FORBIDDEN_DOCS_PREFIXES = (
    "docs/ops/",
    "docs/qa/",
    "docs/release/",
    "docs/audits/",
    "docs/ai-context/",
    "docs/admin-ui-",
    "docs/dev/",
    "docs/plans/",
    "docs/systems/",
)
FORBIDDEN_NAME_RE = re.compile(
    r"(?i)(^|/)(sop[-_]|packaging\.md|after-gate|changelog-draft|"
    r"feicode-.*approval|release-closeout|full-audit|session-brief|write.gate)"
)
SKIP_DIRS = {".git", "node_modules", "vendor", "lib", "dist", ".forgejo", ".github"}


def list_repo_files(cwd: Path) -> list[str]:
    out = subprocess.check_output(["git", "-C", str(cwd), "ls-files", "-z"], stderr=subprocess.DEVNULL)
    tracked = [p for p in out.decode("utf-8", errors="ignore").split("\0") if p]
    seen = set(tracked)
    for bname in FORBIDDEN_BASENAMES:
        cand = cwd / bname
        if cand.is_file() and bname not in seen:
            tracked.append(bname)
            seen.add(bname)
    return sorted(tracked)


def classify(rel: str) -> str | None:
    if rel == "docs/README.md":
        return None
    name = Path(rel).name
    if name in FORBIDDEN_BASENAMES:
        return f"forbidden basename {name}"
    if rel.startswith("docs/"):
        for prefix in FORBIDDEN_DOCS_PREFIXES:
            if rel.startswith(prefix):
                return f"internal docs prefix {prefix.rstrip('/')}"
        return "docs/ may only contain README.md on public product repos"
    if FORBIDDEN_NAME_RE.search(rel):
        if name.lower() in {"readme.md", "readme.txt", "license", "license.md"} or rel.startswith("lib/"):
            return None
        return "path looks like an internal runbook"
    return None


def standalone_scan(cwd: Path) -> list[dict[str, str]]:
    hits: list[dict[str, str]] = []
    for rel in list_repo_files(cwd):
        parts = Path(rel).parts
        if parts and parts[0] in SKIP_DIRS:
            continue
        reason = classify(rel)
        if reason:
            hits.append({"path": rel, "reason": reason})
    return sorted(hits, key=lambda h: h["path"])


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--cwd", default=str(REPO_ROOT), help="Product repository root.")
    ap.add_argument("--json", action="store_true", help="Emit JSON result.")
    args = ap.parse_args(argv)
    cwd = Path(args.cwd).resolve()
    hits = standalone_scan(cwd)
    payload = {
        "ok": not hits,
        "command": "public-docs-gate",
        "schema_version": 1,
        "cwd": str(cwd),
        "violations": hits,
    }
    if args.json:
        print(json.dumps(payload, ensure_ascii=False))
    elif hits:
        print(f"FAIL public-docs-gate ({len(hits)}):", file=sys.stderr)
        for item in hits:
            print(f"  {item['path']}: {item['reason']}", file=sys.stderr)
    else:
        print("OK public-docs-gate (blocking=0)")
    return 0 if not hits else 1


if __name__ == "__main__":
    raise SystemExit(main())
