#!/usr/bin/env python3
"""Reconcile completed affected checks and their owning correction runs; never rerun suites."""
import json
from pathlib import Path
import re
import sys

root = Path(__file__).parent
group = sys.argv[1]


def log(name):
    return re.sub(r"\x1b\[[0-9;]*m", "", (root / "checks" / name).read_text())


if group == "database":
    # The first PG run caught an assertion spelling mismatch and MySQL DDL spelling.
    # The next run passed those 24 cases and caught two stale ActorRef helper calls.
    assert "78 passed" in log("database-affected.log")
    assert "24 passed" in log("database-final.log")
    assert "66 passed" in log("database-final.log")
    assert "1 passed" in log("database-final-repair.log")  # current PG schema golden
    assert "2 passed" in log("database-final-repair.log")  # both repaired watermark races
    assert "2 passed" in log("mysql-focused.log")  # history and unread
    assert "1 passed" in log("mysql-forum-final.log")  # repaired forum SQL owner
elif group == "product":
    assert "89 passed" in log("contracts-final.log")
    assert "9 passed" in log("dataset-current-schema.log")
    assert "21 passed" in log("forum-escape.log")
    assert "1 passed" in log("forum-literal.log")
    assert "45 passed" in log("js-read-final.log")
    assert "failed" not in log("js-tests.log").lower()
    assert "error TS" not in log("types-final.log")
    assert "passed" in log("pint-check.log")
    assert "No errors" in log("phpstan-product.log")
    assert "Rector is done" in log("rector-product.log")
    assert "No errors" in log("forum-analysis.log")
    assert json.loads(log("docs-claims.log"))["ok"] is True
    assert "OK: bench/baselines/ci" in log("generation-final.log")
else:
    raise ValueError(group)
print(f"PASS: {group}; completed affected checks reconciled, original failures retained")
