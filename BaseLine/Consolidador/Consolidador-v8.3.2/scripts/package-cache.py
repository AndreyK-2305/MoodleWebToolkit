"""Durable receipts for verified, extracted source packages; never accesses S3."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import stat
import sys
from datetime import datetime, timezone

RECEIPT = '.mwt-import.json'


def digest(path):
    h = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(4 * 1024 * 1024), b''):
            h.update(block)
    return h.hexdigest()


def regular(path):
    st = path.lstat()
    if not stat.S_ISREG(st.st_mode):
        raise ValueError('PACKAGE_CACHE_UNSAFE_FILE')
    return [st.st_size, st.st_mtime_ns, st.st_ino, st.st_dev]


def snapshot(root):
    result = {}
    for directory, folders, files in os.walk(root, followlinks=False):
        for name in folders:
            if (Path(directory) / name).is_symlink():
                raise ValueError('PACKAGE_CACHE_UNSAFE_DIRECTORY')
        for name in files:
            path = Path(directory) / name
            relative = path.relative_to(root).as_posix()
            if relative != RECEIPT:
                result[relative] = regular(path)
    return result


def read_receipt(root):
    if root.is_symlink() or not root.is_dir():
        raise ValueError('PACKAGE_CACHE_UNSAFE_ROOT')
    regular(root / RECEIPT)
    receipt = json.loads((root / RECEIPT).read_text())
    meta = receipt['package']
    if receipt['schema_version'] != '1.0' or meta['SourceId'] != root.name:
        raise ValueError('PACKAGE_CACHE_INVALID_RECEIPT')
    if Path(meta['PackageRoot']).resolve() != root.resolve():
        raise ValueError('PACKAGE_CACHE_ROOT_CHANGED')
    if snapshot(root) != receipt['files']:
        raise ValueError('PACKAGE_CACHE_FILES_CHANGED')
    if digest(root / 'manifest.json') != meta['ManifestSha256']:
        raise ValueError('PACKAGE_CACHE_MANIFEST_CHANGED')
    return receipt


def scan(runtime):
    directory = runtime / 'exports/packages'
    if directory.is_symlink():
        raise ValueError('PACKAGE_CACHE_UNSAFE_ROOT')
    if not directory.exists():
        return []
    return [read_receipt(root) for root in sorted(directory.iterdir())
            if (root / RECEIPT).exists()]


def commit(runtime, staging, metadata):
    meta = json.loads(metadata.read_text(encoding='utf-8-sig'))
    source = meta['SourceId']
    import re
    if not re.fullmatch(r'[a-z][a-z0-9_-]{0,63}', source):
        raise ValueError('PACKAGE_CACHE_SOURCE_INVALID')
    if not re.fullmatch(r'[0-9a-f]{64}', meta['ZipSha256']):
        raise ValueError('PACKAGE_CACHE_SHA_INVALID')
    parent = runtime / 'exports/packages'
    parent.mkdir(parents=True, exist_ok=True)
    if parent.is_symlink() or staging.is_symlink():
        raise ValueError('PACKAGE_CACHE_UNSAFE_ROOT')
    os.chmod(parent, 0o750)
    final = parent / source
    meta['PackageRoot'] = str(final.resolve())
    if final.exists():
        previous = read_receipt(final)
        if previous['package']['ZipSha256'] != meta['ZipSha256']:
            raise ValueError('PACKAGE_CACHE_SOURCE_CONFLICT')
        return previous
    if digest(staging / 'manifest.json') != meta['ManifestSha256']:
        raise ValueError('PACKAGE_CACHE_MANIFEST_CHANGED')
    # /exports is setgid www-data in the prepared runtime. Keep group read access
    # for Moodle without granting access to other host users.
    os.chmod(staging, 0o750)
    for directory, folders, names in os.walk(staging):
        for name in folders:
            os.chmod(Path(directory) / name, 0o750)
        for name in names:
            os.chmod(Path(directory) / name, 0o640)
    receipt = {'schema_version': '1.0', 'package': meta,
               'imported_at_utc': datetime.now(timezone.utc).isoformat(),
               'files': snapshot(staging)}
    with (staging / RECEIPT).open('x', encoding='utf-8') as stream:
        json.dump(receipt, stream, separators=(',', ':'))
        stream.flush()
        os.fsync(stream.fileno())
    os.rename(staging, final)
    descriptor = os.open(parent, os.O_RDONLY)
    try:
        os.fsync(descriptor)
    finally:
        os.close(descriptor)
    return receipt


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('action', choices=['scan', 'list', 'commit', 'remove'])
    parser.add_argument('runtime', type=Path)
    parser.add_argument('staging', type=Path, nargs='?')
    parser.add_argument('metadata', type=Path, nargs='?')
    args = parser.parse_args()
    runtime = args.runtime.resolve()
    if args.action == 'remove':
        import shutil
        name = str(args.staging)
        matches = [r for r in scan(runtime) if Path(r['package']['ZipPath']).name == name]
        if len(matches) != 1:
            raise ValueError('PACKAGE_CACHE_NOT_FOUND')
        target = runtime / 'exports/packages' / matches[0]['package']['SourceId']
        if target.resolve().parent != (runtime / 'exports/packages').resolve():
            raise ValueError('PACKAGE_CACHE_UNSAFE_ROOT')
        shutil.rmtree(target)
        result = {'removed': name}
    elif args.action == 'commit':
        result = commit(runtime, args.staging, args.metadata)
    else:
        receipts = scan(runtime)
        if args.action == 'scan':
            result = [r['package'] for r in receipts]
        else:
            result = [{'name': Path(r['package']['ZipPath']).name,
                       'size': r['package']['ZipBytes'],
                       'sidecar_sha256': r['package']['ZipSha256'],
                       'source_id': r['package']['SourceId'],
                       'materialization': 'IMPORTED',
                       'imported_at_utc': r['imported_at_utc']}
                      for r in receipts]
    print(json.dumps(result, separators=(',', ':')))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(str(error), file=sys.stderr)
        sys.exit(2)
