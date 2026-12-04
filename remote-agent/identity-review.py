"""Closed, audited identity decisions; bundled into the versioned agent.

The compatible phase-3 runner never edits a sealed engine or an input inventory.
It publishes validated reconciliation outputs before the original assistant resumes.
"""
import base64
import csv
import fcntl
import gzip
import hashlib
import json
import io
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

RECONCILER_GZIP_BASE64 = '__GENERATED_RECONCILER__'
RECONCILER_SHA256 = '__GENERATED_SHA256__'
FILES = ['exports/phase3/identity_conflicts.csv', 'exports/phase3/summary.json',
         'config/identity-policy.json', 'config/identity_resolutions.csv',
         'config/fuzzy_identity_resolutions.csv']


def read(root, name):
    path = root / name
    if path.is_symlink() or not path.is_file() or path.stat().st_size > 256 * 1024 * 1024:
        raise ValueError('identity_review_unsafe_document')
    if any(p.is_symlink() for p in path.parents if p != root.parent):
        raise ValueError('identity_review_unsafe_path')
    return path.read_bytes()


def load(root, name):
    return json.loads(read(root, name).decode('utf-8-sig'))


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def snapshot(root):
    optional = ['reports/assistant-state.json', 'exports/phase4/target_user_plan.csv', 'exports/phase3/canonical_users.csv']
    names = FILES + [name for name in optional if (root / name).exists()]
    return digest('\n'.join(name + ':' + digest(read(root, name)) for name in names).encode())


def rows(root):
    result = list(csv.DictReader(io.StringIO(read(root, FILES[0]).decode('utf-8-sig'))))
    state = load(root, 'reports/assistant-state.json') if (root / 'reports/assistant-state.json').exists() else {}
    if state.get('stage') == '05-plan-usuarios' and (root / 'exports/phase4/target_user_plan.csv').exists():
        canonical = {r['canonical_id']: r for r in csv.DictReader(io.StringIO(read(root, 'exports/phase3/canonical_users.csv').decode('utf-8-sig')))}
        for row in csv.DictReader(io.StringIO(read(root, 'exports/phase4/target_user_plan.csv').decode('utf-8-sig'))):
            if not row.get('action', '').startswith('conflict'):
                continue
            identity = canonical.get(row['canonical_id'], {})
            missing = [field for field in ['firstname', 'lastname'] if not identity.get(field, '').strip()]
            if row['action'] == 'conflict_incomplete_identity' and missing and row.get('target_username') and row.get('target_email'):
                result.append({'conflict_fingerprint': 'PROFILE-' + row['canonical_id'], 'type': 'MISSING_REQUIRED_PROFILE_FIELDS',
                               'source_accounts': row['source_accounts'], 'canonical_id': row['canonical_id'],
                               'resolution_status': 'unresolved', 'missing_fields': missing})
            elif row['action'] != 'conflict_incomplete_identity' or not row.get('target_username') or not row.get('target_email'):
                result.append({'conflict_fingerprint': 'PLAN-' + row['canonical_id'], 'type': 'UNSUPPORTED_TARGET_PLAN_CONFLICT',
                               'source_accounts': row['source_accounts'], 'resolution_status': 'unresolved'})
    return result


def blocking(row):
    return row.get('resolution_status') == 'unresolved'


def page(root, offset, view):
    allrows = rows(root)
    selected = [r for r in allrows if view == 'all' or (view == 'blocking' and blocking(r))
                or (view == 'pending' and r.get('resolution_status') == 'pending_relink')]
    chunk = selected[offset:offset + 10]
    wanted = {key for row in chunk for key in row.get('source_accounts', '').split('|') if key}
    accounts = {}
    for source in load(root, 'exports/phase3/summary.json')['configured_sources']:
        document = load(root, f'exports/phase3/identity-{source}.json')
        for user in document['users']:
            key = str(user.get('source') or source) + ':' + str(user['source_user_id'])
            if key in wanted:
                accounts[key] = {'key': key, 'name': (str(user.get('firstname', '')) + ' ' + str(user.get('lastname', '')))[:120],
                                 'username': str(user.get('username', ''))[:100], 'email': str(user.get('email', ''))[:120]}
    return {'snapshot': snapshot(root), 'total': len(allrows), 'blocking': sum(map(blocking, allrows)),
            'affected_accounts': len({key for row in allrows for key in row.get('source_accounts', '').split('|') if key}),
            'email_blocking': sum(blocking(r) and r.get('type') == 'EMAIL_NORMALIZATION_INVALID' for r in allrows),
            'profile_blocking': sum(r.get('type') == 'MISSING_REQUIRED_PROFILE_FIELDS' for r in allrows),
            'missing_firstname': sum('firstname' in r.get('missing_fields', []) for r in allrows),
            'missing_lastname': sum('lastname' in r.get('missing_fields', []) for r in allrows),
            'pending_relink': sum(r.get('resolution_status') == 'pending_relink' for r in allrows),
            'filtered_total': len(selected), 'offset': offset,
            'items': [{'fingerprint': r.get('conflict_fingerprint', ''), 'type': r.get('type', ''),
                       'status': r.get('resolution_status', ''), 'missing_fields': r.get('missing_fields', []),
                       'accounts': [accounts.get(k, {'key': k}) for k in r.get('source_accounts', '').split('|')][:3]}
                      for r in chunk],
            'technical_pending': load(root, 'exports/phase3/summary.json').get('technical_pending_email_count', 0),
            'technical_profile_pending': load(root, 'exports/phase3/summary.json').get('technical_pending_profile_accounts', 0),
            'can_keep_all': all(r.get('type') in ['EMAIL_NORMALIZATION_INVALID', 'MISSING_REQUIRED_PROFILE_FIELDS'] and len(r.get('source_accounts', '').split('|')) == 1
                                for r in allrows if blocking(r))}


