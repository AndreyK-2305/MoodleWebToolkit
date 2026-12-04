"""Embed the controlled engine upgrade helper reproducibly."""
import base64,gzip,argparse
from pathlib import Path
root=Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser()
parser.add_argument('--agent-file',default='remote-agent/mwt-agent')
args=parser.parse_args()
encoded=base64.b64encode(gzip.compress((root/'remote-agent/engine-upgrade.py').read_bytes(),mtime=0)).decode()
block='# BEGIN GENERATED ENGINE UPGRADE\nengine_upgrade_helper() {\n'
block+="    printf '%s' '"+encoded+"' | base64 -d | gzip -dc | python3 -I - \"$@\"\n}\n"
block+='# END GENERATED ENGINE UPGRADE'
p=root/args.agent_file;text=p.read_text(encoding='utf-8')
if '# BEGIN GENERATED ENGINE UPGRADE' in text:
 a=text.index('# BEGIN GENERATED ENGINE UPGRADE');b=text.index('# END GENERATED ENGINE UPGRADE',a)+len('# END GENERATED ENGINE UPGRADE');text=text[:a]+block+text[b:]
else:text=text.replace('COMMAND=${1:-}',block+'\n\nCOMMAND=${1:-}',1)
p.write_text(text,encoding='utf-8',newline='\n')
