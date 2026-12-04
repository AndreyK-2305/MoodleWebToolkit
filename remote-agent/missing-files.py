"""Read-only, bounded view of missing-payload evidence; never reads payload bytes."""
import base64
import hashlib
import json
from pathlib import Path
import re
import sys


def read(path):
    if path.is_symlink() or any(parent.is_symlink() for parent in path.parents):
        raise ValueError('missing_files_unsafe_path')
    if path.stat().st_size > 8 * 1024 * 1024:
        raise ValueError('missing_files_document_too_large')
    raw = path.read_bytes()
    document = json.loads(raw.decode('utf-8-sig'))
    if not isinstance(document, dict):
        raise ValueError('missing_files_document_invalid')
    return document, hashlib.sha256(raw).hexdigest()


def collect(root):
    root = Path(root)
    phase = root / 'exports/phase6'
    rows = []
    incomplete = 0
    for path in sorted((phase / 'course-degradation-plans').glob('plan-*.json')):
        try:
            plan, sha = read(path)
            key = plan.get('course_key', '')
            if not re.fullmatch(r'COURSE-[A-Z0-9_-]+-[A-F0-9]{12}', key):
                continue
            applied = False
            checkpoint = phase / 'apply-checkpoints' / ('checkpoint-' + key.lower() + '.json')
            if checkpoint.exists():
                cp, _ = read(checkpoint)
                applied = (cp.get('checkpoint_status') == 'applied' and cp.get('course_key') == key
                           and cp.get('degradation_plan_sha256') == sha
                           and cp.get('source_backup_sha256') == plan.get('source_backup_sha256'))
            items = plan.get('items', [])
            if not isinstance(items, list):
                raise ValueError('missing_files_items_invalid')
            for item in items:
                if not isinstance(item, dict):
                    incomplete += 1
                    continue
                if item.get('type') != 'missing_payload':
                    continue
                identifier = int(item.get('file_id', 0))
                contenthash = item.get('contenthash', '')
                if identifier < 1 or not re.fullmatch(r'[a-f0-9]{40}', contenthash):
                    incomplete += 1
                    continue
                omitted = applied and item.get('blocking') is False and item.get('action') in [
                    'omit_known_missing', 'omit_missing_with_warning']
                rows.append({'course_key': key, 'source': str(plan.get('source', ''))[:64],
                             'source_course_id': int(plan.get('source_course_id', 0)), 'file_id': identifier,
                             'filename': str(item.get('filename', ''))[:255],
                             'component': str(item.get('component', ''))[:80],
                             'filearea': str(item.get('filearea', ''))[:80], 'contenthash': contenthash,
                             'state': 'OMITTED' if omitted else 'PENDING',
                             'classification': str(item.get('classification', ''))[:100]})
        except (OSError, ValueError, TypeError, KeyError):
            # A concurrent atomic publication or an invalid document is retried next read.
            incomplete += 1
    rows.sort(key=lambda row: (row['course_key'], row['file_id']))
    summary = {'total_references': len(rows), 'affected_courses': len({r['course_key'] for r in rows}),
               'omitted_references': sum(r['state'] == 'OMITTED' for r in rows),
               'pending_references': sum(r['state'] == 'PENDING' for r in rows),
               'incomplete_documents': incomplete}
    return summary, rows


