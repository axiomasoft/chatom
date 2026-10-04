from pathlib import Path
import re
pattern = re.compile(r'X-Chatom-(?:Event|Delivery-Id|Timestamp|Key-Version|Destination|Signature)|SignatureVerdict|chatom-webhook-v1')
found = []
for root in ('packages', 'tests', 'docs'):
    for path in Path(root).rglob('*'):
        if path.suffix not in ('.php', '.ts', '.md') or any(part in ('vendor', 'node_modules', 'dist') for part in path.parts):
            continue
        if pattern.search(path.read_text()):
            found.append(str(path))
assert not found, found
print('Webhook protocol scan GREEN')
