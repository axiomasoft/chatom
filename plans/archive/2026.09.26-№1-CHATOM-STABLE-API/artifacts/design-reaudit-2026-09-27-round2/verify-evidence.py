from pathlib import Path
import hashlib, json, re, subprocess, urllib.request, datetime

e = Path(__file__).resolve().parent
p = e.parent.parent
prev = p / 'artifacts/design-reaudit-2026-09-27'
r = p / 'artifacts/design-remediation-2026-09-27-round2'
sha = lambda f: hashlib.sha256(f.read_bytes()).hexdigest()
def save(name, data):
    (e / name).write_text(json.dumps(data, ensure_ascii=False, indent=2) + '\n')

old = {str(Path(f).resolve()): h for f, h in json.loads((prev/'before-sha256.json').read_text()).items()}
current = json.loads((e/'before-sha256.json').read_text())
unchanged = [f for f,h in old.items() if Path(f).is_file() and sha(Path(f)) == h]
changed = [f for f,h in old.items() if Path(f).is_file() and sha(Path(f)) != h]
assert all(Path(f).is_relative_to(p) for f in changed)
manifest = json.loads((r/'authored-code-sha256.json').read_text())
oldmanifest = json.loads((p/'artifacts/design-remediation-2026-09-27/authored-code-sha256.json').read_text())
same = [f for f,h in oldmanifest.items() if (p/f).is_file() and sha(p/f) == h]
different = [f for f,h in oldmanifest.items() if (p/f).is_file() and sha(p/f) != h]
node = json.loads((prev/'canonical-results.json').read_text())
assert sha(p/node['script']) == node['script_sha256'] == 'd480493e37b294133ca79343248896fca885a625e57067346ca9e1c6b883b829'
for name in ['SpaceTransactions.php','ConnectionSpaceTransactions.php','OperationTransactions.php','OperationRunner.php','ColumnShape.php','ObjectDefinition.php']:
    assert any(f.endswith('/'+name) for f in same), name
clients = [f for f in old if Path(f).is_relative_to(Path('clients').resolve())]
assert clients and all(f in unchanged for f in clients)
root = json.loads((prev/'reused-root-evidence.json').read_text())
assert all(sha(prev/f) == h for f,h in root['copies'].items())
save('reuse-verification.json', {
    'unchanged_prior_paths':len(unchanged), 'changed_prior_paths':[str(Path(f).relative_to(p)) for f in changed],
    'unchanged_round1_code_paths':same, 'changed_round1_code_paths':different,
    'current_round2_manifest_all_verified':len(manifest), 'unchanged_client_sources':len(clients),
    'node':node, 'root_log_hashes_verified':root['copies'],
    'reused_round2_logs':{f:sha(r/f) for f in ['schema-pgsql.log','schema-mysql.log','P06-worked-example.log','P07-worked-example.log','harness.log']},
    'policy':'Old manifest is historical. Reuse per unchanged source; current changed comparator/inspector bound by round2 manifest and fresh FK/PG18/metadata probes.'})

inputs = json.loads((e/'inputs-and-dependencies.json').read_text())
rows = json.loads((e/'routing-verification.json').read_text())['sheet']['rows']
compiler_sequence = [i for row in rows for i in row['items']]
sequence = [i for row in rows for i in (['P01.5','P01.4'] if row['batch_id'] == 'B01-C' else row['items'])]
assert 'P01.5 → P01.4' in (p/'phases/P01/P01.md').read_text() or 'P01.5 → P01.4' in (p/'roadmap.md').read_text()
order = {i:n for n,i in enumerate(sequence)}
edges = sorted({(a,b) for b,fields in inputs.items() for a in re.findall(r'(P\d+\.\d+)\.state\.md', fields['Inputs'])})
assert all(order[a] < order[b] for a,b in edges)
oldgraph = json.loads((prev/'dependency-graph.json').read_text())
assert sequence == oldgraph['execution_sequence']
assert set(edges) == set(map(tuple, oldgraph['state_producer_edges']))
phase_deps = {}
for phase in oldgraph['phase_dependencies']:
    match = re.search(r'^## Dependencies\s*\n+([^\n]+)', (p/f'phases/{phase}/{phase}.md').read_text(), re.M)
    phase_deps[phase] = match[1] if match else ''
