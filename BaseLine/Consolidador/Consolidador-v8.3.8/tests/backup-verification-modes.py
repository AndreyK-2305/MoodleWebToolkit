"""Synthetic archives only: basic mode explicitly does not certify payload hashes."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import zipfile

writer = Path(__file__).resolve().parents[1] / 'scripts/stream-zip.py'
with tempfile.TemporaryDirectory() as temporary:
    root = Path(temporary)
    for mode, fault, expected in [
        ('basic', None, 0), ('exhaustive', None, 0),
        ('basic', 'hash', 0), ('exhaustive', 'hash', 1),
        ('basic', 'size', 1), ('exhaustive', 'size', 1),
        ('basic', 'missing', 1), ('exhaustive', 'missing', 1),
    ]:
        payload = b'synthetic fixture contents'
        archive = root / f'{mode}-{fault}.zip'
        manifest = root / 'manifest.json'
        manifest.write_text(json.dumps({'files': [{'file': 'data.gz',
            'bytes': len(payload) + (fault == 'size'),
            'sha256': '0' * 64 if fault == 'hash' else hashlib.sha256(payload).hexdigest()}]}))
        with zipfile.ZipFile(archive, 'w') as z:
            if fault != 'missing': z.writestr('data.gz', payload)
        result = subprocess.run([sys.executable, str(writer), 'finish', str(archive),
            '--files-json', json.dumps([str(manifest)]), '--verification', mode], capture_output=True)
        assert result.returncode == expected, (mode, fault, result.stderr)
    invalid = subprocess.run([sys.executable, str(writer), 'finish', str(archive),
        '--files-json', '[]', '--verification', 'unknown'], capture_output=True)
    assert invalid.returncode != 0
print('BACKUP_VERIFICATION_MODES_OK cases=9 basic_skips_hashes=yes sizes_required=yes exhaustive_rejects_hash_mismatch=yes')
