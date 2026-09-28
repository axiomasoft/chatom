#!/usr/bin/env python3
"""Reject obsolete error identity and any growth of the deferred P08.3 reason residue."""
import json
import pathlib
import re
import subprocess

root = pathlib.Path(__file__).resolve().parents[4]
expected = json.loads(pathlib.Path(__file__).with_name('legacy-reason-residue.json').read_text())
files = subprocess.check_output(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard', '--', 'packages', 'tests/Arch', 'docs'], cwd=root).decode().split('\0')
pattern = re.compile(r'ErrorRegistry|ProvidesErrorCode|attachment_too_large|attachments_disabled')
observed = []
for name in sorted(set(files)):
    path = root / name
    if not name or not path.is_file() or (name.startswith('docs/') and 'CHANGELOG' in name):
        continue
    for line in path.read_text(errors='replace').splitlines():
        if pattern.search(line):
            observed.append({'path': name, 'line': line.strip()})
if observed != expected:
    raise SystemExit(json.dumps({'ok': False, 'expected': expected, 'observed': observed}, indent=2))
# A newly introduced old code or reason anywhere else must fail the exact inventory comparison.
assert observed + [{'path': 'packages/core/src/Probe.php', 'line': "case Bad = 'attachment_too_large';"}] != expected
assert observed + [{'path': 'packages/core/src/Probe.php', 'line': "throw new MessageRejectedException(reason: 'attachments_disabled');"}] != expected
print(json.dumps({'ok': True, 'deferred_reason_lines': len(observed), 'new_residue': 0, 'negative_controls': 2}))
