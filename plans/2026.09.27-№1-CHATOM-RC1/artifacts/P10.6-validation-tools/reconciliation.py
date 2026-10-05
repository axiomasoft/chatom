#!/usr/bin/env python3
"""Check P10.6 retired-wire matches against individually audited occurrences."""

from __future__ import annotations

import argparse
from collections import Counter
import json
from pathlib import Path
import re
import subprocess
import sys


PATTERN = r""""event_id"|'event_id'|X-Chatom-|"actor_id"|occurred_at|ChatomErrorBody|application/json\b.*error"""
EXCLUSIONS = re.compile(r"UPGRADING.md|CHANGELOG.md|/vendor/|node_modules")
EXTENSIONS = ("php", "ts", "vue", "tsx", "md", "json")
SCOPES = ("packages", "docs", "examples", "apps", "tests")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[4])
    parser.add_argument("--allowlist", type=Path, default=Path(__file__).with_name("allowlist.json"))
    args = parser.parse_args()
    root = args.root.resolve()

    try:
        document = json.loads(args.allowlist.read_text())
        if document.get("schema_version") != "chatom-p10.6-reconciliation/v1":
            raise ValueError("unsupported allowlist schema")
        entries = document["entries"]
        accepted = {}
        for entry in entries:
            key = (entry["path"], entry["text"])
            if key in accepted:
                raise ValueError(f"duplicate allowlist entry: {key[0]} {key[1]!r}")
            if not all(isinstance(entry[field], str) and entry[field] for field in ("path", "text", "category", "reason")):
                raise ValueError("allowlist entries require nonempty path/text/category/reason")
            if not isinstance(entry["count"], int) or isinstance(entry["count"], bool) or entry["count"] < 1:
                raise ValueError("allowlist count must be a positive integer")
            path = Path(entry["path"])
            if path.is_absolute() or ".." in path.parts or not path.parts or path.parts[0] not in SCOPES:
                raise ValueError(f"invalid allowlist path: {entry['path']}")
            accepted[key] = entry

        # Keep the item-spec's exact GNU grep ERE and include/exclude semantics.
        result = subprocess.run(
            ["grep", "-rnE", PATTERN, *SCOPES, *(f"--include=*.{extension}" for extension in EXTENSIONS)],
            cwd=root, capture_output=True, text=True, check=False,
        )
        if result.returncode not in (0, 1):
            raise RuntimeError(f"grep failed with exit {result.returncode}: {result.stderr.strip()}")

        rows = []
        for line in result.stdout.splitlines():
            if EXCLUSIONS.search(line):
                continue
            path, number, content = line.split(":", 2)
            rows.append((path, int(number), content))

        observed = Counter((path, content) for path, _, content in rows)
        used = Counter()
        unexplained = 0
        for path, number, content in rows:
            key = (path, content)
            entry = accepted.get(key)
            used[key] += 1
            justified = entry is not None and used[key] <= entry["count"]
            if not justified:
                unexplained += 1
            record = {"status": "justified" if justified else "unexplained", "path": path, "line": number, "text": content}
            if justified:
                record.update(category=entry["category"], reason=entry["reason"])
            print(json.dumps(record, ensure_ascii=False))

        stale = 0
        for key, entry in accepted.items():
            missing = max(0, entry["count"] - observed[key])
            if missing:
                stale += missing
                print(json.dumps({"status": "stale-justification", "path": key[0], "text": key[1], "missing": missing, "category": entry["category"]}, ensure_ascii=False))

        print(f"raw={len(rows)} justified={len(rows) - unexplained} unexplained={unexplained} stale={stale}")
        return 0 if unexplained == 0 and stale == 0 else 1
    except (OSError, ValueError, KeyError, TypeError, RuntimeError) as exc:
        print(f"reconciliation gate failed: {exc}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
