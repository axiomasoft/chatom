#!/usr/bin/env python3
"""Verify the byte-preserved Xeon archive without asserting current-host identity."""
import hashlib
import json
import pathlib
import re
import subprocess
import sys

root = pathlib.Path(__file__).resolve().parents[1]
try:
    inventory = json.loads((root / 'bench/baselines/local/vostrikov-home/ref-inventory.json').read_text())
    assert re.fullmatch(r'[0-9a-f]{40}', inventory['source_head'])
    original = subprocess.check_output(['git', 'ls-tree', '-r', '--name-only', inventory['source_head'], '--', 'bench/baselines/ref'], cwd=root, text=True).splitlines()
    assert len(original) == 23 and sorted(entry['source_path'] for entry in inventory['files']) == sorted(original), 'Incomplete original inventory'
    for entry in inventory['files']:
        original_bytes = subprocess.check_output(['git', 'show', inventory['source_head'] + ':' + entry['source_path']], cwd=root)
        assert hashlib.sha256(original_bytes).hexdigest() == entry['sha256'], 'Inventory differs from original Git evidence'
        path = root / entry['local_path']
        assert hashlib.sha256(path.read_bytes()).hexdigest() == entry['sha256'], entry['local_path']
        assert subprocess.run(['git', 'check-ignore', '-q', str(path.relative_to(root))], cwd=root).returncode == 0
    manifest = json.loads((root / inventory['directory'] / 'manifest.json').read_text())
    assert manifest['host'] == inventory['host'], 'Saved Xeon identity changed'
    tracked = subprocess.check_output(['git', 'ls-files', '--', 'bench/baselines/ref'], cwd=root, text=True)
    assert all(not (root / p).exists() for p in tracked.splitlines()), 'Tracked legacy ref still present'
    assert subprocess.run(['git', 'check-ignore', '-q', '--no-index', 'bench/baselines/ref/future.json'], cwd=root).returncode == 0
    print(f"OK: {len(inventory['files'])} original Xeon files verified; legacy ref ignored; no current-host claim")
except (AssertionError, OSError, ValueError, KeyError) as error:
    print(f'Legacy ref verification failed: {error}', file=sys.stderr)
    sys.exit(1)