def atomic(path, raw):
    if path.is_symlink() or any(parent.is_symlink() for parent in path.parents):
        raise ValueError('identity_review_unsafe_path')
    fd, temporary = tempfile.mkstemp(prefix='.identity-review-', dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as handle:
            handle.write(raw)
            handle.flush()
            os.fsync(handle.fileno())
        os.chmod(temporary, path.stat().st_mode & 0o777 if path.exists() else 0o644)
        owner = path.stat() if path.exists() else path.parent.stat()
        if os.geteuid() == 0:
            os.chown(temporary, owner.st_uid, owner.st_gid)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def submit(root, answer):
    if answer.get('mode') != 'KEEP_ALL' or not isinstance(answer.get('allow_technical'), bool):
        raise ValueError('identity_review_decision_invalid')
    for key in ['operator', 'evidence_reference', 'justification']:
        if not isinstance(answer.get(key), str) or not 3 <= len(answer[key].strip()) <= 500:
            raise ValueError('identity_review_evidence_required')
    if not re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z', str(answer.get('decision_timestamp_utc', ''))):
        raise ValueError('identity_review_timestamp_invalid')
    if (root / 'reports/destination-write.lock.json').exists():
        raise ValueError('destination_already_written')
    policy = load(root, 'config/identity-policy.json')
    request_sha = digest(json.dumps(answer, sort_keys=True, ensure_ascii=False).encode())
    previous = policy.get('web_identity_review', {})
    if previous.get('request_sha256') == request_sha:
        return previous
    if not re.fullmatch(r'[a-f0-9]{64}', str(answer.get('snapshot', ''))) or snapshot(root) != answer['snapshot']:
        raise ValueError('identity_review_stale_snapshot')
    conflicts = rows(root)
    hard = [r for r in conflicts if blocking(r)]
    if any(r.get('resolution_status') not in ['pending_relink', 'resolved', 'unresolved', 'warning', ''] for r in conflicts):
        raise ValueError('identity_review_unsupported_state')
    if any(r.get('type') == 'EMAIL_NORMALIZATION_INVALID' for r in hard) and not answer['allow_technical']:
        raise ValueError('identity_review_explicit_technical_approval_required')
    if any(r.get('type') == 'MISSING_REQUIRED_PROFILE_FIELDS' for r in hard) and answer.get('allow_profile') is not True:
        raise ValueError('identity_review_explicit_profile_approval_required')
    decisions = list(policy.get('target_email_decisions', []))
    profiles = list(policy.get('target_profile_decisions', []))
    wanted = {key for conflict in hard for key in conflict.get('source_accounts', '').split('|') if key}
    users_by_key = {}
    for source in load(root, 'exports/phase3/summary.json')['configured_sources']:
        for user in load(root, f'exports/phase3/identity-{source}.json')['users']:
            key = source + ':' + str(user['source_user_id'])
            if key in wanted:
                users_by_key[key] = user
    mappings = csv.DictReader(io.StringIO(read(root, 'exports/phase3/source_user_map.csv').decode('utf-8-sig')))
    mappings_by_key = {r['source'] + ':' + r['source_user_id']: r for r in mappings if r['source'] + ':' + r['source_user_id'] in wanted}
    for conflict in hard:
        keys = conflict.get('source_accounts', '').split('|')
        if conflict.get('type') not in ['EMAIL_NORMALIZATION_INVALID', 'MISSING_REQUIRED_PROFILE_FIELDS'] or len(keys) != 1:
            raise ValueError('identity_review_requires_individual_resolution')
        key = keys[0]
        user = users_by_key[key]
        # Canonical ids are read from the native mapping, never supplied by the browser.
        mapping = mappings_by_key[key]
        if conflict['type'] == 'MISSING_REQUIRED_PROFILE_FIELDS':
            for field in conflict['missing_fields']:
                if field not in ['firstname', 'lastname'] or str(user.get(field, '')).strip():
                    raise ValueError('identity_review_real_name_must_not_change')
                previous = next((d for d in profiles if d['canonical_id'] == mapping['canonical_id'] and d['field'] == field), None)
                if previous:
                    if previous['source_account'] != key or previous['original_value_sha256'] != digest(str(user.get(field, '')).encode()):
                        raise ValueError('identity_review_existing_decision_changed')
                    continue
                profiles.append({'canonical_id': mapping['canonical_id'], 'source_account': key, 'field': field,
                                 'original_value_sha256': digest(str(user.get(field, '')).encode()), 'decision': 'technical_pending',
                                 'approved_by': answer['operator'], 'approved_at_utc': answer['decision_timestamp_utc'],
                                 'evidence_reference': answer['evidence_reference'], 'justification': answer['justification']})
            continue
        previous = next((d for d in decisions if d['canonical_id'] == mapping['canonical_id']), None)
        if previous:
            if previous['source_account'] != key or previous['original_email_sha256'] != digest(str(user['email']).encode()):
                raise ValueError('identity_review_existing_decision_changed')
            continue
        decisions.append({'canonical_id': mapping['canonical_id'], 'source_account': key,
                          'original_email_sha256': digest(str(user['email']).encode()), 'decision': 'technical_pending',
                          'approved_by': answer['operator'], 'approved_at_utc': answer['decision_timestamp_utc'],
                          'evidence_reference': answer['evidence_reference'], 'justification': answer['justification']})
    receipt = {'request_sha256': request_sha, 'input_snapshot': answer['snapshot'],
               'kept': len({key for row in conflicts for key in row.get('source_accounts', '').split('|') if key}),
               'technical_pending': len(decisions), 'profile_pending': len({d['canonical_id'] for d in profiles}),
               'merged': 0, 'excluded': 0,
               'approved_by': answer['operator'], 'approved_at_utc': answer['decision_timestamp_utc'],
               'evidence_reference': answer['evidence_reference'], 'justification': answer['justification']}
    if policy.get('web_identity_review'):
        policy.setdefault('web_identity_review_history', []).append(policy['web_identity_review'])
    policy.update(target_email_decisions=decisions, target_profile_decisions=profiles, web_identity_review=receipt)
    atomic(root / 'config/identity-policy.json', (json.dumps(policy, ensure_ascii=False, indent=2) + '\n').encode())
    return receipt


def run(root):
    if (root / 'reports/destination-write.lock.json').exists():
        raise ValueError('destination_already_written')
    summary = load(root, 'exports/phase3/summary.json')
    policy = load(root, 'config/identity-policy.json')
    receipt = policy.get('web_identity_review', {})
    if not receipt.get('request_sha256'):
        raise ValueError('identity_review_not_approved')
    for source, expected in summary['input_sha256'].items():
        if digest(read(root, f'exports/phase3/identity-{source}.json')) != expected:
            raise ValueError('identity_review_source_changed')
    limit = '2G'
    for line in read(root, '.env').decode().splitlines():
        if line.startswith('CONSOLIDATION_PHP_MEMORY_LIMIT='):
            limit = line.split('=', 1)[1].strip().strip('\"\'').upper()
    if not re.fullmatch(r'[1-9][0-9]{0,12}[KMG]?', limit):
        raise ValueError('consolidation_php_memory_limit_invalid')
    ids = subprocess.check_output(['docker', 'ps', '-q', '--filter', 'label=com.docker.compose.service=moodle-target'], text=True).split()
    containers = json.loads(subprocess.check_output(['docker', 'inspect', *ids])) if ids else []
    matches = [c['Id'] for c in containers if any(m.get('Source') == str(root / 'exports') and m.get('Destination') == '/exports' for m in c['Mounts'])]
    if len(matches) != 1:
        raise ValueError('identity_review_target_ambiguous')
    container = matches[0]
    raw = gzip.decompress(base64.b64decode(RECONCILER_GZIP_BASE64))
    if digest(raw) != RECONCILER_SHA256:
        raise ValueError('identity_review_reconciler_hash_mismatch')
    token = digest((receipt['request_sha256'] + digest(read(root, 'config/fuzzy_identity_resolutions.csv')) + RECONCILER_SHA256).encode())
    stage = root / 'exports/phase3-review' / token
    if stage.is_symlink() or any(parent.is_symlink() for parent in stage.parents):
        raise ValueError('identity_review_unsafe_path')
    stage.mkdir(parents=True, exist_ok=True)
    os.chmod(stage.parent, 0o755)
    os.chmod(stage, 0o755)
    with tempfile.TemporaryDirectory(prefix='mwt-identity-') as work:
        runner = Path(work) / 'reconcile-identities.php'
        runner.write_bytes(raw)
        private = subprocess.check_output(['docker', 'exec', container, 'mktemp', '-d', '/tmp/mwt-identity-XXXXXXXXXXXX'], text=True).strip()
        if not re.fullmatch(r'/tmp/mwt-identity-[A-Za-z0-9]{12}', private):
            raise ValueError('identity_review_temporary_path_invalid')
        prefix = private + '/reconcile'
        copies = [(runner, prefix + '.php'), (root / 'config/identity-policy.json', prefix + '-policy.json'),
                  (root / 'config/identity_resolutions.csv', prefix + '-resolutions.csv'),
                  (root / 'config/fuzzy_identity_resolutions.csv', prefix + '-fuzzy.csv')]
        try:
            for path, target in copies:
                subprocess.run(['docker', 'cp', str(path), container + ':' + target], check=True)
                subprocess.run(['docker', 'exec', container, 'chmod', '0644', target], check=True)
            command = ['docker', 'exec', container, 'php', '-d', 'memory_limit=' + limit, prefix + '.php',
                       '--input=/exports/phase3', '--output=/exports/phase3-review/' + token,
                       '--sources=' + ','.join(summary['configured_sources']), '--targetid=' + summary['configured_target']['id'],
                       '--targetname=' + summary['configured_target']['name'], '--confighash=' + summary['config_sha256'],
                       '--resolutions=' + prefix + '-resolutions.csv', '--fuzzyresolutions=' + prefix + '-fuzzy.csv',
                       '--identitypolicy=' + prefix + '-policy.json', '--expectlab=0']
            print('IDENTITY_RECONCILER version=8.3.3 memory_limit=' + limit + ' write=0', flush=True)
            subprocess.run(command, check=True)
        finally:
            subprocess.run(['docker', 'exec', container, 'rm', '-f', *[target for _, target in copies]], check=False)
            subprocess.run(['docker', 'exec', container, 'rmdir', private], check=False)
    result = json.loads((stage / 'summary.json').read_text(encoding='utf-8-sig'))
    if (result['identity_conflicts_unresolved'] != 0 or result['phase4_expected']['identity_review_pending'] != 0
            or result['phase4_expected']['blocked_identities'] != 0
            or result['source_accounts'] != summary['source_accounts']
            or result['canonical_identities'] != summary['canonical_identities']
            or result['phase4_expected']['excluded_identities'] != summary['phase4_expected']['excluded_identities']):
        raise ValueError('identity_review_result_requires_further_decisions')
    history = root / 'reports/identity-review-history' / token
    if history.is_symlink() or any(parent.is_symlink() for parent in history.parents):
        raise ValueError('identity_review_unsafe_path')
    history.mkdir(parents=True, exist_ok=True)
    outputs = sorted(stage.iterdir(), key=lambda p: p.name == 'summary.json')
    for path in outputs:
        if path.is_symlink() or not path.is_file() or path.name.startswith('identity-'):
            raise ValueError('identity_review_unexpected_output')
        destination = root / 'exports/phase3' / path.name
        if destination.exists() and not (history / path.name).exists():
            os.link(destination, history / path.name)
        atomic(destination, path.read_bytes())
    print('IDENTITY_REVIEW_APPLIED kept=' + str(receipt['kept']) + ' merged=0 excluded=0 technical_pending=' + str(receipt['technical_pending']), flush=True)


def main():
    root, mode = Path(sys.argv[1]), sys.argv[2]
    if root.is_symlink() or not root.is_absolute():
        raise ValueError('identity_review_runtime_invalid')
    if mode == 'page':
        offset, view = int(sys.argv[3]), sys.argv[4]
        if offset < 0 or offset > 1000000 or view not in ['all', 'blocking', 'pending']:
            raise ValueError('identity_review_page_invalid')
        print(json.dumps(page(root, offset, view), ensure_ascii=False, separators=(',', ':')))
    else:
        with open(root / 'reports/assistant-run.lock', 'a') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if mode == 'submit':
                print(json.dumps(submit(root, json.loads(sys.argv[3])), ensure_ascii=False, separators=(',', ':')))
            elif mode == 'run':
                run(root)
            else:
                raise ValueError('identity_review_mode_invalid')


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError, StopIteration, KeyError, subprocess.SubprocessError) as error:
        print('IDENTITY_REVIEW_ERROR ' + str(error), file=sys.stderr)
        sys.exit(65)
