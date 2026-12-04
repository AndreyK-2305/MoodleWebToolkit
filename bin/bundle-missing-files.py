"""Reproducibly bundle the missing-file evidence reader into the next agent."""
import argparse
import base64
import gzip
from pathlib import Path

root = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser()
parser.add_argument('--agent-file', default='remote-agent/mwt-agent-1.27')
args = parser.parse_args()
encoded = base64.b64encode(gzip.compress((root/'remote-agent/missing-files.py').read_bytes(), mtime=0)).decode()
block = '# BEGIN GENERATED MISSING FILES\nmissing_files_helper() {\n'
block += "    printf '%s' '" + encoded + "' | base64 -d | gzip -dc | python3 -I - \"$@\"\n}\n"
block += '# END GENERATED MISSING FILES'
path = root/args.agent_file
text = path.read_text(encoding='utf-8')
if '# BEGIN GENERATED MISSING FILES' in text:
    a = text.index('# BEGIN GENERATED MISSING FILES')
    b = text.index('# END GENERATED MISSING FILES', a) + len('# END GENERATED MISSING FILES')
    text = text[:a] + block + text[b:]
else:
    text = text.replace('COMMAND=${1:-}', block+'\n\nCOMMAND=${1:-}', 1)
path.write_text(text, encoding='utf-8', newline='\n')
