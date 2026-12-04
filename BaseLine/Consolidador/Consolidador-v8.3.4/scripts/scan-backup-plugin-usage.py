"""Read immutable MBZs to prove question/behaviour/block requirements.

Only component names, numeric counts and archive hashes are retained. A missing
file, XML parse failure, incomplete course set or SHA mismatch cannot establish
absence of a plugin. Original archives are never modified or extracted to disk.
"""
import argparse
from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor, as_completed
import hashlib
import json
from pathlib import Path
import re
import tarfile
import time
import xml.etree.ElementTree as ET
import zipfile


class HashingReader:
    def __init__(self, raw):
        self.raw = raw
        self.digest = hashlib.sha256()

    def read(self, size=-1):
        data = self.raw.read(size)
        self.digest.update(data)
        return data

    def tell(self):
        return self.raw.tell()


def inspect_xml(stream, result, filename):
    is_files = filename == 'files.xml'
    stack = []
    for event, node in ET.iterparse(stream, events=('start', 'end')):
        if event == 'start':
            if not stack and filename == 'moodle_backup.xml':
                result['backup_header']['root'] = node.tag.rsplit('}', 1)[-1]
            stack.append(node)
            continue
        tag = node.tag.rsplit('}', 1)[-1]
        ancestors = [parent.tag.rsplit('}', 1)[-1] for parent in stack[:-1]]
        if filename == 'questions.xml' and tag == 'question':
            result['question_records'] += 1
        if tag == 'question_attempt':
            result['question_attempt_records'] += 1
        relevant = ((tag == 'qtype' and filename == 'questions.xml') or
                    (tag == 'behaviour' and 'question_attempt' in ancestors) or
                    (tag == 'preferredbehaviour' and filename.endswith('/quiz.xml')) or
                    (tag == 'blockname' and filename.endswith('/block.xml')) or
                    (tag == 'auth' and filename == 'users.xml'))
        if relevant:
            value = (node.text or '').strip()
            if value and value != '$@NULL@$':
                if not re.fullmatch(r'[a-z][a-z0-9_]*', value):
                    raise ValueError('Unrecognized component identifier in XML')
                field = {'qtype': 'question_types', 'behaviour': 'question_behaviours',
                         'preferredbehaviour': 'question_behaviours',
                         'blockname': 'blocks', 'auth': 'authentication'}[tag]
                result[field][value] += 1
                if tag == 'behaviour':
                    result['question_attempt_behaviour_records'] += 1
        if filename == 'moodle_backup.xml' and tag in ('backup_format', 'moodle_version'):
            result['backup_header'][tag] = (node.text or '').strip()
        if filename == 'moodle_backup.xml' and tag == 'format' and 'detail' in ancestors:
            result['backup_header']['backup_format'] = (node.text or '').strip()
        if is_files and tag == 'file':
            fields = {child.tag.rsplit('}', 1)[-1]: child.text or '' for child in node}
            size = fields.get('filesize', '0')
            if not re.fullmatch(r'\d+', size):
                raise ValueError('Invalid file size in XML')
            mime = fields.get('mimetype') or 'unknown'
            result['file_references'] += 1
            result['referenced_file_bytes'] += int(size)
            result['mime_counts'][mime] += 1
            result['mime_reference_bytes'][mime] += int(size)
        within_file = is_files and any(parent.tag.rsplit('}', 1)[-1] == 'file' for parent in stack[:-1])
        if not within_file:
            if len(stack) > 1:
                stack[-2].remove(node)
            node.clear()
        stack.pop()


