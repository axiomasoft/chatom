"""Verify existing terminal records for a metadata-only repair; no product tests."""
import hashlib
import json
from pathlib import Path

PLAN = Path(__file__).resolve().parents[2]
ITEMS = ("P01.1", "P01.2", "P04.2", "P04.4", "P05.2", "P05.3", "P05.4")


def verify():
    rows = [json.loads(line) for line in (PLAN / "journal.jsonl").read_text().splitlines()]
    result = {}
    for item in ITEMS:
        terminal = next(
            row for row in reversed(rows)
            if row.get("item_id") == item
            and row.get("result") not in ("no-op", "local-repair")
            and row.get("command") in ("plan-run", "plan-exec", "plan-close")
        )
        assert terminal["result"] == "closed-green", item
        evidence = terminal["decision"]["terminal_evidence"]
        spec = PLAN / "phases" / item.split(".")[0] / f"{item}.md"
        assert hashlib.sha256(spec.read_bytes()).hexdigest() == evidence["spec_sha256"], item
        hashes = {}
        for check in evidence["validation"]:
            assert check["status"] == "green", (item, check)
            for reference in check["evidence_ids"]:
                if not reference.startswith("artifacts/"):
                    continue
                path = PLAN / reference
                assert path.is_file(), (item, reference)
                hashes[reference] = hashlib.sha256(path.read_bytes()).hexdigest()
        assert hashes, item
        result[item] = {
            "terminal_run_id": terminal["run_id"],
            "terminal_ts": terminal["ts"],
            "terminal_sha256": hashlib.sha256(
                json.dumps(terminal, ensure_ascii=False, sort_keys=True).encode()
            ).hexdigest(),
            "spec_sha256": evidence["spec_sha256"],
            "artifact_sha256": hashes,
            "scope": "Current verification of historical metadata; product validation is not rerun.",
        }
    return result


if __name__ == "__main__":
    print(json.dumps(verify(), ensure_ascii=False, indent=2))
