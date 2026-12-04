import hashlib
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('missing_files', ROOT/'remote-agent/missing-files.py')
reader = importlib.util.module_from_spec(spec)
spec.loader.exec_module(reader)


class MissingFiles(unittest.TestCase):
    def test_large_batch_message_preserves_bounded_closed_workflow_state(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory);(root/'reports').mkdir()
            original={'stage':'13-aplicar-lote','status':'waiting_manual','message':'x'*31000,
                      'destination_write_recorded':True,'private_records':['not transmitted'],
                      'review_paths':['exports/phase6/report.json','../secret']}
            path=root/'reports/assistant-state.json';path.write_text(json.dumps(original))
            before=path.read_bytes();result=reader.state_document(root)
            self.assertEqual('13-aplicar-lote',result['stage'])
            self.assertEqual('waiting_manual',result['status'])
            self.assertEqual(500,len(result['message']))
            self.assertNotIn('private_records',result)
            self.assertEqual(['exports/phase6/report.json'],result['review_paths'])
            self.assertEqual(before,path.read_bytes())

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.phase = self.root/'exports/phase6'
        (self.phase/'course-degradation-plans').mkdir(parents=True)
        (self.phase/'apply-checkpoints').mkdir()
        self.key = 'COURSE-PREGRADO-AAAAAAAAAAAA'
        self.path = self.phase/'course-degradation-plans/plan-course-pregrado-aaaaaaaaaaaa.json'
        self.plan = {'course_key': self.key, 'source': 'pregrado', 'source_course_id': 104,
                     'source_backup_sha256': 'b'*64, 'items': [{'type':'missing_payload','file_id':17,
                     'filename':'comienza aquí.svg','component':'mod_label','filearea':'intro','contenthash':'c'*40,
                     'blocking':False,'action':'omit_missing_with_warning'}]}
        self.path.write_text(json.dumps(self.plan), encoding='utf-8')

    def tearDown(self):
        self.tmp.cleanup()

    def test_pending_is_distinct_from_a_sealed_applied_omission(self):
        summary, rows = reader.collect(self.root)
        self.assertEqual(1, summary['pending_references'])
        self.assertEqual('PENDING', rows[0]['state'])
        cp = {'course_key': self.key, 'checkpoint_status':'applied','source_backup_sha256':'b'*64,
              'degradation_plan_sha256':hashlib.sha256(self.path.read_bytes()).hexdigest()}
        (self.phase/'apply-checkpoints/checkpoint-course-pregrado-aaaaaaaaaaaa.json').write_text(json.dumps(cp))
        summary, rows = reader.collect(self.root)
        self.assertEqual(1, summary['omitted_references'])
        self.assertEqual('OMITTED', rows[0]['state'])
        self.assertEqual('comienza aquí.svg', rows[0]['filename'])
        self.path.write_text(json.dumps({**self.plan,'changed':True}))
        self.assertEqual(1, reader.collect(self.root)[0]['pending_references'])

    def test_malformed_evidence_is_reported_without_fabricating_success(self):
        self.path.write_text('{partial')
        summary, rows = reader.collect(self.root)
        self.assertEqual([], rows)
        self.assertEqual(1, summary['incomplete_documents'])

    def test_does_not_return_personal_records_or_unrelated_document_fields(self):
        self.plan['users'] = [{'email':'private@example.invalid'}]
        self.path.write_text(json.dumps(self.plan))
        summary, rows = reader.collect(self.root)
        self.assertNotIn('private', json.dumps([summary, rows]))
        self.assertEqual(1, summary['affected_courses'])

    def test_unexpected_json_shapes_do_not_break_the_execution_report(self):
        for document in [[], {'course_key': self.key, 'items': {}},
                         {'course_key': self.key, 'items': [None]}]:
            self.path.write_text(json.dumps(document))
            summary, rows = reader.collect(self.root)
            self.assertEqual([], rows)
            self.assertEqual(1, summary['incomplete_documents'])

    def test_group_creation_needs_a_matching_checkpoint_and_recovery_receipt(self):
        self.plan['items'] = [{'type':'missing_source_group','group_id':44,'provisional_name':'Grupo pendiente SIS-308-44',
                               'submission_rows':3,'members_created':0}]
        self.path.write_text(json.dumps(self.plan))
        self.assertEqual(1, reader.collect_groups(self.root)[0]['pending_groups'])

        cp = {'course_key':self.key,'checkpoint_status':'applied','source_backup_sha256':'b'*64,
              'degradation_plan_sha256':hashlib.sha256(self.path.read_bytes()).hexdigest()}
        cppath = self.phase/'apply-checkpoints/checkpoint-course-pregrado-aaaaaaaaaaaa.json'
        cppath.write_text(json.dumps(cp))
        proofdir = self.phase/'group-recovery-verifications'
        proofdir.mkdir()
        proofpath = proofdir/'verification-course-pregrado-aaaaaaaaaaaa.json'
        proof = {'course_key':self.key,'source_backup_sha256':'b'*64,'degradation_plan_sha256':cp['degradation_plan_sha256'],
                 'verification':{'groups':[{'source_group_id':44,'target_group_id':90,'members_created':0,'manual_review_required':True}]}}
        proofpath.write_text(json.dumps(proof))
        self.assertEqual(1, reader.collect_groups(self.root)[0]['pending_groups'])
        cp['provisional_group_verification_sha256'] = hashlib.sha256(proofpath.read_bytes()).hexdigest()
        cppath.write_text(json.dumps(cp))
        summary, rows = reader.collect_groups(self.root)
        self.assertEqual(1, summary['created_groups'])
        self.assertEqual(3, summary['affected_submission_rows'])
        self.assertEqual(90, rows[0]['target_group_id'])
        proof['verification']['groups'][0]['members_created'] = 1
        proofpath.write_text(json.dumps(proof))
        self.assertEqual(1, reader.collect_groups(self.root)[0]['pending_groups'])

    def test_applied_group_repair_is_bound_to_the_unchanged_original_checkpoint(self):
        cp = {'course_key':self.key,'checkpoint_status':'applied','source_backup_sha256':'b'*64,
              'degradation_plan_sha256':'d'*64}
        cppath = self.phase/('apply-checkpoints/checkpoint-'+self.key.lower()+'.json')
        cppath.write_text(json.dumps(cp))
        directory = self.phase/'applied-group-repairs'
        directory.mkdir()
        receipt = {'course_key':self.key,'source':'pregrado','source_course_id':104,
            'original_checkpoint_sha256':hashlib.sha256(cppath.read_bytes()).hexdigest(),
            'source_backup_sha256':'b'*64,'degradation_plan_sha256':'d'*64,
            'verification':{'groups':[{'source_group_id':44,'target_group_id':90,'name':'Grupo pendiente PRE-104-44',
                'submission_rows':1,'members_created':0,'manual_review_required':True}]}}
        (directory/('repair-'+self.key.lower()+'.json')).write_text(json.dumps(receipt))
        summary, rows = reader.collect_groups(self.root)
        self.assertEqual(1,summary['created_groups'])
        self.assertEqual(90,rows[0]['target_group_id'])
        cppath.write_text(json.dumps({**cp,'changed':True}))
        summary, rows = reader.collect_groups(self.root)
        self.assertEqual([],rows)
        self.assertEqual(1,summary['incomplete_documents'])

    def test_empty_activity_omission_requires_approval_and_an_applied_checkpoint(self):
        self.plan['items'] = [{'type':'missing_source_module','module_type':'scorm','source_module_id':57668,
            'source_instance':0,'transported_activities':0,'transported_files':0,'blocking':True,'action':'block_before_restore'}]
        self.path.write_text(json.dumps(self.plan))
        self.assertFalse(reader.collect_modules(self.root)[1][0]['approved'])
        self.plan['items'][0].update(blocking=False,action='omit_missing_module_with_warning')
        self.path.write_text(json.dumps(self.plan))
        self.assertEqual('PENDING',reader.collect_modules(self.root)[1][0]['state'])
        cp = {'course_key':self.key,'checkpoint_status':'applied','source_backup_sha256':'b'*64,
              'degradation_plan_sha256':hashlib.sha256(self.path.read_bytes()).hexdigest()}
        (self.phase/('apply-checkpoints/checkpoint-'+self.key.lower()+'.json')).write_text(json.dumps(cp))
        self.assertEqual('OMITTED',reader.collect_modules(self.root)[1][0]['state'])

    def test_incidents_classify_hard_oom_without_returning_the_raw_worker_message(self):
        states = self.phase/'course-worker-states'
        states.mkdir()
        path = states/('state-'+self.key.lower()+'.json')
        path.write_text(json.dumps({'course_key':self.key,'status':'WAITING_MANUAL',
            'message':'Hard memory limit of 3221225472 bytes exhausted password=private user@example.invalid'}))
        summary, rows = reader.collect_incidents(self.root)
        self.assertEqual(1, summary['total_pending_courses'])
        self.assertEqual('PHP_MEMORY_EXHAUSTED', rows[0]['code'])
        self.assertIsNone(rows[0]['safe_to_retry'])
        self.assertNotIn('private',json.dumps(rows))
        self.assertNotIn('example',json.dumps(rows))
        path.write_text('{partial')
        self.assertEqual(1, reader.collect_incidents(self.root)[0]['incomplete_documents'])


if __name__ == '__main__':
    unittest.main()
