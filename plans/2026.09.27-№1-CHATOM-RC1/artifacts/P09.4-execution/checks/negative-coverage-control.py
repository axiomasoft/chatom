from pathlib import Path
import subprocess
p=Path('tests/Integration/Security/authorization-matrix.php');s=p.read_text()
try:
 p.write_text(s.replace('return $rows;', "return array_values(array_filter($rows, static fn ($row) => $row['op'] !== 'message.edit'));"))
 r=subprocess.run(['php','vendor/bin/pest','tests/Integration/Security/AuthorizationMatrixCoverageTest.php','--filter=covers the live'],stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
 Path('/tmp/chatom-p094-negative.log').write_bytes(r.stdout)
 print('Removed message.edit row negative-control exit:',r.returncode)
 assert r.returncode!=0
finally:p.write_text(s)
