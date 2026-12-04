<?php
declare(strict_types=1);
define('MOODLE_INTERNAL', true);
class core_text {
    public static function strtolower(string $value): string { return mb_strtolower($value); }
}
require_once __DIR__ . '/../scripts/phase4-lib.php';
function demand(bool $ok, string $why): void { if (!$ok) { throw new RuntimeException($why); } }
$root = sys_get_temp_dir() . '/identity-web-' . bin2hex(random_bytes(8));
mkdir($root);
try {
    $user = ['source' => 'campus', 'source_user_id' => 7, 'username' => 'individual',
        'email' => 'individual@localhost', 'auth' => 'manual', 'firstname' => '', 'lastname' => '',
        'google_issuer' => '', 'google_sub' => '', 'google_sub_verified' => false,
        'oauth_identifier_kind' => 'unknown', 'oauth_linked_username' => '', 'oauth_links' => []];
    $payload = ['metadata' => ['source' => 'campus', 'schema_version' => '1.2', 'google_sub_policy' => 'verified_only'],
        'users' => [$user], 'roles' => [], 'enrolments' => [], 'role_catalog' => []];
    $input = $root . '/identity-campus.json';
    file_put_contents($input, json_encode($payload));
    $inputhash = hash_file('sha256', $input);
    $policy = json_decode(file_get_contents(__DIR__ . '/../config/identity-policy.json'), true);
    $policypath = $root . '/policy.json';
    file_put_contents($policypath, json_encode($policy));
    $run = function (string $memory = '2G') use ($root, $policypath): array {
        $command = [PHP_BINARY, '-d', 'memory_limit=' . $memory, __DIR__ . '/../scripts/reconcile-identities.php',
            '--input=' . $root, '--output=' . $root, '--sources=campus', '--targetid=destino', '--targetname=Destino',
            '--confighash=' . str_repeat('a', 64), '--resolutions=' . __DIR__ . '/../config/identity_resolutions.csv',
            '--fuzzyresolutions=' . __DIR__ . '/../config/fuzzy_identity_resolutions.csv', '--identitypolicy=' . $policypath];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) { fclose($pipe); }
        return [proc_close($process), $out];
    };
    [$code, $out] = $run();
    demand($code === 0, $out);
    $summary = json_decode(file_get_contents($root . '/summary.json'), true);
    demand($summary['identity_conflicts_unresolved'] === 1, 'Invalid mail must block before approval');
    $map = p4_read_csv($root . '/source_user_map.csv');
    $decision = ['canonical_id' => $map[0]['canonical_id'], 'source_account' => 'campus:7',
        'original_email_sha256' => hash('sha256', $user['email']), 'decision' => 'technical_pending',
        'approved_by' => 'Test operator', 'approved_at_utc' => '2026-11-25T01:00:00Z',
        'evidence_reference' => 'test:explicit-consent', 'justification' => 'Preserve without merging'];
    $policy['target_email_decisions'] = [$decision];
    foreach (['firstname', 'lastname'] as $field) {
        $policy['target_profile_decisions'][] = ['canonical_id' => $map[0]['canonical_id'], 'source_account' => 'campus:7',
            'field' => $field, 'original_value_sha256' => hash('sha256', ''), 'decision' => 'technical_pending',
            'approved_by' => 'Test operator', 'approved_at_utc' => '2026-11-25T01:00:00Z',
            'evidence_reference' => 'test:explicit-consent', 'justification' => 'Preserve with explicit technical display labels'];
    }
    file_put_contents($policypath, json_encode($policy));
    foreach (['2G', '4G'] as $limit) {
        [$code, $out] = $run($limit);
        demand($code === 0, $out);
        $phase3 = p4_load_phase3($root, str_repeat('a', 64), 'destino', false);
        $summary = $phase3['summary'];
        demand($summary['php_memory_limit'] === $limit, 'Effective PHP memory limit differs');
        demand($summary['identity_conflicts_unresolved'] === 0 && $summary['technical_pending_email_count'] === 1, 'Approval did not clear exactly one mail blocker');
        $canonical = $phase3['canonical'][0];
        demand($canonical['identity_method'] === 'pending_relink' && $canonical['google_sub'] === '' && $canonical['oauth_linked_username'] === '', 'Technical mail must never create OAuth identity');
        demand(str_ends_with($canonical['proposed_email'], '@example.invalid'), 'Technical mail must be non-deliverable');
        demand($canonical['firstname'] === 'Nombre pendiente' && $canonical['lastname'] === 'Apellido pendiente', 'Approved labels absent');
        demand($summary['technical_pending_profile_accounts'] === 1 && $summary['technical_pending_profile_fields'] === 2, 'Profile audit counts differ');
        demand($phase3['source_map'][0]['source_email'] === $user['email'], 'Original mail lost');
        demand(hash_file('sha256', $input) === $inputhash, 'Source inventory changed');
        demand($summary['canonical_identities'] === 1 && $summary['phase4_expected']['excluded_identities'] === 0, 'Account merged or excluded');
    }
    $policy['target_email_decisions'][0]['original_email_sha256'] = str_repeat('0', 64);
    file_put_contents($policypath, json_encode($policy));
    [$code, $out] = $run();
    demand($code !== 0, 'Stale approval accepted');
    // The old runner can consume the same native contract without any engine edit.
    demand(is_file($root . '/target_email_decision_audit.csv'), 'Audited approval absent');
    echo "IDENTITY_WEB_REVIEW_OK memory=2G,4G original=preserved oauth=none stale=blocked profile_labels=audited\n";
} finally {
    foreach (glob($root . '/*') as $file) { unlink($file); }
    rmdir($root);
}
