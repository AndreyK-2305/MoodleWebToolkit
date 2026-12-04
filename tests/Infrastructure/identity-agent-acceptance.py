"""Run the installed agent against 911 synthetic review rows in an isolated profile."""
import base64
import csv
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile

agent, benchmark = Path(sys.argv[1]), Path(sys.argv[2])
assert agent.is_file() and benchmark.is_dir() and not benchmark.is_symlink()
with tempfile.TemporaryDirectory(prefix='identity-review-acceptance-', dir=benchmark) as temporary:
    root = Path(temporary)
    profiles = root / 'profiles'
    profiles.mkdir()
    runtime = root / 'runtime'
    (runtime / 'reports').mkdir(parents=True)
    (runtime / 'exports/phase3').mkdir(parents=True)
    (runtime / 'exports/phase3/identity-fake.json').write_text(json.dumps({'metadata': {'source': 'fake'}, 'users': []}))
    profile = profiles / 'acceptance.conf'
    profile.write_text('RUNTIME_DIR=' + str(runtime) + '\nPUBLIC_URL=https://synthetic.invalid\nTOOL_TREE=' + 'a' * 64 + '\nRUN_AS=ubuntu\n')
    profile.chmod(0o600)
    review = runtime / 'exports/identity_candidate_review.csv'
    headers = ['candidate_group', 'canonical_members_a', 'canonical_members_b', 'resolution', 'justification',
               'canonical_target', 'canonical_email', 'canonical_username', 'oauth_policy', 'operator',
               'decision_timestamp_utc', 'evidence_reference']
    with review.open('w', newline='', encoding='utf-8') as handle:
        writer = csv.DictWriter(handle, fieldnames=headers)
        writer.writeheader()
        writer.writerows({'candidate_group': 'CAND-' + f'{i:016X}', 'canonical_members_a': 'fake:1', 'canonical_members_b': 'fake:2'} for i in range(911))
    env = dict(os.environ, MWT_AGENT_DESTINATIONS_DIR=str(profiles))

    def call(command, args, success=True):
        result = subprocess.run(['bash', str(agent), command, 'acceptance', *args], env=env, capture_output=True, text=True)
        lines = result.stdout.strip().splitlines()
        assert len(lines) == 1, result.stderr
        doc = json.loads(lines[0])
        assert doc['ok'] is success, doc
        return doc

    page = call('identity-candidates', ['900'])['data']
    assert page['total'] == 911 and page['offset'] == 900 and len(page['candidates']) == 11
    answer = {'mode': 'IGNORE_ALL', 'review_sha256': page['review_sha256'], 'operator': 'Synthetic operator',
              'decision_timestamp_utc': '2026-11-25T06:00:00Z', 'evidence_reference': 'synthetic:acceptance',
              'justification': 'Keep all accounts; do not merge or exclude.'}

    def chunks(data):
        payload = base64.urlsafe_b64encode(json.dumps(data).encode()).decode().rstrip('=')
        return [payload[i:i + 150] for i in range(0, len(payload), 150)]

    original = review.read_bytes()
    call('identity-review-submit', chunks(dict(answer, review_sha256='0' * 64)), success=False)
    assert review.read_bytes() == original
    response = call('identity-review-submit', chunks(answer))
    assert response['data']['decided'] == 911
    approved = review.read_bytes()
    assert call('identity-review-submit', chunks(answer))['data']['decided'] == 911
    assert review.read_bytes() == approved
    rows = list(csv.DictReader(review.open(encoding='utf-8')))
    assert len(rows) == 911 and all(row['resolution'] == 'IGNORE' for row in rows)
    assert all(row['canonical_target'] == row['canonical_email'] == row['canonical_username'] == row['oauth_policy'] == '' for row in rows)
    evidence = {'status': 'PASSED', 'agent_version': response['agent_version'], 'synthetic_groups': 911,
                'page_900_count': 11, 'stale_submission_rejected_without_changes': True,
                'identical_retry_preserved_bytes': True, 'all_decisions': 'IGNORE',
                'academic_data_used': False, 'review_sha256': hashlib.sha256(approved).hexdigest()}
    (benchmark / 'identity-agent-acceptance.json').write_text(json.dumps(evidence, indent=2) + '\n')
    print(json.dumps(evidence))
