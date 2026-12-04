"""Journaled upgrade of a paused runtime; never touches Moodle, exports or S3.

Only a release explicitly declaring compatibility with the current immutable tree
may replace engine files. A crash leaves a journal that is rolled back on retry.
The original execution binding and both immutable distributions remain intact.
"""
from datetime import datetime, timezone
import fcntl
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import sys
import tempfile


def digest(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def atomic(path, data, owner=None, mode=0o600):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
        temp = Path(stream.name)
        stream.write(data)
        stream.flush()
        os.fsync(stream.fileno())
    try:
        os.chmod(temp, mode)
        if owner is not None and hasattr(os, 'chown'):
            os.chown(temp, *owner)
        os.replace(temp, path)
        if os.name == 'posix':
            fd = os.open(path.parent, os.O_RDONLY)
            try:
                os.fsync(fd)
            finally:
                os.close(fd)
    finally:
        temp.unlink(missing_ok=True)


def mutable(name):
    return name == 'config.yaml' or name.startswith(('config/', 'docker/custom-plugins/'))


def entries(root):
    result = {}
    for line in (root / 'FILES.sha256').read_text().splitlines():
        match = re.fullmatch(r'([a-f0-9]{64})  \./(.+)', line)
        if not match:
            raise ValueError('upgrade_manifest_invalid')
        sha, name = match.groups()
        if not name or PurePosixPath(name).is_absolute() or '..' in PurePosixPath(name).parts or name in result:
            raise ValueError('upgrade_path_invalid')
        if not mutable(name):
            result[name] = sha
    result['FILES.sha256'] = digest(root / 'FILES.sha256')
    return result


def safe(root, name):
    path = root / name
    if path.is_symlink() or any(p.is_symlink() for p in path.parents):
        raise ValueError('upgrade_symlink_rejected')
    return path


def verify(root, inventory):
    for name, sha in inventory.items():
        path = safe(root, name)
        if not path.is_file() or digest(path) != sha:
            raise ValueError('upgrade_engine_modified')


def profile_tree(raw):
    values = re.findall(rb'^TOOL_TREE=([a-f0-9]{64})$', raw, re.M)
    if len(values) != 1:
        raise ValueError('upgrade_profile_invalid')
    return values[0].decode()


def upgrade(runtime, oldstore, newstore, profile, oldtree, newtree, hook=None):
    runtime, oldstore, newstore, profile = map(Path, (runtime, oldstore, newstore, profile))
    for path in (runtime, oldstore, newstore, profile):
        safe(path.parent, path.name)
    contract = json.loads((newstore / 'UPGRADE.json').read_text())
    if oldtree not in contract.get('compatible_from', []) or contract.get('schema_version') != 1:
        raise ValueError('upgrade_incompatible_release')
    old = entries(oldstore)
    new = entries(newstore)
    verify(oldstore, old)
    verify(newstore, new)
    stat = runtime.stat()
    owner = (stat.st_uid, stat.st_gid)
    archive = runtime / 'reports/engine-upgrades' / newtree
    safe(runtime, str(archive.relative_to(runtime)))
    archive.mkdir(parents=True, exist_ok=True, mode=0o700)
    journal = archive / 'journal.json'
    receipt = archive / 'receipt.json'
    safe(runtime, 'reports/assistant-run.lock')
    with (runtime / 'reports/assistant-run.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        state = json.loads((runtime / 'reports/assistant-state.json').read_text(encoding='utf-8-sig'))
        if state.get('stage') not in contract.get('paused_stages', []) or state.get('status') not in ['blocked', 'waiting_user', 'waiting_manual']:
            raise ValueError('upgrade_stage_not_paused')
        batch_written = (runtime / 'exports/phase6/batch_manifest.json').exists() or (runtime / 'exports/phase6/category_apply_summary.json').exists()
        preserving_closure = state.get('stage') == '16-paquete-sitio' and contract.get('preserves_phase7_contracts') is True
        preserving_batch = (state.get('stage') == '13-aplicar-lote' or preserving_closure) and contract.get('preserves_applied_phase6_contracts') is True
        if batch_written and not preserving_batch:
            raise ValueError('upgrade_batch_already_written')
        if preserving_batch:
            workers = json.loads((runtime / 'reports/fase-6-workers-status.json').read_text(encoding='utf-8-sig'))
            if workers.get('active'):
                raise ValueError('upgrade_workers_still_active')
        if preserving_closure:
            closure = json.loads((runtime / 'exports/phase7/closure_summary.json').read_text(encoding='utf-8-sig'))
            if (workers.get('pending') != 0 or workers.get('total', 0) < 1 or
                    workers.get('completed', 0) + workers.get('failed', 0) != workers['total'] or
                    closure.get('closure_status') not in ['evidence_consolidated', 'lab_validated', 'benchmark_measurement_closed'] or
                    closure.get('config_sha256') != digest(runtime / 'config.yaml')):
                raise ValueError('upgrade_closure_not_ready')
        if receipt.exists():
            done = json.loads(receipt.read_text())
            if done['from_tree'] != oldtree or done['to_tree'] != newtree or profile_tree(profile.read_bytes()) != newtree:
                raise ValueError('upgrade_receipt_mismatch')
            verify(runtime, new)
            return done
        if journal.exists():
            previous = json.loads(journal.read_text())
            if previous['from_tree'] != oldtree or previous['to_tree'] != newtree:
                raise ValueError('upgrade_journal_mismatch')
            for name in previous['changed']:
                target = safe(runtime, name)
                backup = safe(archive / 'before', name)
                if target.exists() and digest(target) not in {old.get(name), new.get(name)}:
                    raise ValueError('upgrade_runtime_changed_since_interruption')
                if name in old:
                    if not backup.is_file() or digest(backup) != old[name]:
                        raise ValueError('upgrade_backup_invalid')
                    atomic(target, backup.read_bytes(), owner, backup.stat().st_mode & 0o777)
                elif target.exists():
                    if name not in new or digest(target) != new[name]:
                        raise ValueError('upgrade_new_file_modified')
                    target.unlink()
            atomic(profile, (archive / 'profile.before').read_bytes())
            verify(runtime, old)
            journal.unlink()
        if profile_tree(profile.read_bytes()) != oldtree:
            raise ValueError('upgrade_source_tree_mismatch')
        verify(runtime, old)
        changed = sorted(name for name in old.keys() | new.keys() if old.get(name) != new.get(name))
        changed = [n for n in changed if n != 'FILES.sha256'] + ['FILES.sha256']
        for name in changed:
            target = safe(runtime, name)
            if name not in old and target.exists():
                raise ValueError('upgrade_untracked_file_collision')
            if name in old:
                backup = archive / 'before' / name
                backup.parent.mkdir(parents=True, exist_ok=True)
                shutil.copy2(target, backup)
        protected = [runtime / '.env', runtime / 'config.yaml', runtime / 'reports/assistant-state.json',
                     runtime / 'reports/destination-write.lock.json']
        protected += [p for p in (runtime / 'config').rglob('*') if p.is_file()]
        if preserving_batch:
            for name in ['exports/phase4', 'exports/phase5', 'exports/phase6/apply-checkpoints', 'exports/phase6/course-worker-states']:
                protected += [p for p in (runtime / name).rglob('*') if p.is_file()]
            protected += [runtime / 'exports/phase6' / name for name in ['batch_manifest.json', 'course_plan.csv', 'category_plan.csv', 'plan_summary.json']]
        if preserving_closure:
            protected += [p for p in (runtime / 'exports/phase7').rglob('*') if p.is_file()]
            protected += [p for p in (runtime / 'exports/phase6/benchmark-exceptions').rglob('*') if p.is_file()]
            protected += [runtime / 'exports/phase6' / name for name in ['benchmark-policy.json', 'benchmark-acceptance.json',
                'benchmark-worker-status.json', 'benchmark-resume.json', 'benchmark-themes.json', 'batch_apply_summary.json',
                'course_map.csv', 'batch_verification.json', 'batch_verification.csv']]
        protected_hashes = {str(p.relative_to(runtime)): digest(safe(runtime, str(p.relative_to(runtime))))
                            for p in protected if p.is_file()}
        rawprofile = profile.read_bytes()
        atomic(archive / 'profile.before', rawprofile)
        data = {'from_tree': oldtree, 'to_tree': newtree, 'changed': changed, 'protected_sha256': protected_hashes}
        atomic(journal, json.dumps(data).encode())
        try:
            for name in changed:
                target = safe(runtime, name)
                if name in new:
                    source = safe(newstore, name)
                    target.parent.mkdir(parents=True, exist_ok=True)
                    atomic(target, source.read_bytes(), owner, source.stat().st_mode & 0o777)
                else:
                    target.unlink()
                if hook:
                    hook(name)
            verify(runtime, new)
            if any(digest(runtime / name) != sha for name, sha in protected_hashes.items()):
                raise ValueError('upgrade_protected_file_changed')
            atomic(profile, rawprofile.replace(oldtree.encode(), newtree.encode()))
            done = {**data, 'verified': True, 'stage': state['stage'],
                    'completed_at_utc': datetime.now(timezone.utc).isoformat(), 'moodle_writes': False,
                    'exports_modified': False, 's3_modified': False}
            atomic(receipt, json.dumps(done, indent=2).encode())
            journal.unlink()
            return done
        except BaseException:
            # Journal deliberately survives; the next attempt restores the original engine first.
            raise


def main():
    if len(sys.argv) != 7:
        raise ValueError('upgrade_invalid_arguments')
    result = upgrade(*sys.argv[1:])
    print(json.dumps({k: result[k] for k in ['from_tree', 'to_tree', 'verified', 'stage', 'completed_at_utc',
                                         'moodle_writes', 'exports_modified', 's3_modified']}))


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError, BlockingIOError) as error:
        print(str(error), file=sys.stderr)
        sys.exit(84)