def collect_groups(root):
    phase = Path(root) / 'exports/phase6'
    rows = []
    incomplete = 0
    seen = set()
    for path in sorted((phase / 'course-degradation-plans').glob('plan-*.json')):
        try:
            plan, sha = read(path)
            key = plan.get('course_key', '')
            if not re.fullmatch(r'COURSE-[A-Z0-9_-]+-[A-F0-9]{12}', key):
                continue
            created = {}
            checkpoint = phase / 'apply-checkpoints' / ('checkpoint-' + key.lower() + '.json')
            if checkpoint.exists():
                cp, _ = read(checkpoint)
                receipt = phase / 'group-recovery-verifications' / ('verification-' + key.lower() + '.json')
                if (cp.get('checkpoint_status') == 'applied' and cp.get('course_key') == key
                        and cp.get('degradation_plan_sha256') == sha
                        and cp.get('source_backup_sha256') == plan.get('source_backup_sha256')
                        and receipt.exists()):
                    proof, proofsha = read(receipt)
                    if (proofsha == cp.get('provisional_group_verification_sha256')
                            and proof.get('course_key') == key and proof.get('degradation_plan_sha256') == sha
                            and proof.get('source_backup_sha256') == plan.get('source_backup_sha256')):
                        for group in proof.get('verification', {}).get('groups', []):
                            if (isinstance(group, dict) and int(group.get('target_group_id', 0)) > 0
                                    and group.get('members_created') == 0 and group.get('manual_review_required') is True):
                                created[int(group['source_group_id'])] = int(group['target_group_id'])
            items = plan.get('items', [])
            if not isinstance(items, list):
                raise ValueError('provisional_group_items_invalid')
            for item in items:
                if not isinstance(item, dict) or item.get('type') != 'missing_source_group':
                    continue
                identifier = int(item.get('group_id', 0))
                if identifier < 1 or (key, identifier) in seen or item.get('members_created') != 0:
                    incomplete += 1
                    continue
                seen.add((key, identifier))
                rows.append({'course_key': key, 'source': str(plan.get('source', ''))[:64],
                             'source_course_id': int(plan.get('source_course_id', 0)), 'group_id': identifier,
                             'name': str(item.get('provisional_name', ''))[:255],
                             'submission_rows': max(0, int(item.get('submission_rows', 0))),
                             'members_created': 0, 'manual_review_required': True,
                             'target_group_id': created.get(identifier),
                             'state': 'CREATED' if identifier in created else 'PENDING'})
        except (OSError, ValueError, TypeError, KeyError, AttributeError):
            incomplete += 1
    for path in sorted((phase/'applied-group-repairs').glob('repair-*.json')):
        try:
            receipt, _ = read(path)
            key = receipt['course_key']
            if not re.fullmatch(r'COURSE-[A-Z0-9_-]+-[A-F0-9]{12}', key):
                raise ValueError('applied_group_repair_key_invalid')
            cp, sha = read(phase/'apply-checkpoints'/('checkpoint-'+key.lower()+'.json'))
            if (sha != receipt['original_checkpoint_sha256'] or cp.get('checkpoint_status') != 'applied'
                    or cp.get('course_key') != key or cp.get('source_backup_sha256') != receipt['source_backup_sha256']
                    or cp.get('degradation_plan_sha256') != receipt['degradation_plan_sha256']):
                raise ValueError('applied_group_repair_binding_invalid')
            for group in receipt['verification']['groups']:
                identifier = int(group['source_group_id'])
                if (identifier < 1 or int(group['target_group_id']) < 1 or (key,identifier) in seen
                        or group.get('members_created') != 0 or group.get('manual_review_required') is not True):
                    raise ValueError('applied_group_repair_group_invalid')
                seen.add((key,identifier))
                rows.append({'course_key':key,'source':str(receipt['source'])[:64],
                    'source_course_id':int(receipt['source_course_id']),'group_id':identifier,'name':str(group['name'])[:255],
                    'submission_rows':int(group['submission_rows']),'members_created':0,'manual_review_required':True,
                    'target_group_id':int(group['target_group_id']),'state':'CREATED'})
        except (OSError, ValueError, TypeError, KeyError, AttributeError):
            incomplete += 1
    rows.sort(key=lambda row: (row['course_key'], row['group_id']))
    summary = {'total_groups': len(rows), 'affected_courses': len({row['course_key'] for row in rows}),
               'created_groups': sum(row['state'] == 'CREATED' for row in rows),
               'pending_groups': sum(row['state'] == 'PENDING' for row in rows),
               'affected_submission_rows': sum(row['submission_rows'] for row in rows),
               'incomplete_documents': incomplete}
    return summary, rows


