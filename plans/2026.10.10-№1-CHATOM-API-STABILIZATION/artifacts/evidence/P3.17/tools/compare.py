"""O3.1 one-off: scan.php output (HEAD) vs tests/Fixtures/Ownership/target-map.json (= plan target-map + D31/D28/D34 amendments).
Usage: python3 -I compare.py <scan.json> <target-map.json> <plan target-map.json> <out.json>"""
import hashlib, json, sys
scan = json.load(open(sys.argv[1]))['types']
fx = json.load(open(sys.argv[2]))
plan_sha = hashlib.sha256(open(sys.argv[3], 'rb').read()).hexdigest()
M = {'api': 'Api', 'spi:call': 'SpiC', 'spi:implement': 'SpiI', 'internal': 'internal'}
rows = {r['target']: r for r in fx['types'] if r['target'] is not None and r['action'] != 'retire'}
out = {'source_digest_matches_plan': fx['source_digest'] == plan_sha, 'amendments': fx['amendments'] if isinstance(fx['amendments'], int) else len(fx['amendments']),
       'scan_types': len(scan), 'map_targets': len(rows),
       'outside_map': [], 'wrong_path': [], 'wrong_marker': [], 'wrong_owner': [], 'missing_in_code': [], 'retired_still_present': []}
for fqcn, t in sorted(scan.items()):
    r = rows.get(fqcn)
    if r is None:
        out['outside_map'].append(fqcn); continue
    if t['path'] != r['target_path']:
        out['wrong_path'].append([fqcn, t['path'], r['target_path']])
    if M[t['marker']] != r['target_marker']:
        out['wrong_marker'].append([fqcn, M[t['marker']], r['target_marker']])
    if t['owner'] != r['target_owner']:
        out['wrong_owner'].append([fqcn, t['owner'], r['target_owner']])
for fqcn in sorted(set(rows) - set(scan)):
    out['missing_in_code'].append(fqcn)
for r in fx['types']:
    if r['action'] == 'retire' and r['fqcn'] in scan:
        out['retired_still_present'].append(r['fqcn'])
    if r['action'] in ('close+move', 'move', 'rename', 'move+change') and r['fqcn'] != r['target'] and r['fqcn'] in scan:
        out['retired_still_present'].append(r['fqcn'])
out['diff_empty'] = not any(out[k] for k in ('outside_map', 'wrong_path', 'wrong_marker', 'wrong_owner', 'missing_in_code', 'retired_still_present'))
json.dump(out, open(sys.argv[4], 'w'), indent=1); out2 = {k: (v if not isinstance(v, list) else len(v)) for k, v in out.items()}
print(json.dumps(out2))
for k in ('outside_map', 'wrong_path', 'wrong_marker', 'wrong_owner', 'missing_in_code', 'retired_still_present'):
    for x in out[k][:15]: print(k, x)
