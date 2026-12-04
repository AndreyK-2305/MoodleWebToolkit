"""Embed the reproducible CLI bootstrap compatibility helper in the agent."""
import base64
import gzip
import hashlib
from pathlib import Path

root=Path(__file__).resolve().parents[1]
bootstrap=(root/'BaseLine/Consolidador/Consolidador-v8.3.3/scripts/RestoreDependencies.php').read_bytes()
helper=(root/'remote-agent/restore-runtime.py').read_text(encoding='utf-8')
helper=helper.replace('__GENERATED_BOOTSTRAP__',base64.b64encode(gzip.compress(bootstrap,mtime=0)).decode())
helper=helper.replace('__GENERATED_BOOTSTRAP_SHA256__',hashlib.sha256(bootstrap).hexdigest())
encoded=base64.b64encode(gzip.compress(helper.encode(),mtime=0)).decode()
block='# BEGIN GENERATED RESTORE RUNTIME\nrestore_runtime_helper() {\n'
block+="    printf '%s' '"+encoded+"' | base64 -d | gzip -dc | python3 -I - \"$@\"\n}\n"
block+='# END GENERATED RESTORE RUNTIME'
agent=root/'remote-agent/mwt-agent'
text=agent.read_text(encoding='utf-8')
if '# BEGIN GENERATED RESTORE RUNTIME' in text:
    begin=text.index('# BEGIN GENERATED RESTORE RUNTIME')
    end=text.index('# END GENERATED RESTORE RUNTIME',begin)+len('# END GENERATED RESTORE RUNTIME')
    text=text[:begin]+block+text[end:]
else:
    text=text.replace('COMMAND=${1:-}',block+'\n\nCOMMAND=${1:-}',1)
agent.write_text(text,encoding='utf-8',newline='\n')
print('Restore bootstrap SHA256='+hashlib.sha256(bootstrap).hexdigest())