assert phase_deps == oldgraph['phase_dependencies']
save('dependency-graph.json', {'phase_dependencies':phase_deps, 'execution_sequence':sequence,
    'compiler_membership_sequence':compiler_sequence,'B01-C_order':'Authored phase order P01.5 then P01.4; compiler lists batch members P01.4 P01.5, unchanged from round1. Recommended grouping does not override internal dependencies.',
    'state_producer_edges':edges,'all_state_producers_precede_consumers':True,'graph_unchanged_from_independent_round1':True})

for version in [17,18]:
    url = f'https://www.postgresql.org/docs/{version}/catalog-pg-constraint.html'
    data = urllib.request.urlopen(url).read()
    (e/f'postgres-{version}-pg-constraint.html').write_bytes(data)
    save(f'postgres-{version}-source.json', {'url':url,'retrieved_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),
        'sha256':hashlib.sha256(data).hexdigest(),
        'catalog_fields':{name:bool(re.search(rb'>'+name.encode()+rb'<',data)) for name in ['conenforced','conperiod','convalidated']}})

owned, networks = [], []
for name in ['all-owned-container-ids.txt','metadata-all-owned-container-ids.txt','pg18-owned-container-ids.txt','attempt1-pg18-owned-container-ids.txt']:
    owned += (e/name).read_text().splitlines()
for name in ['owned-resource-ids.txt','metadata-owned-resource-ids.txt','pg18-network-id.txt','attempt1-pg18-network-id.txt']:
    networks.append((e/name).read_text().splitlines()[0])
for kind, ids in [('container',owned),('network',networks)]:
    for identity in ids:
        assert subprocess.run(['docker',kind,'inspect',identity],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode != 0, identity
save('cleanup-verification.json', {'persisted_container_ids_absent':owned,'network_ids_absent':networks,
    'cleanup':'Exact db_cleanup uses only own DB_OWN_IDS/DB_NETWORK_ID. Initial PG18 failure trap also removed its PHP containers held in DB_OWN_IDS. No foreign containers, host ports or DBs.'})

for driver in ['pgsql','mysql']:
    for kind in ['preflight-negative','connection-negative']:
        log = (e/f'{kind}-{driver}.log').read_text()
        assert 'DB preflight refused:' in log and 'FORBIDDEN_MARKER' not in log
    assert 'SUITE_MARKER' in (e/f'wrapper-{driver}.log').read_text()
    assert 'ordinary FK: real command records exactly one migration' in (e/f'fk-{driver}.log').read_text()
    assert 'journal unchanged after every negative command' in (e/f'fk-{driver}.log').read_text()
    assert 'Real recorder/inspector/doctor/command with altered driver metadata refuses; journal unchanged' in (e/f'metadata-{driver}.log').read_text()
assert 'PG18 bounded version proof refuses ordinary and disabled constraints; journal unchanged' in (e/'pg18-proof.log').read_text()
save('check-results.json', {'run-proofs.sh':0,'run-pg18.sh':0,'run-metadata.sh':0,
    'pg18-attempt1':{'exit_code':255,'cause':'Audit fixture selected NOT NULL along with CHECK/FK. Narrowed contype; product unchanged.'},
    'reuse-check-attempt1':'Relative paths compared to absolute plan root; corrected audit-only normalization. Graph uses within-batch ordered execution, including published P01.5 before P01.4; compiler membership enumeration is not execution order.'})
assert all(sha(Path(f)) == h for f,h in current.items())
print(json.dumps({'reused_paths':len(unchanged),'unchanged_code':len(same),'changed_code':different,'edges':len(edges),
    'owned_ids_absent':len(owned),'networks_absent':len(networks)},ensure_ascii=False))
