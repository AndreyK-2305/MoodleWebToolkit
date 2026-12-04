import contextlib
import csv
import hashlib
import io
import json
import os
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch


class CourseRecoveryDecisionTest(unittest.TestCase):
    def test_requires_waiting_and_bound_evidence_and_preserves_other_decisions(self):
        source = Path(__file__).resolve().parents[2] / 'resources/remote/course-recovery-decision.py'
        key = 'COURSE-SISTEMAS-123456789ABC'
        sha = 'a' * 64
        fields = 'course_key,type,relation,identifier,decision,operator,evidence,reason\n'
        existing = 'COURSE-OTHER-123456789ABC,structural_mismatch,forum_posts,,accept_warning,admin,,existing\n'
        with tempfile.TemporaryDirectory() as temp:
            base = Path(temp).resolve()
            root = base / 'synthetic'
            phase = root / 'exports/phase6'
            config = root / 'config'
            for path in [phase / 'course-degradation-plans', phase / 'course-worker-states', config, root / 'reports']:
                path.mkdir(parents=True)
            original = config / 'phase6-degradation-resolutions.csv'
            mirror = phase / 'degradation-resolutions.csv'
            for path in [original, mirror]:
                path.write_text(fields + existing)
            manifest = phase / 'batch_manifest.json'
            manifest.write_text('{}')
            manifest_sha = hashlib.sha256(manifest.read_bytes()).hexdigest()
            plan = {'course_key': key, 'source_backup_sha256': sha, 'batch_manifest_sha256': manifest_sha,
                    'items': [{'type': 'course_badges', 'blocking': True, 'source_backup_sha256': sha,
                               'definition_xml_bytes': 300000000},
                              {'type': 'incomplete_quiz_attempts', 'blocking': True, 'source_backup_sha256': sha,
                               'attempt_count': 1, 'attempts_sha256': 'c' * 64},
                              {'type': 'missing_source_module', 'blocking': True, 'module_type': 'scorm',
                               'source_instance': 0, 'transported_activities': 0, 'transported_files': 0,
                               'source_module_id': 42}]}
            (phase / 'course-degradation-plans' / f'plan-{key.lower()}.json').write_text(json.dumps(plan))
            (phase / 'course-worker-states' / f'state-{key.lower()}.json').write_text(
                json.dumps({'course_key': key, 'status': 'WAITING_MANUAL'}))
            state = root / 'reports/assistant-state.json'
            script = compile(source.read_text(encoding='utf-8').replace("Path('/srv/mwt-destinations')", f'Path({str(base)!r})'),
                             str(source), 'exec')

            def execute(**request):
                output = io.StringIO()
                with contextlib.ExitStack() as stack:
                    stack.enter_context(contextlib.redirect_stdout(output))
                    if os.name == 'nt':
                        # The fixture exercises evidence and writes. Linux supplies the real filesystem lock.
                        from types import SimpleNamespace
                        stack.enter_context(patch.dict(sys.modules, {'fcntl': SimpleNamespace(LOCK_EX=2, flock=lambda *_: None)}))
                        for name, value in {'O_NOFOLLOW': 0, 'chown': lambda *_: None}.items():
                            stack.enter_context(patch.object(os, name, value, create=True))
                    exec(script, {'request': {'profile': 'synthetic', **request}})
                return json.loads(output.getvalue())

            self.assertEqual(execute(action='list', keys=[key])[0]['course_key'], key)
            selection = {'action': 'choose', 'course_key': key, 'source_backup_sha256': sha,
                         'actor_id': 3, 'decision': 'omit_badges'}
            state.write_text(json.dumps({'status': 'running'}))
            with self.assertRaisesRegex(RuntimeError, 'execution_not_waiting'):
                execute(**selection)
            state.write_text(json.dumps({'status': 'waiting_manual'}))
            with self.assertRaisesRegex(RuntimeError, 'review_evidence_changed'):
                execute(**{**selection, 'source_backup_sha256': 'b' * 64})
            self.assertEqual(mirror.read_text(), fields + existing)
            for decision in ('omit_badges', 'preserve_badges'):
                self.assertEqual(execute(**{**selection, 'decision': decision})['decision'], decision)
            quiz = {**selection, 'decision': 'omit_incomplete_quiz_attempts'}
            with self.assertRaisesRegex(RuntimeError, 'review_evidence_changed'):
                execute(**{**quiz, 'attempts_sha256': 'd' * 64})
            self.assertEqual(execute(**{**quiz, 'attempts_sha256': 'c' * 64})['type'], 'incomplete_quiz_attempts')
            scorm = {**selection, 'decision': 'omit_empty_scorm'}
            with self.assertRaisesRegex(RuntimeError, 'review_evidence_changed'):
                execute(**{**scorm, 'source_module_id': 43})
            self.assertEqual(execute(**{**scorm, 'source_module_id': 42})['source_module_id'], 42)
            self.assertEqual(original.read_bytes(), mirror.read_bytes())
            records = list(csv.DictReader(io.StringIO(original.read_text())))
            self.assertEqual(len(records), 4)
            self.assertEqual(records[0]['decision'], 'accept_warning')
            self.assertEqual(records[1]['decision'], 'preserve_badges')
            self.assertEqual(records[2]['decision'], 'omit_incomplete_quiz_attempts')
            self.assertEqual(records[3]['identifier'], '42')


if __name__ == '__main__':
    unittest.main()
