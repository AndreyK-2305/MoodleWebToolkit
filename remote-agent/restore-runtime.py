"""Versioned CLI dependencies and narrow recovery of an empty failed 8.3.2 pilot.

Never changes the sealed engine, plugin code, input packages, or S3. The native
assistant performs the eventual rollback and retry after its own preflight.
"""
import base64
from datetime import datetime
import fcntl
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

SUPPORTED_TREE = '8c9f064fe03e28e3f855121f23de01cd0f3a1f93241dcff73865f91a5bb38628'
BOOTSTRAP_BASE64 = '__GENERATED_BOOTSTRAP__'
BOOTSTRAP_SHA256 = '__GENERATED_BOOTSTRAP_SHA256__'


def raw(root, name):
    path = root / name
    if path.is_symlink() or not path.is_file() or path.stat().st_size > 1024 * 1024:
        raise ValueError('restore_runtime_unsafe_document')
    if any(parent.is_symlink() for parent in path.parents):
        raise ValueError('restore_runtime_unsafe_path')
    return path.read_bytes()


def load(root, name):
    return json.loads(raw(root, name).decode('utf-8-sig'))


def sha(value):
    return hashlib.sha256(value).hexdigest()


def atomic(path, value):
    previous = path.stat() if path.exists() else None
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
        temporary = Path(stream.name)
        stream.write(value)
        stream.flush()
        os.fsync(stream.fileno())
    try:
        os.chmod(temporary, previous.st_mode & 0o777 if previous else 0o640)
        if previous and hasattr(os, 'chown'):
            os.chown(temporary, previous.st_uid, previous.st_gid)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def repair_pilot_state(root, guard):
    assistant = load(root, 'reports/assistant-state.json')
    if assistant.get('stage') != '09-aplicar-piloto' or assistant.get('status') != 'blocked':
        return None
    diagnostic_path = root / 'exports/phase5/restore_diagnostic.json'
    if not diagnostic_path.exists():
        return None
    diagnostic = load(root, 'exports/phase5/restore_diagnostic.json')
    if (diagnostic.get('primary_error') != 'Class "backup_nested_element" not found'
            or diagnostic.get('safe_to_retry') is not False):
        return None
    state_raw = raw(root, 'exports/phase5/apply_preflight.json')
    state = json.loads(state_raw.decode('utf-8-sig'))
    plan_raw = raw(root, 'exports/phase5/plan_summary.json')
    plan = json.loads(plan_raw.decode('utf-8-sig'))
    diagnostic_raw = raw(root, 'exports/phase5/restore_diagnostic.json')
    token = sha(diagnostic_raw)
    if state.get('restore_runtime_recovery') == token:
        return {'already_prepared': True, 'diagnostic_sha256': token}
    course = diagnostic.get('course_id_created')
    if (type(course) is not int or course <= 1 or state.get('mode') != 'restore_new'
            or state.get('target_course_id') is not None
            or state.get('destination_write_performed') is not False
            or state.get('plan_summary_sha256') != sha(plan_raw)
            or not diagnostic.get('config_sha256')
            or diagnostic['config_sha256'] != state.get('config_sha256')
            or diagnostic['config_sha256'] != plan.get('config_sha256')
            or diagnostic.get('target_id') != plan.get('target_id')
            or state.get('target_id') != plan.get('target_id')
            or diagnostic.get('temp_cleanup') != 'ok'
            or not str(diagnostic.get('course_cleanup', '')).startswith('failed: Class ')
            or course not in state.get('before_course_ids', [])):
        raise ValueError('restore_runtime_recovery_evidence_mismatch')
    observed = guard(course, plan, diagnostic)
    if observed.get('safe') is not True:
        raise ValueError('restore_runtime_recovery_requires_manual_review')
    history = root / 'reports/restore-runtime-history' / token
    if history.is_symlink() or any(parent.is_symlink() for parent in history.parents):
        raise ValueError('restore_runtime_unsafe_path')
    history.mkdir(parents=True, exist_ok=True)
    for name, value in [('apply_preflight.before.json', state_raw), ('restore_diagnostic.json', diagnostic_raw)]:
        path = history / name
        if not path.exists():
            atomic(path, value)
    state['before_course_ids'] = [identifier for identifier in state['before_course_ids'] if identifier != course]
    state['mode'] = 'restore_in_progress' if observed.get('exists') else 'restore_new'
    state['target_course_id'] = course if observed.get('exists') else None
    state['restore_runtime_recovery'] = token
    receipt = {'schema_version': '1.0', 'diagnostic_sha256': token, 'original_state_sha256': sha(state_raw),
               'bootstrap_sha256': BOOTSTRAP_SHA256, 'residual_course_id': course,
               'action': 'restore_before_inventory_for_native_recovery', 'course_deleted_by_helper': False,
               'native_preflight_required': True}
    atomic(history / 'receipt.json', (json.dumps(receipt, indent=2)+'\n').encode())
    atomic(root / 'exports/phase5/apply_preflight.json', (json.dumps(state, ensure_ascii=False, indent=2)+'\n').encode())
    return receipt


