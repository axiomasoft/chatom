#!/usr/bin/env python3
"""Export the canonical review prompt and check its design evidence without product tests."""

import argparse
import hashlib
import json
import subprocess
import sys
from datetime import datetime, timezone
from pathlib import Path


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def encoded(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--task-cli", required=True, type=Path)
    parser.add_argument("--output-dir", required=True, type=Path)
    args = parser.parse_args()
    script = Path(__file__).resolve()
    plan_directory = script.parents[2]
    repository = script.parents[4]
    task_cli = args.task_cli.resolve()
    output_directory = args.output_dir.resolve()

    def query(*arguments):
        result = subprocess.run(
            [sys.executable, str(task_cli), *arguments],
            cwd=repository,
            check=True,
            capture_output=True,
            text=True,
        )
        return result.stdout

    check = json.loads(query("--output", "json", "check", plan_directory.name))
    query("render", plan_directory.name, "--check")
    snapshot = json.loads(query("export", plan_directory.name))
    documents = {document["id"]: document for document in snapshot["documents"]}
    prompt = next(
        section["text"]
        for section in documents["review-handoff"]["sections"]
        if section["id"] == "prompt"
    )
    prompt_bytes = (prompt.rstrip() + "\n").encode()
    inventory_file = plan_directory / "artifacts/inventory/baseline.json"
    sources_file = plan_directory / "artifacts/inventory/source-digests.json"
    inventory = json.loads(inventory_file.read_text())
    sources = json.loads(sources_file.read_text())
    drift = {}
    for relative, expected in sources["source_sha256"].items():
        path = repository / relative
        observed = sha256(path.read_bytes()) if path.is_file() else None
        if observed != expected:
            drift[relative] = {"expected": expected, "observed": observed}
    for relative, record in inventory["files"].items():
        path = repository / relative
        observed = sha256(path.read_bytes()) if path.is_file() else None
        if observed != record["sha256"]:
            drift[relative] = {"expected": record["sha256"], "observed": observed}
    head = subprocess.check_output(
        ["git", "rev-parse", "HEAD"], cwd=repository, text=True
    ).strip()
    report = {
        "scope": "Design handoff integrity only; no product readiness or semantic correctness is proved",
        "generated_at_utc": datetime.now(timezone.utc).isoformat(),
        "plan": snapshot["plan"]["id"],
        "short_id": snapshot["plan"]["short_id"],
        "source_baseline": inventory["baseline"],
        "observed_head": head,
        "source_drift": drift,
        "source_drift_limits": "Only inventoried PHP files and source-digests entries; new files and dynamic dependencies require a fresh scan and code review",
        "plan_check": check["data"],
        "views_fresh": True,
        "documents": len(documents),
        "sections": sum(len(document["sections"]) for document in documents.values()),
        "phase_design": {phase["id"]: phase["design"] for phase in snapshot["phases"]},
        "execution_items": len(snapshot["items"]),
        "php_types_inventoried": len(inventory["types"]),
        "php_files_parsed": len(inventory["files"]),
        "prompt_canonical_ref": "knowledge/review-handoff#prompt",
        "prompt_sha256": sha256(prompt_bytes),
        "document_digest_encoding": "plan.py export objects; UTF-8 JSON, sorted keys, compact separators",
        "document_export_sha256": {
            key: sha256(encoded(document)) for key, document in sorted(documents.items())
        },
        "raw_evidence_sha256": {
            str(path.relative_to(plan_directory)): sha256(path.read_bytes())
            for path in [inventory_file, sources_file, script, plan_directory / "artifacts/inventory/scan.php"]
        },
        "product_suites_run_by_this_tool": False,
    }
    output_directory.mkdir(parents=True, exist_ok=True)
    (output_directory / "claude-code-prompt.txt").write_bytes(prompt_bytes)
    (output_directory / "verification.json").write_text(
        json.dumps(report, ensure_ascii=False, indent=2) + "\n"
    )
    print(json.dumps({
        "output_dir": str(output_directory),
        "plan_check": report["plan_check"],
        "source_drift_entries": len(drift),
        "head_matches_inventory": head == inventory["baseline"],
        "documents": report["documents"],
        "sections": report["sections"],
        "execution_items": report["execution_items"],
        "prompt_sha256": report["prompt_sha256"],
    }, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