def collect_modules(root):
    phase = Path(root) / 'exports/phase6'
    rows = []
    incomplete = 0
    for path in sorted((phase/'course-degradation-plans').glob('plan-*.json')):
        try:
            plan, sha = read(path)
            key = plan.get('course_key', '')
            if not re.fullmatch(r'COURSE-[A-Z0-9_-]+-[A-F0-9]{12}', key):
                continue
            applied = False
            cppath = phase/'apply-checkpoints'/('checkpoint-'+key.lower()+'.json')
            if cppath.exists():
                cp, _ = read(cppath)
                applied = (cp.get('checkpoint_status') == 'applied' and cp.get('course_key') == key
                           and cp.get('degradation_plan_sha256') == sha
                           and cp.get('source_backup_sha256') == plan.get('source_backup_sha256'))
            items = plan.get('items', [])
            if not isinstance(items, list):
                raise ValueError('missing_modules_items_invalid')
            for item in items:
                if not isinstance(item, dict) or item.get('type') != 'missing_source_module':
                    continue
                if (item.get('module_type') != 'scorm' or item.get('source_instance') != 0
                        or item.get('transported_activities') != 0 or item.get('transported_files') != 0
                        or int(item.get('source_module_id',0)) < 1):
                    raise ValueError('missing_module_evidence_invalid')
                approved = item.get('blocking') is False and item.get('action') == 'omit_missing_module_with_warning'
                rows.append({'course_key':key, 'source':str(plan.get('source',''))[:64],
                    'source_course_id':int(plan.get('source_course_id',0)),
                    'source_module_id':int(item['source_module_id']), 'module_type':str(item['module_type'])[:30],
                    'approved':approved, 'state':'OMITTED' if approved and applied else 'PENDING'})
        except (OSError, ValueError, TypeError, KeyError, AttributeError):
            incomplete += 1
    rows.sort(key=lambda row:(row['course_key'],row['source_module_id']))
    return {'total_references':len(rows),'affected_courses':len({row['course_key'] for row in rows}),
            'omitted_references':sum(row['state']=='OMITTED' for row in rows),
            'pending_references':sum(row['state']=='PENDING' for row in rows),'incomplete_documents':incomplete}, rows