def target_container(root):
    ids = subprocess.check_output(['docker','ps','-q','--filter','label=com.docker.compose.service=moodle-target'],text=True).split()
    items = json.loads(subprocess.check_output(['docker','inspect',*ids])) if ids else []
    matches = [item['Id'] for item in items if any(m.get('Source') == str(root/'exports') and m.get('Destination') == '/exports' for m in item['Mounts'])]
    if len(matches) != 1:
        raise ValueError('restore_runtime_target_ambiguous')
    return matches[0]


def install_bootstrap(container):
    content = gzip.decompress(base64.b64decode(BOOTSTRAP_BASE64))
    if sha(content) != BOOTSTRAP_SHA256:
        raise ValueError('restore_runtime_bootstrap_hash_mismatch')
    target = '/usr/local/lib/mwt/restore-dependencies-' + BOOTSTRAP_SHA256 + '.php'
    current = subprocess.check_output(['docker','exec',container,'php','-r',"echo ini_get('auto_prepend_file');"],text=True).strip()
    if current not in ['',target]:
        raise ValueError('restore_runtime_existing_prepend_preserved')
    with tempfile.TemporaryDirectory(prefix='mwt-restore-') as work:
        work = Path(work)
        (work/'bootstrap.php').write_bytes(content)
        (work/'bootstrap.ini').write_text('auto_prepend_file="'+target+'"\n')
        for name, destination in [('bootstrap.php',target),('bootstrap.ini','/usr/local/etc/php/conf.d/zz-mwt-restore-dependencies.ini')]:
            temporary = subprocess.check_output(['docker','exec',container,'mktemp','/tmp/mwt-restore-XXXXXXXXXXXX'],text=True).strip()
            if not re.fullmatch(r'/tmp/mwt-restore-[A-Za-z0-9]{12}',temporary):
                raise ValueError('restore_runtime_temporary_path_invalid')
            subprocess.run(['docker','cp',str(work/name),container+':'+temporary],check=True)
            subprocess.run(['docker','exec',container,'install','-D','-m','0644',temporary,destination],check=True)
            subprocess.run(['docker','exec',container,'rm','-f',temporary],check=True)
    installed = subprocess.check_output(['docker','exec',container,'sha256sum',target],text=True).split()[0]
    if installed != BOOTSTRAP_SHA256:
        raise ValueError('restore_runtime_installed_hash_mismatch')


def empty_course_guard(container, course, plan, diagnostic):
    failed_at = int(datetime.fromisoformat(diagnostic['generated_at_utc'].replace('Z','+00:00')).timestamp())
    code = """define('CLI_SCRIPT',true);require('/var/www/html/config.php');
    $id=(int)$argv[1];$category=(int)$argv[2];$at=(int)$argv[3];
    $c=$DB->get_record('course',['id'=>$id],'id,category,idnumber,timecreated,timemodified');
    $safe=!$c || ((int)$c->category===$category && $c->idnumber!==$argv[4]
      && $c->timecreated>=$at-900 && $c->timecreated<=$at+5 && $c->timemodified<=$at+5
      && !$DB->record_exists('course_modules',['course'=>$id])
      && !$DB->record_exists_sql('SELECT 1 FROM {user_enrolments} ue JOIN {enrol} e ON e.id=ue.enrolid WHERE e.courseid=:course',['course'=>$id])
      && !$DB->record_exists_sql('SELECT 1 FROM {grade_grades} g JOIN {grade_items} i ON i.id=g.itemid WHERE i.courseid=:course',['course'=>$id]));
    echo json_encode(['safe'=>$safe,'exists'=>(bool)$c]);"""
    result = subprocess.check_output(['docker','exec',container,'php','-r',code,str(course),str(int(plan['target_category_id'])),str(failed_at),str(plan['target_course_marker'])],text=True)
    return json.loads(result)


def main():
    root, tree = Path(sys.argv[1]), sys.argv[2]
    if tree != SUPPORTED_TREE:
        return
    if not root.is_absolute() or root.is_symlink():
        raise ValueError('restore_runtime_unsafe_path')
    if (root/'reports/assistant-run.lock').is_symlink() or (root/'reports').is_symlink():
        raise ValueError('restore_runtime_unsafe_path')
    with (root/'reports/assistant-run.lock').open('a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        container = target_container(root)
        install_bootstrap(container)
        receipt = repair_pilot_state(root,lambda course,plan,diagnostic:empty_course_guard(container,course,plan,diagnostic))
        print('RESTORE_RUNTIME_READY '+json.dumps({'bootstrap_sha256':BOOTSTRAP_SHA256,'recovery':receipt},separators=(',',':')),flush=True)


if __name__ == '__main__':
    main()
