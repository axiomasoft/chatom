#!/usr/bin/env python3
"""Repeat design probes only, against the explicitly named remediation containers."""
import hashlib
import json
import subprocess
from pathlib import Path

evidence = Path(__file__).resolve().parent
plan = evidence.parent.parent
repo = plan.parent.parent
checks = []

def run(label, command, expected=0):
    result = subprocess.run(command, cwd=repo, text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    (evidence / f'{label}.log').write_text(result.stdout)
    checks.append({'check': label, 'command': command, 'exit_code': result.returncode})
    if result.returncode != expected:
        raise RuntimeError(f'{label}: exit {result.returncode}; see log')
    return result.stdout

for name in ['pg', 'my']:
    data = json.loads(run('inspect-'+name, ['docker', 'inspect', f'chatom-remediation-20260927-{name}']))[0]
    assert data['Config']['Labels']['chatom.task'] == 'design-remediation-20260927'
    assert not data['HostConfig']['PortBindings']
    assert all(m['Type'] == 'volume' for m in data['Mounts'])
    assert list(data['NetworkSettings']['Networks']) == ['chatom-remediation-20260927']

for driver, suffix in [('pgsql', 'pg'), ('mysql', 'my')]:
    run('schema-'+driver, ['docker', 'start', '-a', f'chatom-remediation-20260927-probe-{suffix}'])
    name = f'chatom-remediation-20260927-dual-{suffix}'
    run('dual-'+driver, ['docker', 'run', '--name', name, '--network', 'chatom-remediation-20260927',
        '-v', f'{repo}:/app:ro', '-w', '/app', '-e', 'APP_ENV=testing', '-e', 'DB_DATABASE=chatom_remediation_test',
        'chatom-remediation-20260927-php84', 'php', str(evidence.relative_to(repo) / 'dual-port.php'), driver])

run('dual-sqlite', ['php', str(evidence/'dual-port.php')])
for phase, name in [('P06', 'pipeline'), ('P07', 'schema')]:
    stem = plan / 'artifacts' / f'{phase}-design/facts/{name}-worked-example'
    output = run(f'{phase}-worked-example', ['php', str(stem.with_suffix('.php'))])
    assert output == stem.with_suffix('.out').read_text(), phase+' worked example mismatch'

files = []
for phase in ['P04', 'P06', 'P07']:
    files += sorted((plan / 'artifacts' / f'{phase}-design/code').rglob('*.php'))
files += list(evidence.glob('*.php'))
for file in files:
    result = subprocess.run(['php', '-l', str(file)], cwd=repo, capture_output=True, text=True)
    assert result.returncode == 0, result.stdout + result.stderr
checks.append({'check': 'php-lint-design-code', 'files': len(files), 'exit_code': 0})
run('bash-syntax', ['bash', '-n', str(plan/'artifacts/P01-design/code/scripts/check-clients.sh')])

old = json.loads((evidence/'original-sha256.json').read_text())
assert all(hashlib.sha256((plan/relative).read_bytes()).hexdigest() == digest for relative, digest in old.items())
checks.append({'check': 'original-audit-unchanged', 'files': len(old), 'exit_code': 0})
for version in ['22', '24']:
    root = json.loads((evidence/'clients-results.json').read_text())[f'node{version}']
    assert root['exit_code'] == 0
    checks.append({'check': 'clients-node'+version, **root, 'provenance': 'root scratch, copied verbatim'})
image = json.loads(run('php-image-inspect', ['docker', 'image', 'inspect', 'chatom-remediation-20260927-php84']))[0]
(evidence/'checks.json').write_text(json.dumps({'scope': 'design examples only; no product execution',
    'php_image_id': image['Id'], 'checks': checks}, ensure_ascii=False, indent=2)+'\n')
print(json.dumps({'checks': len(checks), 'php_files_linted': len(files), 'all_passed': True}))
