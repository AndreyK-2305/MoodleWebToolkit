<?php

namespace App\Domain\Remote;

use App\Domain\Executions\ExecutionEventRecorder;
use App\Enums\ConflictStatus;
use App\Enums\ExecutionStatus;
use App\Exceptions\ToolOperationBlocked;
use App\Models\AuditLog;
use App\Models\Conflict;
use App\Models\Execution;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RemoteFuzzyIdentityReview
{
    /** @return array<string, mixed> */
    public function page(Execution $execution, Conflict $conflict, int $offset = 0): array
    {
        if ($conflict->execution_id !== $execution->id || $conflict->type !== RemoteConsolidationInterventions::IDENTITY
            || ! RemoteConsolidationPreparation::selected($execution->toolBinding)) {
            throw new ToolOperationBlocked('La incidencia no corresponde a posibles coincidencias de identidad.');
        }
        $settings = $execution->toolBinding->configuration_snapshot;
        if (! is_array($settings)) {
            throw new ToolOperationBlocked('La ejecución no conserva su configuración remota.');
        }
        $server = Server::query()->where('project_id', $execution->project_id)->where('uuid', $settings['server_uuid'])->firstOrFail();
        $response = app(RemoteAgent::class)->call(app(RemoteServerConnections::class)->target($server), 'identity-candidates',
            [(string) $settings['destination_profile'], (string) $offset], 60);
        if (! $response->ok || ! is_array($response->data['candidates'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', (string) ($response->data['review_sha256'] ?? '')) !== 1) {
            throw new ToolOperationBlocked('Actualice el agente para revisar todas las coincidencias desde la plataforma.');
        }

        return array_intersect_key($response->data, array_flip(['total', 'offset', 'candidates', 'review_sha256']));
    }

    public function prepare(Execution $execution, Conflict $conflict, User $actor, int $version): void
    {
        $page = $this->page($execution, $conflict);
        DB::transaction(function () use ($execution, $conflict, $actor, $version, $page): void {
            $current = Execution::query()->lockForUpdate()->findOrFail($execution->id);
            $locked = Conflict::query()->lockForUpdate()->findOrFail($conflict->id);
            if ($current->status !== ExecutionStatus::WAITING_USER_ACTION || $locked->status !== ConflictStatus::OPEN || $locked->version !== $version) {
                throw new ToolOperationBlocked('La revisión cambió; actualice el seguimiento.');
            }
            if (($locked->details['bulk_review_available'] ?? false) === true) {
                return;
            }
            $locked->forceFill(['version' => $locked->version + 1,
                'details' => [...$locked->details, 'bulk_review_available' => true, 'candidate_review_sha256' => $page['review_sha256'],
                    'allowed_decisions' => ['APPLY_ANSWERS'], 'candidate_total' => $page['total']]])->save();
            AuditLog::query()->create(['actor_id' => $actor->id, 'project_id' => $execution->project_id, 'execution_id' => $execution->id,
                'action' => 'FUZZY_IDENTITY_WEB_REVIEW_OPENED', 'payload' => ['conflict_id' => $locked->id, 'review_sha256' => $page['review_sha256']]]);
            app(ExecutionEventRecorder::class)->record($current, 'consolidator.identity_web_review_opened', '05b-readiness',
                message: 'Todas las posibles coincidencias pueden consultarse en páginas y conservarse sin unir.', payload: ['conflict_id' => $locked->id]);
        });
    }
}
