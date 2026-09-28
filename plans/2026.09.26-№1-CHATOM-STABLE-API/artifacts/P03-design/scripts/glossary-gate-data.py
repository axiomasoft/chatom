#!/usr/bin/env python3
"""Build tests/Arch/glossary-forbidden.json (P03.5 glossary gate data). Run from the repo root:

    python3 <this>            # writes the file (deterministic, sorted)
    python3 <this> --check    # exit 1 if the committed file differs from a fresh build

Sources (plan-owned, read once; the product test reads only the generated JSON):
  * `php <plan>/artifacts/P03-design/scripts/rename-terms.php patterns` — compiled regexes of every
    rename rule without a path scope (scoped rules such as X02 are file-local, not global bans);
  * `<plan>/root/glossary.md`, fenced ```yaml block whose first line is `# chatom-glossary-v1`
    or that follows the marker `chatom-glossary-v1` — every `forbidden` synonym not already
    matched by a rule regex becomes a case-insensitive whole-word ban;
  * `<plan>/artifacts/P03/glossary-allow.tsv` (optional; `path<TAB>regex<TAB>reason`) — the only
    allowlist, filled only by research/P03-design.md D-P03-20.
"""
import json
import re
import subprocess
import sys
from pathlib import Path

import yaml

ROOT = Path.cwd()
PLAN = ROOT / "plans" / "2026.09.26-№1-CHATOM-STABLE-API"
OUT = ROOT / "tests" / "Arch" / "glossary-forbidden.json"


def rule_patterns():
    raw = subprocess.run(
        ["php", str(PLAN / "artifacts/P03-design/scripts/rename-terms.php"), "patterns"],
        check=True, capture_output=True, text=True, cwd=ROOT,
    ).stdout
    return [r for r in json.loads(raw) if r["scope"] == ""]


def glossary_block():
    text = (PLAN / "root" / "glossary.md").read_text(encoding="utf-8")
    for m in re.finditer(r"```ya?ml\n(.*?)```", text, re.S):
        body = m.group(1)
        before = text[max(0, m.start() - 200):m.start()]
        if "chatom-glossary-v1" in body.splitlines()[0] or "chatom-glossary-v1" in before:
            data = yaml.safe_load(body)
            return data["terms"] if isinstance(data, dict) and "terms" in data else data
    sys.exit("glossary block chatom-glossary-v1 not found")


def php_regex_matches(regex, sample):
    # PHP delimiters /…/ with (?<!…) lookbehinds are valid Python re syntax once stripped.
    return re.search(regex[1:-1], sample) is not None


def build():
    forbidden = []
    for r in rule_patterns():
        forbidden.append({"id": r["id"], "regex": r["regex"], "use": r["to"]})
    covered = [rx for f in forbidden for rx in f["regex"]]
    extra = 0
    for entry in glossary_block():
        for syn in entry.get("forbidden") or []:
            if any(php_regex_matches(rx, syn) for rx in covered):
                continue
            extra += 1
            forbidden.append({
                "id": "GL%02d" % extra,
                "regex": ["/(?<![A-Za-z0-9_])" + re.escape(syn).replace("/", "\\/") + "(?![A-Za-z0-9_])/i"],
                "use": entry["term"],
            })
    allow = []
    allow_file = PLAN / "artifacts/P03/glossary-allow.tsv"
    if allow_file.exists():
        for line in allow_file.read_text(encoding="utf-8").splitlines()[1:]:
            if line.strip():
                path, regex, reason = line.split("\t")
                allow.append({"path": path, "regex": regex, "reason": reason})
    preserved = json.loads(subprocess.run(
        ["php", str(PLAN / "artifacts/P03-design/scripts/rename-terms.php"), "preservations"],
        check=True, capture_output=True, text=True, cwd=ROOT,
    ).stdout)
    return {
        "preserve": preserved,
        "schema": "chatom-glossary-gate/v1",
        "source": "PLAN2 root/glossary.md (chatom-glossary-v1) + P03 rename rules; regenerate with the plan script, do not edit by hand",
        "forbidden": sorted(forbidden, key=lambda f: f["id"]),
        "allow": sorted(allow, key=lambda a: (a["path"], a["regex"])),
    }


def main():
    payload = json.dumps(build(), indent=4, ensure_ascii=False) + "\n"
    if "--check" in sys.argv:
        sys.exit(0 if OUT.exists() and OUT.read_text(encoding="utf-8") == payload else 1)
    OUT.write_text(payload, encoding="utf-8")
    print(f"wrote {OUT.relative_to(ROOT)}")


if __name__ == "__main__":
    main()
