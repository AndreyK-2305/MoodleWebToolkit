"""Recovery guards on tiny synthetic metadata; no AWS or Moodle writes."""
import base64
import gzip
import importlib.util
import json
import os
from pathlib import Path
import sys
import tempfile
import types
import unittest
from unittest.mock import patch

if sys.platform == 'win32':
    sys.modules.setdefault('fcntl', types.SimpleNamespace())
ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('restore_runtime',ROOT/'remote-agent/restore-runtime.py')
runtime=importlib.util.module_from_spec(spec)
spec.loader.exec_module(runtime)


class RestoreRecovery(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.root=Path(self.temp.name)
        (self.root/'reports').mkdir()
        (self.root/'exports/phase5').mkdir(parents=True)
        self.write('reports/assistant-state.json',{'stage':'09-aplicar-piloto','status':'blocked'})
        self.plan={'config_sha256':'a'*64,'target_id':'target','target_category_id':4,'target_course_marker':'MIG-PILOT'}
        self.write('exports/phase5/plan_summary.json',self.plan)
        self.state={'config_sha256':'a'*64,'target_id':'target','plan_summary_sha256':runtime.sha((self.root/'exports/phase5/plan_summary.json').read_bytes()),'mode':'restore_new','target_course_id':None,'destination_write_performed':False,'before_course_ids':[9,2]}
        self.write('exports/phase5/apply_preflight.json',self.state)
        self.diagnostic={'config_sha256':'a'*64,'target_id':'target','course_id_created':2,'primary_error':'Class "backup_nested_element" not found','safe_to_retry':False,'temp_cleanup':'ok','course_cleanup':'failed: Class "backup_theme_degrade_module_element" not found'}
        self.write('exports/phase5/restore_diagnostic.json',self.diagnostic)

    def tearDown(self):
        self.temp.cleanup()

    def write(self,name,value):
        (self.root/name).write_text(json.dumps(value),encoding='utf-8')

    def test_empty_residual_is_bound_to_native_recovery_and_original_evidence_is_preserved(self):
        before=(self.root/'exports/phase5/apply_preflight.json').read_bytes()
        receipt=runtime.repair_pilot_state(self.root,lambda *_:{'safe':True,'exists':True})
        state=runtime.load(self.root,'exports/phase5/apply_preflight.json')
        self.assertEqual(state['before_course_ids'],[9])
        self.assertEqual((state['mode'],state['target_course_id']),('restore_in_progress',2))
        self.assertFalse(receipt['course_deleted_by_helper'])
        self.assertTrue(receipt['native_preflight_required'])
        original=self.root/'reports/restore-runtime-history'/receipt['diagnostic_sha256']/'apply_preflight.before.json'
        self.assertEqual(original.read_bytes(),before)
        repaired=(self.root/'exports/phase5/apply_preflight.json').read_bytes()
        self.assertTrue(runtime.repair_pilot_state(self.root,lambda *_:self.fail('retry must not probe again'))['already_prepared'])
        self.assertEqual((self.root/'exports/phase5/apply_preflight.json').read_bytes(),repaired)

    def test_nonempty_or_changed_course_requires_manual_review_without_state_changes(self):
        before=(self.root/'exports/phase5/apply_preflight.json').read_bytes()
        with self.assertRaisesRegex(ValueError,'manual_review'):
            runtime.repair_pilot_state(self.root,lambda *_:{'safe':False,'exists':True})
        self.assertEqual((self.root/'exports/phase5/apply_preflight.json').read_bytes(),before)
        self.assertFalse((self.root/'reports/restore-runtime-history').exists())

    def test_stale_plan_and_other_failures_do_not_authorize_recovery(self):
        self.state['plan_summary_sha256']='0'*64
        self.write('exports/phase5/apply_preflight.json',self.state)
        with self.assertRaisesRegex(ValueError,'evidence_mismatch'):
            runtime.repair_pilot_state(self.root,lambda *_:self.fail('must not probe stale plan'))
        self.diagnostic['primary_error']='No space left on device'
        self.write('exports/phase5/restore_diagnostic.json',self.diagnostic)
        self.assertIsNone(runtime.repair_pilot_state(self.root,lambda *_:self.fail('unrelated failure')))

    def test_existing_prepend_configuration_is_preserved(self):
        content=b'<?php // synthetic bootstrap'
        with patch.object(runtime,'BOOTSTRAP_BASE64',base64.b64encode(gzip.compress(content)).decode()),patch.object(runtime,'BOOTSTRAP_SHA256',runtime.sha(content)),patch.object(runtime.subprocess,'check_output',return_value='/custom/existing.php'):
            with self.assertRaisesRegex(ValueError,'existing_prepend_preserved'):
                runtime.install_bootstrap('synthetic-container')

    def test_other_engine_versions_and_stages_are_untouched(self):
        with patch.object(runtime.sys,'argv',['helper','/unrelated','0'*64]),patch.object(runtime.subprocess,'check_output',side_effect=AssertionError('must not access Docker')):
            runtime.main()
        self.write('reports/assistant-state.json',{'stage':'13-aplicar-lote','status':'blocked'})
        self.assertIsNone(runtime.repair_pilot_state(self.root,lambda *_:self.fail('not pilot recovery')))


if __name__=='__main__':
    unittest.main()
