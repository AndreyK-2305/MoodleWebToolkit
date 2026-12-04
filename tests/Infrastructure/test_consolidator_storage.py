"""Regression tests for the production storage contracts, using tiny synthetic data."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
import zipfile

sys.dont_write_bytecode = True

RELEASE = Path(__file__).resolve().parents[2] / 'BaseLine/Consolidador/Consolidador-v8.3.0'


def module(name, file):
    spec = importlib.util.spec_from_file_location(name, RELEASE / 'scripts' / file)
    obj = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(obj)
    return obj


cache = module('package_cache', 'package-cache.py')
stream = module('stream_zip', 'stream-zip.py')


class StorageContracts(unittest.TestCase):
    def test_zip64_stream_keeps_format_hash_and_bytes_without_intermediate(self):
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            package = root / 'backup.zip.partial'
            entry = stream.add_stream(package, 'moodledata.tar.gz', [sys.executable, '-c', "import sys;sys.stdout.buffer.write(b'x'*12000000)"])
            self.assertEqual(entry['bytes'], 12000000)
            self.assertEqual(entry['sha256'], hashlib.sha256(b'x' * 12000000).hexdigest())
            self.assertFalse((root / 'moodledata.tar.gz').exists())
            (root / 'manifest.json').write_text(json.dumps({'files': [entry]}))
            finished = subprocess.run([sys.executable, str(RELEASE / 'scripts/stream-zip.py'),
                'finish', str(package), '--files-json', json.dumps([str(root / 'manifest.json')])], capture_output=True, text=True)
            self.assertEqual(finished.returncode, 0, finished.stderr)
            with zipfile.ZipFile(package) as archive:
                self.assertEqual(archive.testzip(), None)
                self.assertEqual(len(archive.read('moodledata.tar.gz')), 12000000)

    def test_failed_producer_does_not_become_a_successful_backup(self):
        with tempfile.TemporaryDirectory() as work:
            with self.assertRaisesRegex(RuntimeError, 'BACKUP_STREAM_FAILED exit=7'):
                stream.add_stream(Path(work) / 'backup.partial', 'database.sql.gz', [sys.executable, '-c', "import sys;sys.stdout.write('partial');sys.exit(7)"])

    def test_import_receipt_detects_changed_or_missing_files(self):
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            stage = root / 'stage'
            stage.mkdir()
            (stage / 'manifest.json').write_text('{}')
            (stage / 'course.mbz').write_bytes(b'valid backup')
            metadata = root / 'package.json'
            metadata.write_text(json.dumps({'SourceId': 'source', 'ZipSha256': 'a' * 64,
                'ManifestSha256': cache.digest(stage / 'manifest.json'), 'ZipPath': 'source.zip', 'ZipBytes': 100}))
            cache.commit(root, stage, metadata)
            self.assertEqual(len(cache.scan(root)), 1)
            backup = root / 'exports/packages/source/course.mbz'
            backup.write_bytes(b'changed')
            with self.assertRaisesRegex(ValueError, 'PACKAGE_CACHE_FILES_CHANGED'):
                cache.scan(root)

    @unittest.skipUnless(shutil.which('pwsh'), 'PowerShell integration requires the production assistant image')
    def test_stage_releases_zip_only_after_verified_atomic_import(self):
        with tempfile.TemporaryDirectory() as work:
            root = Path(work) / 'runtime'
            shutil.copytree(RELEASE, root)
            (root / 'copias').mkdir(exist_ok=True)
            source = 'source'
            sha = lambda raw: hashlib.sha256(raw).hexdigest()
            encode = lambda obj: json.dumps(obj).encode()
            files = {
                'identidades.json': encode({'metadata': {'source': source, 'scope': 'all', 'schema_version': '1.2'}}),
                'inventario-origen.json': encode({'source_id': source, 'source_name': 'Synthetic', 'source_wwwroot': 'https://source.test', 'source_moodle_version': '2024100700', 'source_moodle_release': '4.5', 'write_performed': False, 'config_sha256': '', 'counts': {'courses': 1}}),
                'plugins.json': encode({'source_id': source, 'write_performed': False}),
                'cursos/course.mbz': b'synthetic bytes',
                'inventarios/course.json': encode({'inventory': {'counts': {'activities': 1, 'enrolments': 2, 'assignment_submissions': 0, 'forum_posts': 0, 'quiz_attempts': 0, 'module_files': 0}}}),
                'checkpoints/course.json': b'{}',
            }
            manifest = {'schema_version': '1.0', 'package_type': 'moodle-consolidation-source', 'package_status': 'sealed',
                'collector_version': '7.4.2-linux', 'hash_strategy': 'single-pass-v1', 'source_id': source,
                'source_name': 'Synthetic', 'source_wwwroot': 'https://source.test', 'source_moodle_version': '2024100700',
                'source_moodle_release': '4.5', 'identity_scope': 'all', 'identity_schema_version': '1.2', 'courses_expected': 1,
                'source_write_performed': False, 'destination_write_performed': False,
                'identity_file': 'identidades.json', 'source_inventory_file': 'inventario-origen.json', 'plugins_file': 'plugins.json',
                'identity_sha256': sha(files['identidades.json']), 'source_inventory_sha256': sha(files['inventario-origen.json']),
                'plugins_sha256': sha(files['plugins.json']),
                'entries': [{'course_key': 'COURSE-SOURCE-ABCDEF123456', 'source_course_id': 2,
                    'backup_file': 'cursos/course.mbz', 'backup_sha256': sha(files['cursos/course.mbz']),
                    'inventory_file': 'inventarios/course.json', 'inventory_sha256': sha(files['inventarios/course.json']),
                    'checkpoint_file': 'checkpoints/course.json', 'checkpoint_sha256': sha(files['checkpoints/course.json'])}]}
            files['manifest.json'] = encode(manifest)
            files['checksums.sha256'] = ''.join(sha(raw) + '  ' + name + '\n' for name, raw in files.items()).encode()
            package = root / 'copias/source.zip'
            with zipfile.ZipFile(package, 'w', zipfile.ZIP_STORED) as archive:
                for name, raw in files.items():
                    archive.writestr(name, raw)
            fullsha = sha(package.read_bytes())
            Path(str(package) + '.sha256').write_text(fullsha + '  source.zip\n')
            result = subprocess.run(['pwsh', '-NoLogo', '-NoProfile', '-File', str(root / 'scripts/import-source-packages.ps1'), '-StageZip', 'source.zip', '-StageSha', fullsha], capture_output=True, text=True)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertFalse(package.exists())
            self.assertEqual(len(cache.scan(root)), 1)
            self.assertEqual((root / 'exports/packages/source/cursos/course.mbz').read_bytes(), b'synthetic bytes')
            assistant = json.loads((root / 'config/assistant.json').read_text())
            assistant['package_policy']['minimum_sources'] = 1
            (root / 'config/assistant.json').write_text(json.dumps(assistant))
            imported = subprocess.run(['pwsh', '-NoLogo', '-NoProfile', '-File', str(root / 'scripts/import-source-packages.ps1')],
                capture_output=True, text=True, env={**os.environ, 'MOODLE_PUBLIC_URL': 'https://target.test'})
            self.assertEqual(imported.returncode, 0, imported.stdout + imported.stderr)
            self.assertEqual(len(cache.scan(root)), 1)
            self.assertTrue((root / 'exports/phase1/package_index.json').exists())


if __name__ == '__main__':
    unittest.main()
