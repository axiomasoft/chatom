#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
ffmpeg -y -nostdin -v error -f lavfi -i 'sine=frequency=440:duration=1' -c:a libopus -b:a 12k valid.ogg
ffmpeg -y -nostdin -v error -f lavfi -i 'anullsrc=r=8000:cl=mono' -t 1 -c:a libvorbis -q:a -1 long-silence.ogg
python3 - <<'PY'
from pathlib import Path
import struct,zipfile,io
valid=Path('valid.ogg').read_bytes()
Path('truncated.ogg').write_bytes(valid[:200])
zipdata=io.BytesIO()
with zipfile.ZipFile(zipdata,'w') as archive:archive.writestr('not-audio.txt','wrong container')
Path('wrong-container.ogg').write_bytes(zipdata.getvalue())
# A tiny silent stream with a two-hour final granule tests an untrusted
# duration claim without committing hundreds of kilobytes of Ogg framing.
b=bytearray(Path('long-silence.ogg').read_bytes());offset=0;last=0
while offset<len(b):
 last=offset;n=b[offset+26];offset+=27+n+sum(b[offset+27:offset+27+n])
struct.pack_into('<Q',b,last+6,7200*8000)
b[last+22:last+26]=b'\0'*4
crc=0
for byte in b[last:]:
 crc^=byte<<24
 for _ in range(8):crc=((crc<<1)^0x04c11db7 if crc&0x80000000 else crc<<1)&0xffffffff
struct.pack_into('<I',b,last+22,crc)
Path('long-silence.ogg').write_bytes(b)
for name in ['valid.ogg','truncated.ogg','wrong-container.ogg','long-silence.ogg']:
 assert Path(name).stat().st_size<=65536,name
PY
