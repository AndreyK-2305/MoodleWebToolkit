"""Seal the new distribution and update only its catalog hashes; never rewrites older releases."""
import hashlib
import argparse
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser()
parser.add_argument('--version', required=True)
args = parser.parse_args()
if not re.fullmatch(r'\d+\.\d+\.\d+', args.version) or tuple(map(int,args.version.split('.'))) < (8,3,1):
    raise SystemExit('Only new releases from 8.3.1 onward may be sealed; older trees are immutable.')
RELEASE = ROOT / ('BaseLine/Consolidador/Consolidador-v' + args.version)
if not RELEASE.is_dir():
    raise SystemExit('Release directory does not exist')
MUTABLE = {'config/phase5-pilot-package.json', 'config/phase6-batch.json'}


def files():
    return {f.relative_to(RELEASE).as_posix(): hashlib.sha256(f.read_bytes()).hexdigest()
            for f in sorted(RELEASE.rglob('*')) if f.is_file()}


present = files()
manifest = ''.join(sha + '  ./' + name + '\n' for name, sha in sorted(present.items())
                   if name != 'FILES.sha256' and name not in MUTABLE)
(RELEASE / 'FILES.sha256').write_text(manifest, encoding='utf-8', newline='\n')
present = files()
tree = hashlib.sha256('\n'.join(name + '\0' + sha for name, sha in sorted(present.items())).encode()).hexdigest()
manifestsha = present['FILES.sha256']
catalog = ROOT / 'database/seeders/ToolCatalogSeeder.php'
source = catalog.read_text(encoding='utf-8')
start = source.index("'version' => '" + args.version + "-linux'")
end = source.index("'mutable_paths'", start)
part = source[start:end]
part = re.sub(r"'tree_sha256' => '[0-9a-f]+'", "'tree_sha256' => '" + tree + "'", part)
part = re.sub(r"'manifest_sha256' => '[0-9a-f]+'", "'manifest_sha256' => '" + manifestsha + "'", part)
part = re.sub(r"'file_count' => \d+", "'file_count' => " + str(len(present)), part)
catalog.write_text(source[:start] + part + source[end:], encoding='utf-8', newline='\n')
print('tree=' + tree + ' manifest=' + manifestsha + ' files=' + str(len(present)))
