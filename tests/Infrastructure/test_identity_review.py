"""Decision safeguards using synthetic accounts only, no AWS access."""
import csv
import importlib.util
import json
import os
from pathlib import Path
import sys
import tempfile
import types
import unittest

if sys.platform == 'win32':
    sys.modules.setdefault('fcntl', types.SimpleNamespace())
    os.geteuid = lambda: 1000
ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('identity_review', ROOT / 'remote-agent/identity-review.py')
review = importlib.util.module_from_spec(spec)
spec.loader.exec_module(review)


class IdentityDecisions(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        (self.root / 'config').mkdir()
        (self.root / 'exports/phase3').mkdir(parents=True)
        (self.root / 'reports').mkdir()
        self.write('config/identity-policy.json', {'schema_version': '1.1'})
        self.write('exports/phase3/summary.json', {'configured_sources': ['campus']})
        self.write('exports/phase3/identity-campus.json', {'users': [{'source_user_id': 7, 'email': 'person@localhost'}]})
        for name in ['config/identity_resolutions.csv', 'config/fuzzy_identity_resolutions.csv']:
            (self.root / name).write_text('header\n')
        self.csv('identity_conflicts.csv', [{'type': 'EMAIL_NORMALIZATION_INVALID', 'source_accounts': 'campus:7', 'resolution_status': 'unresolved', 'conflict_fingerprint': 'CFP-ABC'}])
        self.csv('source_user_map.csv', [{'source': 'campus', 'source_user_id': '7', 'canonical_id': 'CAN-123456789ABC'}])
        self.original = (self.root / 'exports/phase3/identity-campus.json').read_bytes()
        self.answer = {'snapshot': review.snapshot(self.root), 'mode': 'KEEP_ALL', 'allow_technical': True,
                       'operator': 'Test operator', 'decision_timestamp_utc': '2026-11-25T01:00:00Z',
                       'evidence_reference': 'test:review', 'justification': 'Keep all accounts without merging'}

    def tearDown(self):
        self.temp.cleanup()

    def write(self, name, data):
        (self.root / name).write_text(json.dumps(data), encoding='utf-8')

    def csv(self, name, rows):
        with open(self.root / 'exports/phase3' / name, 'w', newline='', encoding='utf-8') as handle:
            writer = csv.DictWriter(handle, fieldnames=rows[0].keys())
            writer.writeheader()
            writer.writerows(rows)

    def test_preserves_sources_and_records_explicit_approval_idempotently(self):
        receipt = review.submit(self.root, self.answer)
        self.assertEqual(receipt['merged'], 0)
        self.assertEqual(receipt['excluded'], 0)
        self.assertEqual(receipt['technical_pending'], 1)
        self.assertEqual(review.submit(self.root, self.answer), receipt)
        self.assertEqual((self.root / 'exports/phase3/identity-campus.json').read_bytes(), self.original)

    def test_changed_snapshot_or_missing_explicit_consent_does_not_write_policy(self):
        original = (self.root / 'config/identity-policy.json').read_bytes()
        for bad in [dict(self.answer, allow_technical=False), dict(self.answer, snapshot='0' * 64)]:
            with self.assertRaises(ValueError):
                review.submit(self.root, bad)
            self.assertEqual((self.root / 'config/identity-policy.json').read_bytes(), original)

    def test_bulk_never_resolves_real_identity_collisions_as_technical_mail(self):
        self.csv('identity_conflicts.csv', [{'type': 'DUPLICATE_STRONG_IDENTITY_SAME_SOURCE', 'source_accounts': 'campus:7|campus:8', 'resolution_status': 'unresolved', 'conflict_fingerprint': 'CFP-ABC'}])
        self.answer['snapshot'] = review.snapshot(self.root)
        self.assertFalse(review.page(self.root, 0, 'blocking')['can_keep_all'])
        with self.assertRaisesRegex(ValueError, 'individual_resolution'):
            review.submit(self.root, self.answer)

    def test_thousands_of_pending_accounts_remain_paginated(self):
        self.csv('identity_conflicts.csv', [{'type': 'MISSING_STRONG_IDENTITY', 'source_accounts': 'campus:7', 'resolution_status': 'pending_relink', 'conflict_fingerprint': f'CFP-{i}'} for i in range(10000)])
        page = review.page(self.root, 9990, 'pending')
        self.assertEqual((page['total'], page['blocking'], len(page['items'])), (10000, 0, 10))

    def test_missing_names_require_separate_explicit_approval_and_stay_audited(self):
        (self.root / 'exports/phase4').mkdir()
        self.write('reports/assistant-state.json', {'stage': '05-plan-usuarios', 'status': 'blocked'})
        self.write('exports/phase3/identity-campus.json', {'users': [{'source_user_id': 7, 'email': 'person@localhost', 'firstname': '', 'lastname': ''}]})
        self.csv('canonical_users.csv', [{'canonical_id': 'CAN-123456789ABC', 'firstname': '', 'lastname': ''}])
        with open(self.root / 'exports/phase4/target_user_plan.csv', 'w', newline='') as handle:
            fields = ['canonical_id', 'action', 'source_accounts', 'target_username', 'target_email']
            writer = csv.DictWriter(handle, fieldnames=fields)
            writer.writeheader()
            writer.writerow(dict(zip(fields, ['CAN-123456789ABC', 'conflict_incomplete_identity', 'campus:7', 'person', 'person@example.invalid'])))
        page = review.page(self.root, 0, 'blocking')
        self.assertEqual((page['profile_blocking'], page['missing_firstname'], page['missing_lastname']), (1, 1, 1))
        self.answer['snapshot'] = page['snapshot']
        with self.assertRaisesRegex(ValueError, 'profile_approval_required'):
            review.submit(self.root, self.answer)
        receipt = review.submit(self.root, dict(self.answer, allow_profile=True))
        self.assertEqual(receipt['profile_pending'], 1)
        decisions = review.load(self.root, 'config/identity-policy.json')['target_profile_decisions']
        self.assertEqual({row['field'] for row in decisions}, {'firstname', 'lastname'})
        self.assertEqual(len(decisions), 2)


if __name__ == '__main__':
    unittest.main()
