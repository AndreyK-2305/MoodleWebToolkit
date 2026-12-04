import importlib.util
import json
from pathlib import Path
import shutil
import sys
import tempfile
import types
import unittest

if sys.platform == 'win32':
    sys.modules['fcntl'] = types.SimpleNamespace(flock=lambda *a: None, LOCK_EX=2, LOCK_NB=4)
ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('engine_upgrade', ROOT/'remote-agent/engine-upgrade.py')
engine = importlib.util.module_from_spec(spec)
spec.loader.exec_module(engine)


class EngineUpgrade(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.old, self.new, self.runtime = [self.root/name for name in ['old', 'new', 'runtime']]
        for p in [self.old, self.new]:
            (p/'scripts').mkdir(parents=True)
            (p/'scripts/rule.php').write_text('old' if p == self.old else 'new')
        (self.new/'UPGRADE.json').write_text(json.dumps({'schema_version': 1, 'compatible_from': ['a'*64], 'paused_stages': ['11-plan-lote']}))
        for p in [self.old, self.new]:
            rows = sorted(p.rglob('*'))
            (p/'FILES.sha256').write_text(''.join(engine.digest(f)+'  ./'+f.relative_to(p).as_posix()+'\n' for f in rows if f.is_file()))
        shutil.copytree(self.old, self.runtime)
        (self.runtime/'reports').mkdir()
        (self.runtime/'config').mkdir()
        (self.runtime/'exports/phase5').mkdir(parents=True)
        (self.runtime/'reports/assistant-state.json').write_text(json.dumps({'stage':'11-plan-lote','status':'blocked'}))
        (self.runtime/'config/decision.json').write_text('retain all')
        (self.runtime/'.env').write_text('private environment')
        (self.runtime/'exports/phase5/verification.json').write_text('verified pilot')
        self.profile = self.root/'campus.conf'
        self.profile.write_text('TOOL_TREE='+'a'*64+'\n', newline='\n')

    def tearDown(self):
        self.tmp.cleanup()

    def run_upgrade(self, hook=None):
        return engine.upgrade(self.runtime, self.old, self.new, self.profile, 'a'*64, 'b'*64, hook)

    def test_preserves_mutable_data_and_original_release_and_is_idempotent(self):
        result = self.run_upgrade()
        self.assertTrue(result['verified'])
        self.assertFalse(result['moodle_writes'])
        self.assertEqual('new', (self.runtime/'scripts/rule.php').read_text())
        self.assertEqual('old', (self.old/'scripts/rule.php').read_text())
        self.assertEqual('retain all', (self.runtime/'config/decision.json').read_text())
        self.assertEqual('verified pilot', (self.runtime/'exports/phase5/verification.json').read_text())
        self.assertEqual('private environment', (self.runtime/'.env').read_text())
        self.assertEqual(result, self.run_upgrade())

    def test_interruption_rolls_back_before_retry_then_completes(self):
        def fail(name):
            if name == 'scripts/rule.php':
                raise RuntimeError('simulated power loss')
        with self.assertRaises(RuntimeError):
            self.run_upgrade(fail)
        self.assertEqual('a'*64, engine.profile_tree(self.profile.read_bytes()))
        self.assertTrue((self.runtime/'reports/engine-upgrades'/('b'*64)/'journal.json').exists())
        self.assertTrue(self.run_upgrade()['verified'])
        engine.verify(self.runtime, engine.entries(self.new))

    def test_rejects_modified_engine_and_active_or_written_batch(self):
        (self.runtime/'scripts/rule.php').write_text('unexpected local edit')
        with self.assertRaisesRegex(ValueError, 'engine_modified'):
            self.run_upgrade()
        (self.runtime/'scripts/rule.php').write_text('old')
        (self.runtime/'reports/assistant-state.json').write_text(json.dumps({'stage':'13-aplicar-lote','status':'running'}))
        with self.assertRaisesRegex(ValueError, 'not_paused'):
            self.run_upgrade()
        (self.runtime/'reports/assistant-state.json').write_text(json.dumps({'stage':'11-plan-lote','status':'blocked'}))
        (self.runtime/'exports/phase6').mkdir()
        (self.runtime/'exports/phase6/batch_manifest.json').write_text('{}')
        with self.assertRaisesRegex(ValueError, 'already_written'):
            self.run_upgrade()

    def test_rejects_untracked_new_file_collision(self):
        (self.runtime/'UPGRADE.json').write_text('operator file')
        with self.assertRaisesRegex(ValueError, 'untracked_file_collision'):
            self.run_upgrade()
        self.assertEqual('old', (self.runtime/'scripts/rule.php').read_text())

    def test_batch_upgrade_requires_explicit_compatibility_and_idle_workers_and_preserves_checkpoints(self):
        contract = {'schema_version': 1, 'compatible_from': ['a'*64], 'paused_stages': ['13-aplicar-lote'],
                    'preserves_applied_phase6_contracts': True}
        (self.new/'UPGRADE.json').write_text(json.dumps(contract))
        files = [p for p in self.new.rglob('*') if p.is_file() and p.name != 'FILES.sha256']
        (self.new/'FILES.sha256').write_text(''.join(engine.digest(p)+'  ./'+p.relative_to(self.new).as_posix()+'\n' for p in sorted(files)))
        (self.runtime/'reports/assistant-state.json').write_text(json.dumps({'stage':'13-aplicar-lote','status':'running'}))
        with self.assertRaisesRegex(ValueError,'not_paused'):
            self.run_upgrade()
        (self.runtime/'reports/assistant-state.json').write_text(json.dumps({'stage':'13-aplicar-lote','status':'waiting_manual'}))
        (self.runtime/'exports/phase6/apply-checkpoints').mkdir(parents=True)
        checkpoint = self.runtime/'exports/phase6/apply-checkpoints/completed.json'
        checkpoint.write_text('sealed completed course')
        (self.runtime/'exports/phase6/batch_manifest.json').write_text('sealed original batch')
        workers = self.runtime/'reports/fase-6-workers-status.json'
        workers.write_text(json.dumps({'active':[{'worker':1}]}))
        with self.assertRaisesRegex(ValueError,'workers_still_active'):
            self.run_upgrade()
        workers.write_text(json.dumps({'active':[]}))
        self.assertTrue(self.run_upgrade()['verified'])
        self.assertEqual('sealed completed course',checkpoint.read_text())
        self.assertEqual('sealed original batch',(self.runtime/'exports/phase6/batch_manifest.json').read_text())

    def test_packaging_upgrade_preserves_completed_batch_closure_and_exception_policy(self):
        contract = {'schema_version': 1, 'compatible_from': ['a'*64], 'paused_stages': ['16-paquete-sitio'],
                    'preserves_applied_phase6_contracts': True, 'preserves_phase7_contracts': True}
        (self.new/'UPGRADE.json').write_text(json.dumps(contract))
        files = [p for p in self.new.rglob('*') if p.is_file() and p.name != 'FILES.sha256']
        (self.new/'FILES.sha256').write_text(''.join(engine.digest(p)+'  ./'+p.relative_to(self.new).as_posix()+'\n' for p in sorted(files)))
        (self.runtime/'reports/assistant-state.json').write_text(json.dumps({'stage':'16-paquete-sitio','status':'blocked'}))
        (self.runtime/'config.yaml').write_text('unchanged configuration')
        (self.runtime/'exports/phase6/apply-checkpoints').mkdir(parents=True)
        (self.runtime/'exports/phase6/batch_manifest.json').write_text('sealed batch')
        checkpoint=self.runtime/'exports/phase6/apply-checkpoints/complete.json';checkpoint.write_text('original real checkpoint')
        policy=self.runtime/'exports/phase6/benchmark-policy.json';policy.write_text('explicit measurement exception')
        (self.runtime/'exports/phase7').mkdir()
        closure=self.runtime/'exports/phase7/closure_summary.json'
        closure.write_text(json.dumps({'closure_status':'benchmark_measurement_closed','config_sha256':engine.digest(self.runtime/'config.yaml')}))
        workers=self.runtime/'reports/fase-6-workers-status.json';workers.write_text(json.dumps({'active':[],'pending':1,'total':10,'completed':9,'failed':0}))
        with self.assertRaisesRegex(ValueError,'closure_not_ready'):self.run_upgrade()
        workers.write_text(json.dumps({'active':[],'pending':0,'total':10,'completed':10,'failed':0}))
        before={str(p.relative_to(self.runtime)):p.read_bytes() for p in [checkpoint,policy,closure]}
        result=self.run_upgrade();self.assertTrue(result['verified'])
        for name,raw in before.items():
            self.assertEqual(raw,(self.runtime/name).read_bytes())
            self.assertIn(name,result['protected_sha256'])


if __name__ == '__main__':
    unittest.main()
