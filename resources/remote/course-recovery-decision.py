import csv
import fcntl
import hashlib
import io
import json
import os
from pathlib import Path
import re
import tempfile

root = Path('/srv/mwt-destinations') / request['profile']
phase = root / 'exports/phase6'
fields = ['course_key', 'type', 'relation', 'identifier', 'decision', 'operator', 'evidence', 'reason']


def read_json(path):
    if path.is_symlink() or not path.is_file():
        raise RuntimeError('evidence_unavailable')
    return json.loads(path.read_text(encoding='utf-8-sig'))


def options(keys):
    for key in keys:
        if not re.fullmatch(r'COURSE-[A-Z0-9_-]+-[A-F0-9]{12}', key):
            continue
        basename = key.lower()
        path = phase / 'course-degradation-plans' / ('plan-' + basename + '.json')
        state_path = phase / 'course-worker-states' / ('state-' + basename + '.json')
        if not path.is_file() or not state_path.is_file():
            continue
        if (phase / 'apply-checkpoints' / ('checkpoint-' + basename + '.json')).exists():
            continue
        plan = read_json(path)
        state = read_json(state_path)
        if (plan.get('course_key') != key or state.get('course_key') != key
                or state.get('status') != 'WAITING_MANUAL'):
            continue
        for item in plan.get('items', []):
            sha = plan.get('source_backup_sha256', '')
            if item.get('source_backup_sha256', sha) != sha or not re.fullmatch(r'[a-f0-9]{64}', sha):
                continue
            evidence = {'course_key': key, 'source_backup_sha256': sha,
                        'manifest_sha256': plan.get('batch_manifest_sha256')}
            if (item.get('type') == 'course_badges'
                    and (item.get('blocking') is True or item.get('decision') in ['preserve_badges', 'omit_badges'])):
                yield dict(evidence, type='course_badges', definition_xml_bytes=item['definition_xml_bytes'])
            if (item.get('type') == 'incomplete_quiz_attempts' and item.get('blocking') is True
                    and re.fullmatch(r'[a-f0-9]{64}', item.get('attempts_sha256',''))):
                yield dict(evidence, type='incomplete_quiz_attempts',
                           attempt_count=item['attempt_count'], attempts_sha256=item['attempts_sha256'])
            if (item.get('type') == 'missing_source_module' and item.get('blocking') is True
                    and item.get('module_type') == 'scorm' and item.get('source_instance') == 0
                    and item.get('transported_activities') == 0 and item.get('transported_files') == 0
                    and type(item.get('source_module_id')) is int and item['source_module_id'] > 0):
                yield dict(evidence, type='missing_source_module', source_module_id=item['source_module_id'])


def write_csv(path, rows):
    if path.is_symlink() or not path.is_file():
        raise RuntimeError('resolutions_unavailable')
    stat = path.stat()
    output = tempfile.NamedTemporaryFile(dir=path.parent, mode='w', newline='', encoding='utf-8', delete=False)
    temporary = Path(output.name)
    try:
        with output:
            writer = csv.DictWriter(output, fieldnames=fields, lineterminator='\n')
            writer.writeheader()
            writer.writerows(rows)
            output.flush()
            os.fsync(output.fileno())
        os.chown(temporary, stat.st_uid, stat.st_gid)
        os.chmod(temporary, stat.st_mode & 0o777)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


if root.resolve() != root or phase.resolve() != phase:
    raise RuntimeError('invalid_runtime_path')
if request['action'] == 'list':
    print(json.dumps(list(options(request['keys']))))
else:
    key = request['course_key']
    config = root / 'config'
    if config.resolve() != config:
        raise RuntimeError('invalid_configuration_path')
    lockfd = os.open(config / '.web-course-recovery-decisions.lock', os.O_NOFOLLOW | os.O_CREAT | os.O_WRONLY, 0o600)
    with os.fdopen(lockfd, 'w') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        state = read_json(root / 'reports/assistant-state.json')
        if state.get('status') != 'waiting_manual':
            raise RuntimeError('execution_not_waiting')
        decision = request['decision']
        if decision in ['preserve_badges', 'omit_badges']:
            kind, relation = 'course_badges', 'badges'
        elif decision == 'omit_incomplete_quiz_attempts':
            kind, relation = 'incomplete_quiz_attempts', 'quiz_attempts'
        elif decision == 'omit_empty_scorm':
            kind, relation = 'missing_source_module', 'modules'
        else:
            raise RuntimeError('invalid_decision')
        module_id = request.get('source_module_id') if kind == 'missing_source_module' else None
        pending = next((item for item in options([key]) if item['type'] == kind
                        and item.get('source_module_id') == module_id), None)
        manifest = phase / 'batch_manifest.json'
        if (pending is None or pending['source_backup_sha256'] != request['source_backup_sha256']
                or manifest.is_symlink()
                or hashlib.sha256(manifest.read_bytes()).hexdigest() != pending['manifest_sha256']):
            raise RuntimeError('review_evidence_changed')
        source = config / 'phase6-degradation-resolutions.csv'
        mirror = phase / 'degradation-resolutions.csv'
        if source.is_symlink() or mirror.is_symlink() or not mirror.is_file():
            raise RuntimeError('invalid_resolution_path')
        reader = csv.DictReader(io.StringIO(source.read_text(encoding='utf-8-sig')))
        if reader.fieldnames != fields:
            raise RuntimeError('invalid_resolution_schema')
        rows = list(reader)
        identifier = '' if module_id is None else str(module_id)
        keep = [row for row in rows if (row['course_key'], row['type'], row['identifier']) != (key, kind, identifier)]
        evidence = 'backup_sha256=' + pending['source_backup_sha256']
        if kind == 'incomplete_quiz_attempts':
            if request.get('attempts_sha256') != pending['attempts_sha256']:
                raise RuntimeError('review_evidence_changed')
            evidence += ';attempts_sha256=' + pending['attempts_sha256']
        row = {'course_key': key, 'type': kind, 'relation': relation, 'identifier': identifier,
               'decision': 'accept_warning' if decision == 'omit_empty_scorm' else decision,
               'operator': 'platform-user-' + str(request['actor_id']),
               'evidence': evidence,
               'reason': 'El administrador autorizó esta decisión desde la plataforma.'}
        write_csv(source, keep + [row])
        write_csv(mirror, keep + [row])
        print(json.dumps({'course_key': key, 'decision': decision, 'type': kind, 'evidence': evidence, 'source_module_id': module_id,
                          'source_backup_sha256': pending['source_backup_sha256']}))
