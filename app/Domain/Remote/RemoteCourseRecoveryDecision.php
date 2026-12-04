<?php

namespace App\Domain\Remote;

use App\Enums\ExecutionStatus;
use App\Exceptions\ToolOperationBlocked;
use App\Models\AuditLog;
use App\Models\Execution;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RemoteCourseRecoveryDecision
{
    public function available(Execution $execution): bool
    {
        return $execution->status === ExecutionStatus::WAITING_USER_ACTION
            && RemoteConsolidationPreparation::selected($execution->toolBinding)
            && ! $execution->remoteOperations()->where('communication_state', '!=', 'TERMINATED')->exists();
    }

    public function pending(Execution $execution, array $courseKeys): array
    {
        if ($courseKeys === [] || ! $this->available($execution)) {
            return [];
        }

        $rows = $this->request($execution, ['action' => 'list', 'keys' => array_values(array_slice($courseKeys, 0, 20))]);

        $options = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! in_array($row['course_key'] ?? null, $courseKeys, true)
                || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($row['source_backup_sha256'] ?? ''))) {
                continue;
            }
            $binding = ['source_backup_sha256' => $row['source_backup_sha256']];
            if (($row['type'] ?? null) === 'course_badges' && is_int($row['definition_xml_bytes'] ?? null)) {
                $options[$row['course_key']]['badge_options'] = $binding + ['definition_xml_bytes' => $row['definition_xml_bytes']];
            }
            if (($row['type'] ?? null) === 'incomplete_quiz_attempts' && is_int($row['attempt_count'] ?? null)
                && $row['attempt_count'] > 0 && preg_match('/^[a-f0-9]{64}$/D', (string) ($row['attempts_sha256'] ?? ''))) {
                $options[$row['course_key']]['quiz_options'] = $binding + [
                    'attempt_count' => $row['attempt_count'], 'attempts_sha256' => $row['attempts_sha256'],
                ];
            }
            if (($row['type'] ?? null) === 'missing_source_module' && is_int($row['source_module_id'] ?? null)
                && $row['source_module_id'] > 0) {
                $options[$row['course_key']]['scorm_options'][] = $binding + ['source_module_id' => $row['source_module_id']];
            }
        }

        return $options;
    }

    public function choose(Execution $execution, User $actor, array $selection): void
    {
        DB::transaction(function () use ($execution, $actor, $selection): void {
            $current = Execution::query()->lockForUpdate()->findOrFail($execution->id);
            if (! $this->available($current)) {
                throw new ToolOperationBlocked('La decisión aplica cuando la consolidación espera una intervención.');
            }
            $receipt = $this->request($current, [...$selection, 'action' => 'choose', 'actor_id' => $actor->id]);
            foreach (['course_key', 'source_backup_sha256', 'decision'] as $field) {
                if (($receipt[$field] ?? null) !== $selection[$field]) {
                    throw new ToolOperationBlocked('El destino no confirmó la decisión. Vuelva a consultar el curso.');
                }
            }
            AuditLog::query()->create(['actor_id' => $actor->id, 'project_id' => $current->project_id,
                'execution_id' => $current->id, 'action' => 'CONSOLIDATOR_COURSE_RECOVERY_DECISION', 'payload' => $receipt]);
        });
    }

    private function request(Execution $execution, array $request): array
    {
        $settings = $execution->toolBinding->configuration_snapshot;
        $profile = $settings['destination_profile'];
        if (! is_string($profile) || ! preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/D', $profile)) {
            throw new ToolOperationBlocked('El perfil del destino no es válido.');
        }
        $server = Server::query()->where('project_id', $execution->project_id)
            ->where('uuid', $settings['server_uuid'])->sole();
        $target = app(RemoteServerConnections::class)->target($server);
        $payload = base64_encode(json_encode([...$request, 'profile' => $profile], JSON_THROW_ON_ERROR));
        $script = file_get_contents(resource_path('remote/course-recovery-decision.py'));
        $command = "sudo python3 - <<'PY'\nimport json,base64\nrequest=json.loads(base64.b64decode('".$payload."'))\n".$script."\nPY\n";
        $result = app(RemoteTransportResolver::class)->for($target)->run($target, $command, 30);
        $data = $result->exitCode === 0 ? json_decode($result->stdout, true) : null;
        if (! is_array($data)) {
            throw new ToolOperationBlocked('No se pudo validar la decisión con la evidencia actual del destino.');
        }

        return $data;
    }
}
