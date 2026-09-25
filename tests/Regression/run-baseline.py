#!/usr/bin/env python3
"""Commit-bound regression baseline runner (P02.3)."""

from __future__ import annotations

import argparse
import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path

REQUIRED = [
    "N01",
    "N02",
    "N03",
    "N04",
    "CH-001",
    "CH-002",
    "CH-003",
    "CH-004",
    "CH-005",
    "CH-006",
    "CH-007",
    "CH-008",
]


def repo_root() -> Path:
    return Path(__file__).resolve().parents[2]


def load_ledger(path: Path) -> dict:
    data = json.loads(path.read_text())
    scenarios = data.get("scenarios") or []
    ids = [row["id"] for row in scenarios]
    if len(ids) != len(set(ids)):
        raise SystemExit("ledger has duplicate scenario ids")
    obligations = [row["obligation"] for row in scenarios]
    missing = [item for item in REQUIRED if item not in obligations]
    extra = [item for item in obligations if item not in REQUIRED]
    if missing or extra or len(obligations) != len(REQUIRED):
        raise SystemExit(
            f"ledger must map exactly N01-N04 and CH-001-CH-008; missing={missing} extra={extra}"
        )
    return data


def pest_summary(output: str) -> dict | None:
    for line in reversed(output.splitlines()):
        text = line.strip()
        if text.startswith("{") and '"tool":"pest"' in text:
            try:
                payload = json.loads(text)
            except json.JSONDecodeError:
                return None
            if isinstance(payload, dict):
                return payload
    return None


def classify(result: subprocess.CompletedProcess[str], row: dict) -> tuple[str, str]:
    output = (result.stdout or "") + (result.stderr or "")
    summary = pest_summary(output)
    skipped = int((summary or {}).get("skipped") or 0)
    passed = int((summary or {}).get("passed") or 0)
    failed_count = int((summary or {}).get("failed") or 0)
    errors = int((summary or {}).get("errors") or 0)
    if summary is not None and skipped > 0 and passed == 0 and failed_count == 0 and errors == 0:
        return "infrastructure-red", output
    failed = result.returncode != 0 or failed_count > 0 or errors > 0 or "FAILED" in output
    if not failed:
        return "green", output
    fingerprint = row.get("fingerprint") or ""
    if fingerprint and fingerprint in output:
        return "known-red", output
    return "unclassified", output


def run_scenario(root: Path, pest: str, row: dict) -> dict:
    env = os.environ.copy()
    env.setdefault("APP_ENV", "testing")
    env.setdefault("CHATOM_TEST_DESTRUCTIVE_OPT_IN", "1")
    proc = subprocess.run(
        [pest, "--colors=never", str(root / "tests" / "Regression"), f"--filter={row['id']}"],
        cwd=root,
        env=env,
        text=True,
        capture_output=True,
    )
    observed, output = classify(proc, row)
    return {
        "id": row["id"],
        "obligation": row["obligation"],
        "owner": row.get("owner"),
        "environment": row.get("environment", "any"),
        "expected": row["expected"],
        "observed": observed,
        "exit_code": proc.returncode,
        "fingerprint": row.get("fingerprint"),
        "output_tail": output[-4000:],
    }


def evaluate(root: Path, pest: str, data: dict) -> tuple[list[dict], int]:
    reports = [run_scenario(root, pest, row) for row in data["scenarios"]]
    failures = 0
    for report, row in zip(reports, data["scenarios"]):
        expected = row["expected"]
        observed = report["observed"]
        print(
            f"{report['id']} obligation={report['obligation']} owner={report['owner']} "
            f"expected={expected} observed={observed} exit={report['exit_code']}"
        )
        if expected == "known-red" and observed == "green":
            print(f"  UNEXPECTED_PASS: {report['id']} must be promoted, not accepted silently")
            failures += 1
        elif expected == "disproved-with-evidence" and observed != "green":
            print(f"  DISPROOF_BROKEN: {report['id']} no longer executes the counterexample")
            failures += 1
        elif expected == "green" and observed != "green":
            print(f"  GREEN_BROKEN: {report['id']}")
            print(report["output_tail"][-1200:])
            failures += 1
        elif expected == "known-red" and observed == "known-red":
            continue
        elif expected == "known-red" and observed == "infrastructure-red":
            print(f"  INFRA: {report['id']} skipped; PostgreSQL required for this known-red")
            failures += 1
        elif expected == "known-red" and observed == "unclassified":
            print(f"  FINGERPRINT_CHANGED: {report['id']}")
            print(report["output_tail"][-1200:])
            failures += 1
        elif observed == "unclassified":
            print(f"  UNCLASSIFIED: {report['id']}")
            print(report["output_tail"][-1200:])
            failures += 1
        elif expected != observed:
            print(f"  MISMATCH: {report['id']} expected={expected} observed={observed}")
            print(report["output_tail"][-1200:])
            failures += 1
    return reports, failures


def self_check(root: Path, pest: str, data: dict) -> None:
    _, original_failures = evaluate(root, pest, data)
    if original_failures:
        raise SystemExit("self-check aborted: baseline already red")
    with tempfile.TemporaryDirectory() as tmp:
        mutated = Path(tmp) / "known-failures.json"
        clone = json.loads(json.dumps(data))
        target = next(row for row in clone["scenarios"] if row["expected"] == "known-red")
        target["fingerprint"] = "this-fingerprint-must-not-match-" + target["id"]
        mutated.write_text(json.dumps(clone, indent=2) + "\n")
        _, failures = evaluate(root, pest, load_ledger(mutated))
        if failures == 0:
            raise SystemExit("self-check failed: mutated fingerprint was still accepted")
        print("self-check: mutated fingerprint made the runner red")
        removed = json.loads(json.dumps(data))
        removed["scenarios"] = [row for row in removed["scenarios"] if row["id"] != target["id"]]
        removed_path = Path(tmp) / "removed.json"
        removed_path.write_text(json.dumps(removed, indent=2) + "\n")
        try:
            load_ledger(removed_path)
            raise SystemExit("self-check failed: missing scenario was accepted")
        except SystemExit as exc:
            if "must map exactly" not in str(exc):
                raise
        print("self-check: removing a scenario made the runner red")


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--self-check", action="store_true")
    parser.add_argument("--capture", action="store_true")
    parser.add_argument("--ledger", default=None)
    args = parser.parse_args()

    root = repo_root()
    ledger = Path(args.ledger) if args.ledger else root / "tests" / "Regression" / "known-failures.json"
    pest = str(root / "vendor" / "bin" / "pest")
    data = load_ledger(ledger)

    if args.self_check:
        self_check(root, pest, data)
        return

    reports, failures = evaluate(root, pest, data)
    summary = {
        "product_commit": data.get("product_commit"),
        "reports": [
            {k: v for k, v in row.items() if k != "output_tail"}
            | {"output_tail": row["output_tail"][-500:]}
            for row in reports
        ],
        "failures": failures,
    }
    receipt_dir = root / "plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/findings/P02"
    receipt_dir.mkdir(parents=True, exist_ok=True)
    (receipt_dir / "regression-run.json").write_text(json.dumps(summary, indent=2) + "\n")
    if args.capture:
        print("--- capture (observed classifications) ---")
        for row in reports:
            hit = bool(row["fingerprint"]) and row["fingerprint"] in (row["output_tail"] or "")
            print(f"{row['id']}: observed={row['observed']} fingerprint_hit={hit}")
            if row["observed"] == "unclassified":
                print(row["output_tail"][-800:])
    if failures:
        raise SystemExit(1)
    print("regression baseline: all scenarios classified as expected")


if __name__ == "__main__":
    main()
