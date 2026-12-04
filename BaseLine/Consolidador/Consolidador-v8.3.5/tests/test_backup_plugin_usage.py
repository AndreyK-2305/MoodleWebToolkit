import hashlib
import importlib.util
import io
from pathlib import Path
import tarfile
import tempfile
import unittest
import zipfile

spec = importlib.util.spec_from_file_location('scan', Path(__file__).parents[1] / 'scripts/scan-backup-plugin-usage.py')
scan = importlib.util.module_from_spec(spec)
spec.loader.exec_module(scan)


class PluginUsageTests(unittest.TestCase):
    def fixture(self, archive_type='tar', question='<qtype>recordrtc</qtype>'):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        path = Path(temporary.name) / 'course.mbz'
        files = {
            'moodle_backup.xml': b'<moodle_backup><information><moodle_version>2024100700.01</moodle_version><details><detail><type>course</type><format>moodle2</format></detail></details></information></moodle_backup>',
            'questions.xml': ('<question_categories><question>' + question + '</question></question_categories>').encode(),
            'files.xml': b'<files><file id="1"><filesize>8</filesize><mimetype>video/mp4</mimetype></file></files>',
            'course/blocks/progress_7/block.xml': b'<block id="7"><blockname>progress</blockname></block>',
            'activities/quiz_1/quiz.xml': b'<quiz><preferredbehaviour>selfassess</preferredbehaviour><question_attempt><behaviour>deferredfeedback</behaviour></question_attempt></quiz>',
            'users.xml': b'<users><user><auth>oauth2</auth></user></users>',
            'files/00/0000000000000000000000000000000000000000': b'12345678',
        }
        if archive_type == 'tar':
            with tarfile.open(path, 'w:gz') as archive:
                for name, content in files.items():
                    info = tarfile.TarInfo(name)
                    info.size = len(content)
                    archive.addfile(info, io.BytesIO(content))
        else:
            with zipfile.ZipFile(path, 'w', zipfile.ZIP_DEFLATED) as archive:
                for name, content in files.items():
                    archive.writestr(name, content)
        entry = {'course_key': 'COURSE-SOURCE-0123456789AB', 'backup_bytes': path.stat().st_size,
                 'backup_sha256': hashlib.sha256(path.read_bytes()).hexdigest()}
        return path, entry

    def test_tar_proves_usage_and_counts_without_extracting(self):
        path, entry = self.fixture()
        before = path.read_bytes()
        result = scan.scan_archive(path, entry)
        self.assertTrue(result['usage_complete'])
        self.assertEqual(result['question_types'], {'recordrtc': 1})
        self.assertEqual(result['question_behaviours'], {'selfassess': 1, 'deferredfeedback': 1})
        self.assertEqual(result['blocks'], {'progress': 1})
        self.assertEqual(result['authentication'], {'oauth2': 1})
        self.assertEqual(result['mime_reference_bytes'], {'video/mp4': 8})
        self.assertEqual(path.read_bytes(), before)
        self.assertEqual(len(list(path.parent.iterdir())), 1)

    def test_zip_uses_same_verified_contract(self):
        path, entry = self.fixture('zip')
        self.assertTrue(scan.scan_archive(path, entry)['usage_complete'])

    def test_missing_question_type_does_not_prove_absence(self):
        path, entry = self.fixture(question='<name>not a type</name>')
        result = scan.scan_archive(path, entry)
        self.assertFalse(result['usage_complete'])
        self.assertFalse(result['question_fields_complete'])

    def test_wrong_sealed_hash_rejected(self):
        path, entry = self.fixture()
        entry['backup_sha256'] = '0' * 64
        with self.assertRaisesRegex(ValueError, 'SHA-256'):
            scan.scan_archive(path, entry)


if __name__ == '__main__':
    unittest.main()
