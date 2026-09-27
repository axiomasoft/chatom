#!/usr/bin/env bash
set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
plan_dir="$(cd "$script_dir/../../.." && pwd)"
repo_dir="$(git -C "$plan_dir" rev-parse --show-toplevel)"
glossary="$plan_dir/root/glossary.md"
output="$plan_dir/artifacts/P00/synonym-counts.tsv"

if [[ ${1:-} == "--out" ]]; then
    [[ $# -eq 2 ]] || { echo "usage: $0 [--out PATH]" >&2; exit 2; }
    output="$2"
elif [[ $# -ne 0 ]]; then
    echo "usage: $0 [--out PATH]" >&2
    exit 2
fi

[[ -f "$glossary" ]] || { echo "glossary not found: $glossary" >&2; exit 3; }

pairs="$(mktemp)"
rows="$(mktemp)"
rendered="$(mktemp)"
trap 'rm -f "$pairs" "$rows" "$rendered"' EXIT

python3 - "$glossary" > "$pairs" <<'PY'
import pathlib
import re
import sys
import yaml

text = pathlib.Path(sys.argv[1]).read_text(encoding="utf-8")
matches = list(re.finditer(r"```ya?ml\n(?P<body>.*?)\n```", text, flags=re.DOTALL))
match = next((candidate for candidate in matches if "chatom-glossary-v1" in
              text[max(0, candidate.start() - 200):candidate.start()] or
              "chatom-glossary-v1" in candidate.group("body").splitlines()[0]), None)
if match is None:
    raise SystemExit("chatom-glossary-v1 block not found")

document = yaml.safe_load(match.group("body"))
if document.get("id") != "chatom-glossary-v1":
    raise SystemExit("unexpected glossary id")

for entry in document.get("terms", []):
    term = str(entry["term"])
    for synonym in entry.get("forbidden", []):
        synonym = str(synonym)
        if any(character in term + synonym for character in "\t\r\n"):
            raise SystemExit("term and synonym must fit one TSV field")
        print(f"{term}\t{synonym}")
PY

while IFS=$'\t' read -r term synonym; do
    [[ -n "$term" && -n "$synonym" ]] || continue

    for scope in packages clients tests docs; do
        matches="$(git -C "$repo_dir" grep -I -c -w -i -F -- "$synonym" -- "$scope" 2>/dev/null || true)"
        count="$(awk -F: '{ total += $NF } END { print total + 0 }' <<< "$matches")"
        printf '%s\t%s\t%s\t%s\n' "$term" "$synonym" "$scope" "$count" >> "$rows"
    done
done < "$pairs"

{
    printf 'term\tsynonym\tscope\tcount\n'
    LC_ALL=C sort -t $'\t' -k1,1 -k2,2 -k3,3 "$rows"
} > "$rendered"

mkdir -p "$(dirname "$output")"
mv "$rendered" "$output"
