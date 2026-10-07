#!/usr/bin/env python3
"""Final correction reconciliation; read-only, never runs suites or measurements."""
import hashlib
import json
import pathlib
import subprocess
import sys

root = pathlib.Path(__file__).resolve().parents[4]
folder = pathlib.Path(__file__).resolve().parent
plan = folder.parents[1]

def require(condition, message):
    if not condition:
        raise RuntimeError(message)

try:
    evidence = json.loads((folder / 'validation.json').read_text())
    require(set(evidence['closures']) == set(map(str, range(1, 9))), 'All eight findings need closure records')
    checks = {entry['id']: entry for entry in evidence['checks']}
    for entry in checks.values():
        require(hashlib.sha256((root / entry['log']).read_bytes()).hexdigest() == entry['sha256'], 'Log evidence changed: ' + entry['id'])
    for name in ['attachment-driver-final', 'compare-outcome-final', 'qualification-final', 'sweep-snapshot-tests', 'security-sensitivity-sqlite-fixed', 'manifest-clean', 'phpstan-final', 'pint-final', 'rector-final', 'ref-final', 'envelope-final', 'docs-claims', 'contracts', 'verify-ci', 'shellcheck-final']:
        require(checks[name]['exit'] == 0, 'Required affected check failed: ' + name)
    require(not subprocess.check_output(['git', 'diff', '--name-only', evidence['source_head'], '--', 'bench/baselines/ci', 'packages/core/resources/contracts/php-api.json', 'tests/Golden/rest'], cwd=root, text=True).strip(), 'Historical ci/public PHP/REST contract changed')
    source = (root / 'tests/Support/Performance/PlanAssert.php').read_text().lower()
    require('force index' not in source and 'update pg_index' not in source, 'Natural choice/catalog correction regressed')
    require('leading_column' in (root / 'tests/Performance/QueryPlan/catalog.php').read_text(), 'Missing expected leading columns')
    require('D32' in json.loads((plan / 'phases/P14/P14.6.json').read_text())['decisions'], 'Deferred qualification not amended')
    require('P14.6' in json.loads((plan / 'phases/P14/P14.4.json').read_text())['depends_on'], 'Readiness can bypass qualification')
    for file in (plan / 'phases/P12').glob('P12.*.json'):
        item = json.loads(file.read_text())
        require(item['status'] in ['todo', 'skipped'], 'P12 started during correction: ' + item['id'])
    subprocess.run([sys.executable, str(root / 'scripts/verify-legacy-ref.py')], cwd=root, check=True)
    print('OK: eight fixes, actual affected checks, unchanged historical/public evidence, P14.6 dependency, P12 not started')
except (RuntimeError, OSError, ValueError, KeyError, subprocess.CalledProcessError) as error:
    print(str(error), file=sys.stderr)
    sys.exit(1)
