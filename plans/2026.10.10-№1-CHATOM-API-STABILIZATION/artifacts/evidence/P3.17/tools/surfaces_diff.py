#!/usr/bin/env python3
"""Baseline 1f3dd861 -> HEAD diff of REST (openapi operations), config-schema keys and npm exports.

Usage: python3 -I surfaces_diff.py <repo> <out.json>
"""
import json
import subprocess
import sys
from pathlib import Path

BASE = '1f3dd861695256b3d096b12661f030639df44f3b'
repo = Path(sys.argv[1])


def git_json(path):
    out = subprocess.run(['git', '-C', str(repo), 'show', f'{BASE}:{path}'], capture_output=True, text=True)
    return json.loads(out.stdout) if out.returncode == 0 else None


def base_files(pattern_end):
    names = subprocess.check_output(['git', '-C', str(repo), 'ls-tree', '-r', '--name-only', BASE, 'packages'], text=True).split()
    return [n for n in names if n.endswith(pattern_end)]


def ops(spec, owner):
    res = {}
    for uri, item in (spec or {}).get('paths', {}).items():
        for method, op in item.items():
            if method.lower() in ('get', 'post', 'put', 'patch', 'delete'):
                res[f'{method.upper()} {uri}'] = {'owner': owner, 'operationId': op.get('operationId'),
                                                 'sha': hash(json.dumps(op, sort_keys=True))}
    return res


def schema_keys(schema, prefix=''):
    keys = {}
    props = (schema or {}).get('properties', {})
    for k, v in props.items():
        full = f'{prefix}.{k}' if prefix else k
        keys[full] = v.get('type')
        if v.get('type') == 'object' and 'properties' in v:
            keys.update(schema_keys(v, full))
    return keys


def config_keys(spec, owner):
    out = {}
    if spec is None:
        return out
    for key in spec.get('keys', []):
        out[key['path']] = {'owner': owner, 'type': key.get('type'), 'default': json.dumps(key.get('default'), sort_keys=True)}
    return out


def owner_of(path):
    parts = path.split('/')
    return parts[3] if parts[2] == 'modules' else parts[1]


before_ops, after_ops, before_cfg, after_cfg = {}, {}, {}, {}
for p in base_files('resources/contracts/openapi.json'):
    before_ops.update(ops(git_json(p), owner_of(p)))
for p in base_files('resources/contracts/config-schema.json'):
    before_cfg.update(config_keys(git_json(p), owner_of(p)))
for p in sorted(repo.glob('packages/core/resources/contracts/openapi.json')) + sorted(repo.glob('packages/core/modules/*/resources/contracts/openapi.json')):
    rel = str(p.relative_to(repo))
    after_ops.update(ops(json.loads(p.read_text()), owner_of(rel)))
for p in sorted(repo.glob('packages/core/resources/contracts/config-schema.json')) + sorted(repo.glob('packages/core/modules/*/resources/contracts/config-schema.json')):
    rel = str(p.relative_to(repo))
    after_cfg.update(config_keys(json.loads(p.read_text()), owner_of(rel)))

before_npm = {}
for p in base_files('package.json'):
    if p.count('/') != 2:
        continue
    pkg = git_json(p)
    if pkg.get('private'):
        continue
    for sub in (pkg.get('exports') or {}):
        before_npm[(pkg['name'] + sub[1:]) if sub != '.' else pkg['name']] = pkg['name']
after_npm = {}
for p in sorted(repo.glob('packages/*/package.json')):
    pkg = json.loads(p.read_text())
    if pkg.get('private'):
        continue
    for sub in (pkg.get('exports') or {}):
        after_npm[(pkg['name'] + sub[1:]) if sub != '.' else pkg['name']] = pkg['name']


def diff(a, b, cmp=None):
    added = sorted(set(b) - set(a))
    removed = sorted(set(a) - set(b))
    moved = sorted(k for k in set(a) & set(b) if cmp and cmp(a[k], b[k]))
    return {'added': added, 'removed': removed, 'changed': moved}


result = {
    'baseline': BASE,
    'rest': diff(before_ops, after_ops, lambda x, y: x['owner'] != y['owner'] or x['operationId'] != y['operationId']),
    'rest_owner_moves': {k: [before_ops[k]['owner'], after_ops[k]['owner']] for k in set(before_ops) & set(after_ops) if before_ops[k]['owner'] != after_ops[k]['owner']},
    'rest_body_changed': sorted(k for k in set(before_ops) & set(after_ops) if before_ops[k]['sha'] != after_ops[k]['sha']),
    'config': diff(before_cfg, after_cfg, lambda x, y: x['type'] != y['type'] or x['default'] != y['default']),
    'config_owner_moves': {k: [before_cfg[k]['owner'], after_cfg[k]['owner']] for k in set(before_cfg) & set(after_cfg) if before_cfg[k]['owner'] != after_cfg[k]['owner']},
    'npm': diff(before_npm, after_npm),
    'counts': {'rest': [len(before_ops), len(after_ops)], 'config': [len(before_cfg), len(after_cfg)], 'npm': [len(before_npm), len(after_npm)]},
}
Path(sys.argv[2]).write_text(json.dumps(result, indent=1, ensure_ascii=False) + '\n')
print(json.dumps(result['counts']), 'rest +', len(result['rest']['added']), '-', len(result['rest']['removed']),
      'config +', len(result['config']['added']), '-', len(result['config']['removed']),
      'npm +', len(result['npm']['added']), '-', len(result['npm']['removed']))