def scan_archive(path, entry):
    started = time.monotonic()
    result = {field: Counter() for field in ['question_types', 'question_behaviours',
              'blocks', 'authentication', 'mime_counts', 'mime_reference_bytes']}
    result.update(course_key=entry['course_key'], source_backup_bytes=int(entry['backup_bytes']),
                  file_references=0, referenced_file_bytes=0, question_records=0,
                  question_attempt_records=0, question_attempt_behaviour_records=0,
                  backup_header={})
    seen = set()
    if path.is_symlink() or not path.is_file():
        raise ValueError('Archive is missing or is a symbolic link')
    if zipfile.is_zipfile(path):
        digest = hashlib.sha256()
        with path.open('rb') as raw:
            for chunk in iter(lambda: raw.read(4 * 1024 * 1024), b''):
                digest.update(chunk)
        with zipfile.ZipFile(path) as archive:
            for item in archive.infolist():
                if item.filename.lower().endswith('.xml'):
                    with archive.open(item) as stream:
                        inspect_xml(stream, result, item.filename)
                    seen.add(item.filename)
        actual = digest.hexdigest()
    else:
        with path.open('rb') as raw:
            reader = HashingReader(raw)
            with tarfile.open(fileobj=reader, mode='r|*') as archive:
                for item in archive:
                    if item.issym() or item.islnk():
                        raise ValueError('Archive contains a link')
                    if item.isfile() and item.name.lower().endswith('.xml'):
                        stream = archive.extractfile(item)
                        if stream is None:
                            raise ValueError('XML archive entry is unreadable')
                        with stream:
                            inspect_xml(stream, result, item.name)
                        seen.add(item.name)
            for chunk in iter(lambda: reader.read(4 * 1024 * 1024), b''):
                pass
            actual = reader.digest.hexdigest()
    if actual != entry['backup_sha256'] or path.stat().st_size != int(entry['backup_bytes']):
        raise ValueError('Archive size/SHA-256 differs from the sealed manifest')
    # These are the Moodle2 layout markers needed to establish absence. New or
    # incomplete layouts stay unresolved instead of being treated as empty.
    required = {'moodle_backup.xml', 'questions.xml', 'files.xml'}
    source_version = result['backup_header'].get('moodle_version', '')
    known_layout = (result['backup_header'].get('root') == 'moodle_backup' and
                    result['backup_header'].get('backup_format') == 'moodle2' and
                    re.fullmatch(r'\d+(?:\.\d+)?', source_version) is not None and
                    2015111600 <= float(source_version) < 2026100600)
    question_fields_complete = result['question_records'] == sum(result['question_types'].values())
    behaviour_fields_complete = result['question_attempt_records'] == result['question_attempt_behaviour_records']
    result.update(backup_sha256=actual, sha256_verified=True,
                  usage_complete=required.issubset(seen) and known_layout and question_fields_complete and behaviour_fields_complete,
                  known_layout=known_layout, question_fields_complete=question_fields_complete,
                  behaviour_fields_complete=behaviour_fields_complete,
                  missing_layout_markers=sorted(required - seen),
                  xml_files_checked=len(seen), scan_seconds=time.monotonic() - started)
    return result


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--package', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--workers', type=int, choices=(1, 2), default=2)
    args = parser.parse_args()
    started = time.monotonic()
    root = args.package.resolve(strict=True)
    manifest_path = root / 'manifest.json'
    manifest = json.loads(manifest_path.read_text(encoding='utf-8-sig'))
    entries = manifest['entries']
    if len(entries) != int(manifest['courses_expected']):
        raise ValueError('Manifest course set is incomplete')
    args.output.parent.mkdir(parents=True, exist_ok=True)
    course_log = args.output.with_suffix('.courses.jsonl')
    results = []
    errors = []
    with course_log.open('w', encoding='utf-8', buffering=1) as output, ThreadPoolExecutor(max_workers=args.workers) as pool:
        jobs = {}
        for entry in entries:
            path = (root / entry['backup_file']).resolve(strict=True)
            path.relative_to(root)
            jobs[pool.submit(scan_archive, path, entry)] = entry['course_key']
        for future in as_completed(jobs):
            key = jobs[future]
            try:
                result = future.result()
                results.append(result)
                output.write(json.dumps(result, separators=(',', ':')) + '\n')
                print(json.dumps({'course_key': key, 'checked': len(results), 'total': len(entries),
                                  'usage_complete': result['usage_complete'],
                                  'scan_seconds': result['scan_seconds']}), flush=True)
            except Exception as error:
                errors.append({'course_key': key, 'error': str(error)})
                print(json.dumps(errors[-1]), flush=True)
    totals = {field: Counter() for field in ['question_types', 'question_behaviours',
              'blocks', 'authentication', 'mime_counts', 'mime_reference_bytes']}
    for result in results:
        for field in totals:
            totals[field].update(result[field])
    complete = not errors and len(results) == len(entries) and all(row['usage_complete'] for row in results)
    summary = {'schema_version': '1.0', 'status': 'VERIFIED' if complete else 'INCOMPLETE',
               'source_id': manifest['source_id'], 'manifest_sha256': hashlib.sha256(manifest_path.read_bytes()).hexdigest(),
               'courses_expected': len(entries), 'courses_scanned': len(results),
               'courses_with_complete_usage': sum(row['usage_complete'] for row in results),
               'archive_bytes_verified': sum(row['source_backup_bytes'] for row in results),
               'all_archive_hashes_verified': not errors and len(results) == len(entries),
               'scope_complete': complete, 'totals': totals, 'errors': errors,
               'scan_wall_seconds': time.monotonic() - started, 'personal_records_exported': False}
    summary['course_evidence_sha256'] = hashlib.sha256(course_log.read_bytes()).hexdigest()
    temporary = args.output.with_suffix('.partial')
    temporary.write_text(json.dumps(summary, ensure_ascii=False, indent=2), encoding='utf-8')
    temporary.replace(args.output)
    print(json.dumps({'status': summary['status'], 'courses_scanned': len(results),
                      'scan_wall_seconds': summary['scan_wall_seconds']}), flush=True)


if __name__ == '__main__':
    main()
