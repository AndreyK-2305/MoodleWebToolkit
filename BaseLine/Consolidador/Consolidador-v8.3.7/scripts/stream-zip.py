"""ZIP64 writer: consume command output directly, without a second local archive."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import zipfile

BLOCK = 4 * 1024 * 1024


def add_stream(package, name, command):
    if Path(name).name != name or name.startswith('.'):
        raise ValueError('UNSAFE_ZIP_ENTRY')
    digest = hashlib.sha256()
    size = 0
    with tempfile.TemporaryFile() as errors:
        process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=errors)
        try:
            with zipfile.ZipFile(package, 'a', compression=zipfile.ZIP_STORED, allowZip64=True) as archive:
                if name in archive.namelist():
                    raise ValueError('DUPLICATE_ZIP_ENTRY')
                with archive.open(name, 'w', force_zip64=True) as output:
                    while True:
                        block = process.stdout.read(BLOCK)
                        if not block:
                            break
                        output.write(block)
                        digest.update(block)
                        size += len(block)
                process.stdout.close()
                code = process.wait()
                if code != 0:
                    errors.seek(0, os.SEEK_END)
                    errors.seek(max(0, errors.tell() - 4000))
                    raise RuntimeError('BACKUP_STREAM_FAILED exit=' + str(code) + ' ' + errors.read().decode(errors='replace'))
        finally:
            if process.poll() is None:
                process.terminate()
                process.wait()
            if process.stdout:
                process.stdout.close()
    return {'file': name, 'bytes': size, 'sha256': digest.hexdigest()}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('action', choices=['add-command', 'finish'])
    parser.add_argument('package', type=Path)
    parser.add_argument('--name')
    parser.add_argument('--command-json')
    parser.add_argument('--files-json')
    parser.add_argument('--verification', choices=['basic', 'exhaustive'], default='exhaustive')
    args = parser.parse_args()
    if args.action == 'add-command':
        result = add_stream(args.package, args.name, json.loads(args.command_json))
        records = args.package.parent / '.stream-records'
        records.mkdir(exist_ok=True)
        target = records / (args.name + '.json')
        temporary = target.with_suffix('.partial')
        temporary.write_text(json.dumps(result))
        os.replace(temporary, target)
        print(json.dumps(result))
    else:
        with zipfile.ZipFile(args.package, 'a', compression=zipfile.ZIP_STORED, allowZip64=True) as archive:
            for file in json.loads(args.files_json):
                path = Path(file)
                if path.name in archive.namelist():
                    raise ValueError('DUPLICATE_ZIP_ENTRY')
                archive.write(path, path.name)
        # Verify the sealed inner contract, including the bytes produced by commands.
        with zipfile.ZipFile(args.package) as archive:
            manifest = json.loads(archive.read('manifest.json'))
            for entry in manifest['files']:
                if archive.getinfo(entry['file']).file_size != entry['bytes']:
                    raise ValueError('BACKUP_ENTRY_SIZE_MISMATCH ' + entry['file'])
                if args.verification == 'basic':
                    continue
                digest = hashlib.sha256()
                size = 0
                with archive.open(entry['file']) as source:
                    for block in iter(lambda: source.read(BLOCK), b''):
                        digest.update(block)
                        size += len(block)
                if size != entry['bytes'] or digest.hexdigest() != entry['sha256']:
                    raise ValueError('BACKUP_ENTRY_HASH_MISMATCH ' + entry['file'])
        with args.package.open('rb') as stream:
            os.fsync(stream.fileno())
        print('BACKUP_STREAM_VERIFIED mode=' + args.verification)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(str(error), file=sys.stderr)
        sys.exit(1)
