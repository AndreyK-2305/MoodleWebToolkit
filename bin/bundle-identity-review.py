"""Build the agent's reproducible, hash-checked phase-3 compatibility bundle."""
import base64
import gzip
import hashlib
from pathlib import Path

root = Path(__file__).resolve().parents[1]
php = (root / 'BaseLine/Consolidador/Consolidador-v8.3.3/scripts/reconcile-identities.php').read_bytes()
helper = (root / 'remote-agent/identity-review.py').read_text(encoding='utf-8')
helper = helper.replace('__GENERATED_RECONCILER__', base64.b64encode(gzip.compress(php, mtime=0)).decode())
helper = helper.replace('__GENERATED_SHA256__', hashlib.sha256(php).hexdigest())
encoded = base64.b64encode(gzip.compress(helper.encode(), mtime=0)).decode()
block = '# BEGIN GENERATED IDENTITY REVIEW\nidentity_review_helper() {\n'
block += "    printf '%s' '" + encoded + "' | base64 -d | gzip -dc | python3 -I - \"$@\"\n}\n"
block += '# END GENERATED IDENTITY REVIEW'
agent = root / 'remote-agent/mwt-agent'
text = agent.read_text(encoding='utf-8')
if '# BEGIN GENERATED IDENTITY REVIEW' in text:
    begin = text.index('# BEGIN GENERATED IDENTITY REVIEW')
    end = text.index('# END GENERATED IDENTITY REVIEW', begin) + len('# END GENERATED IDENTITY REVIEW')
    text = text[:begin] + block + text[end:]
else:
    text = text.replace('COMMAND=${1:-}', block + '\n\nCOMMAND=${1:-}', 1)
agent.write_text(text, encoding='utf-8', newline='\n')
print('Bundled reconciler 8.3.3 SHA256=' + hashlib.sha256(php).hexdigest())
