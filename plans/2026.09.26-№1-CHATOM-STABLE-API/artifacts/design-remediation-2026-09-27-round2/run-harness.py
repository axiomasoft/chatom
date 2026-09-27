from pathlib import Path
import tempfile,subprocess,json,hashlib,shutil,os
repo=Path.cwd();p=repo/'plans/2026.09.26-№1-CHATOM-STABLE-API';e=p/'artifacts/design-remediation-2026-09-27-round2'
scratch=Path(tempfile.mkdtemp(prefix='chatom-round2-harness-'));(e/'harness-scratch.txt').write_text(str(scratch)+'\n')
(scratch/'tests/Feature').mkdir(parents=True)
(scratch/'tests/Pest.php').write_text('<?php\npest()->extend(Orchestra\\Testbench\\TestCase::class)->in(__DIR__);\n')
shutil.copyfile(p/'artifacts/P07-design/facts/SchemaHarnessTest.php',scratch/'tests/Feature/SchemaHarnessTest.php')
(scratch/'phpunit.xml').write_text(f'''<phpunit bootstrap="{repo}/vendor/autoload.php"><testsuites><testsuite name="Design"><directory>tests</directory></testsuite></testsuites><php><env name="APP_ENV" value="testing" force="true"/><env name="DB_CONNECTION" value="testing" force="true"/><env name="DB_DATABASE" value=":memory:" force="true"/><env name="CACHE_STORE" value="array" force="true"/><env name="SESSION_DRIVER" value="array" force="true"/><env name="QUEUE_CONNECTION" value="sync" force="true"/><env name="P07_CODE" value="{p}/artifacts/P07-design/code"/><env name="P04_CODE" value="{p}/artifacts/P04-design/code"/></php></phpunit>''')
r=subprocess.run(['php',str(repo/'vendor/bin/pest'),'--configuration',str(scratch/'phpunit.xml'),'--test-directory',os.path.relpath(scratch/'tests',repo)],cwd=scratch,capture_output=True,text=True)
(e/'harness.log').write_text(r.stdout+r.stderr)
print(r.returncode,r.stdout[-1600:],r.stderr[-1000:]);assert r.returncode==0
for file in ['baseline-sqlite.txt','ddl-pgsql.sql','ddl-mysql.sql']:
 assert (scratch/'p07-out'/file).read_bytes()==(p/'artifacts/P07-design/facts'/file).read_bytes(),file
(p/'artifacts/P07-design/facts/harness.out').write_bytes((scratch/'p07-out/harness.out').read_bytes())
(e/'harness-verification.json').write_text(json.dumps({'exit_code':r.returncode,'scratch':str(scratch),'DDL_unchanged':True,'driver':'sqlite :memory:'},indent=2)+'\n')