def collect_incidents(root):
    phase = Path(root) / 'exports/phase6'
    rows = []
    incomplete = 0
    for path in sorted((phase / 'course-worker-states').glob('state-*.json')):
        try:
            state, _ = read(path)
            key = state.get('course_key', '')
            if state.get('status') not in ['WAITING_MANUAL', 'FATAL_SYSTEMIC'] or not re.fullmatch(r'COURSE-[A-Z0-9_-]+-[A-F0-9]{12}', key):
                continue
            base = key.lower()
            planpath = phase / 'course-degradation-plans' / ('plan-' + base + '.json')
            plan, plansha = read(planpath) if planpath.exists() else ({}, None)
            cppath = phase / 'apply-checkpoints' / ('checkpoint-' + base + '.json')
            if cppath.exists():
                cp, _ = read(cppath)
                if (cp.get('checkpoint_status') == 'applied' and cp.get('course_key') == key
                        and cp.get('degradation_plan_sha256') == plansha
                        and cp.get('source_backup_sha256') == plan.get('source_backup_sha256')):
                    continue
            diagpath = phase / 'restore-diagnostics' / ('diagnostic-' + base + '.json')
            diag, _ = read(diagpath) if diagpath.exists() else ({}, None)
            if diag and diag.get('course_key') != key:
                raise ValueError('incident_course_mismatch')
            # Classify on the server. Never return raw SQL, names, answers or credentials.
            message = str(diag.get('error', '')) + '\n' + str(state.get('message', ''))
            code = 'UNCLASSIFIED_RESTORE_FAILURE'
            if re.search(r'(?:Hard memory limit|Allowed memory size) of [0-9]+ bytes exhausted', message):
                code = 'PHP_MEMORY_EXHAUSTED'
            elif re.search(r'No space left on device|errno[ =:]*28', message, re.I):
                code = 'DISK_SPACE_EXHAUSTED'
            elif 'random_stamp_semantic_conflict' in message:
                code = 'LEGACY_RANDOM_STAMP_CONFLICT'
            elif 'set_reference_cardinality_mismatch' in message:
                code = 'LEGACY_RANDOM_SLOT_MISMATCH'
            elif 'MODULE_ACTIVITY_ALIAS_UNRESOLVED' in message:
                code = 'LEGACY_ACTIVITY_MAPPING_UNRESOLVED'
            elif 'LOCAL_ALIAS_PAYLOAD_MISSING' in message:
                code = 'LOCAL_ALIAS_PAYLOAD_MISSING'
            elif 'MODULE_FILE_PAYLOAD_MISSING' in message:
                code = 'INTERNAL_FILE_PAYLOAD_UNVERIFIED'
            elif 'counts.assignment_submissions' in message:
                code = 'ASSIGNMENT_SUBMISSIONS_DIFFER'
            elif 'counts.quiz_attempts' in message:
                code = 'QUIZ_ATTEMPTS_DIFFER'
            elif 'counts.module_files' in message:
                code = 'MODULE_FILES_DIFFER'
            elif 'QUIZ_ATTEMPT_TRANSPORT_UNEXPLAINED' in message:
                code = 'QUIZ_TRANSPORT_UNEXPLAINED'
            elif 'nonrandom_question_content_changed' in message:
                code = 'QUESTION_BANK_CONTENT_GUARD'
            elif 'no contiene el directorio activities' in message:
                code = 'BACKUP_ACTIVITY_DIRECTORY_MISSING'
            elif 'módulo sin identidad de origen válida' in message or 'missing_source_module' in message:
                code = 'SOURCE_MODULE_REFERENCE_INVALID'
            elif diag.get('error_class') == 'stored_file_creation_exception':
                code = 'SHARED_FILE_CREATION_FAILED'
            elif diag.get('error_class') == 'file_exception':
                code = 'LOCAL_FILE_CREATION_FAILED'
            elif 'missing_payload' in message:
                code = 'SOURCE_PAYLOAD_MISSING'
            retry = diag.get('safe_to_retry')
            rows.append({'course_key': key, 'source': str(plan.get('source', ''))[:64],
                         'source_course_id': max(0, int(plan.get('source_course_id', 0))),
                         'code': code, 'stage': str(diag.get('stage', ''))[:64],
                         'error_class': str(diag.get('error_class', ''))[:100],
                         'safe_to_retry': retry if isinstance(retry, bool) else None})
        except (OSError, ValueError, TypeError, KeyError, AttributeError):
            incomplete += 1
    rows.sort(key=lambda row: row['course_key'])
    return {'total_pending_courses': len(rows), 'incomplete_documents': incomplete}, rows


def state_document(root):
    """Keep workflow state readable even when a batch diagnostic message is large."""
    value, _ = read(Path(root) / 'reports/assistant-state.json')
    result = {}
    for key in ['schema_version', 'assistant_version', 'updated_at_utc', 'stage', 'status', 'execution_mode']:
        if isinstance(value.get(key), (str, int)) and not isinstance(value.get(key), bool):
            result[key] = value[key][:100] if isinstance(value[key], str) else value[key]
    result['message'] = str(value.get('message', ''))[:500]
    result['destination_write_recorded'] = value.get('destination_write_recorded') is True
    paths = value.get('review_paths', [])
    result['review_paths'] = [p for p in paths[:12] if isinstance(p, str) and len(p) <= 200
                            and re.fullmatch(r'[A-Za-z0-9_.\\/-]+', p) and '..' not in p] if isinstance(paths, list) else []
    return result


def main():
    root, mode, offset = sys.argv[1:]
    if mode == 'state':
        print(base64.b64encode(json.dumps(state_document(root)).encode()).decode())
        return
    summary, rows = (collect_modules(root) if mode.startswith('modules-')
                     else collect_incidents(root) if mode.startswith('incidents-')
                     else collect_groups(root) if mode.startswith('groups-') else collect(root))
    if mode in ['summary', 'groups-summary', 'incidents-summary', 'modules-summary']:
        print(base64.b64encode(json.dumps(summary).encode()).decode())
    elif mode in ['page', 'groups-page', 'incidents-page', 'modules-page'] and re.fullmatch(r'[0-9]{1,7}', offset):
        start = int(offset)
        print(json.dumps({**summary, 'offset': start, 'limit': 20, 'items': rows[start:start + 20]}))
    else:
        raise ValueError('missing_files_invalid_arguments')


if __name__ == '__main__':
    main()
