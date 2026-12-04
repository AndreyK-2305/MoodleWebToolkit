<?php

namespace App\Domain\Remote;

use App\Domain\Executions\ExecutionEventRecorder;
use App\Enums\ConflictStatus;
use App\Enums\EventSeverity;
use App\Enums\ExecutionStatus;
use App\Exceptions\ToolOperationBlocked;
use App\Models\AuditLog;
use App\Models\Conflict;
use App\Models\Execution;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RemoteIdentityReview
{
    public static function supports(Conflict $conflict): bool
    {
        return $conflict->type === RemoteConsolidationInterventions::IDENTITY_BLOCKERS
            || ($conflict->type === RemoteConsolidationInterventions::GENERIC && in_array($conflict->details['stage'] ?? null, ['04-identidades', '05-plan-usuarios'], true));
    }

    /**
     * One bounded page, fetched only when the administrator opens the review.
     *
     * @return array<string, mixed>
     */
    public function page(Execution $execution, Conflict $conflict, int $offset = 0, string $view = 'blocking'): array
    {
        if (! self::supports($conflict) || $conflict->execution_id !== $execution->id
            || ! RemoteConsolidationPreparation::selected($execution->toolBinding)) {
            throw new ToolOperationBlocked('Esta intervención no corresponde a una revisión de identidades.');
        }
        $settings = $execution->toolBinding->configuration_snapshot;
        if (! is_array($settings)) {
            throw new ToolOperationBlocked('La ejecución no conserva una configuración remota válida.');
        }
        $server = Server::query()->where('project_id', $execution->project_id)->where('uuid', $settings['server_uuid'] ?? '')->firstOrFail();
        $response = app(RemoteAgent::class)->call(app(RemoteServerConnections::class)->target($server), 'identity-blockers',
            [(string) $settings['destination_profile'], (string) $offset, $view], 60);
        if (! $response->ok || ! is_array($response->data['items'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', (string) ($response->data['snapshot'] ?? '')) !== 1) {
            throw new ToolOperationBlocked('No se pudo leer la revisión. Compruebe que el agente esté actualizado y vuelva a intentarlo.');
        }
        if (($conflict->details['stage'] ?? null) === '05-plan-usuarios' && ! isset($response->data['profile_blocking'])) {
            throw new ToolOperationBlocked('Actualice el agente para revisar los nombres incompletos desde la plataforma.');
        }

        return array_intersect_key($response->data, array_flip(['snapshot', 'total', 'blocking', 'pending_relink', 'filtered_total',
            'offset', 'items', 'technical_pending', 'can_keep_all', 'affected_accounts', 'email_blocking', 'profile_blocking',
            'missing_firstname', 'missing_lastname', 'technical_profile_pending']));
    }

    /** Upgrade an already-open console intervention through an explicit, audited web action. */
    public function prepare(Execution $execution, Conflict $conflict, User $actor, int $version): void
    {
        $page = $this->page($execution, $conflict);
        DB::transaction(function () use ($execution, $conflict, $actor, $version, $page): void {
            $current = Execution::query()->lockForUpdate()->findOrFail($execution->id);
            $locked = Conflict::query()->lockForUpdate()->findOrFail($conflict->id);
            if ($current->status !== ExecutionStatus::WAITING_USER_ACTION || $locked->status !== ConflictStatus::OPEN || $locked->version !== $version) {
                throw new ToolOperationBlocked('La intervención cambió; actualice el seguimiento.');
            }
            if ($locked->type === RemoteConsolidationInterventions::IDENTITY_BLOCKERS) {
                return;
            }
            $locked->forceFill(['type' => RemoteConsolidationInterventions::IDENTITY_BLOCKERS, 'version' => $locked->version + 1,
                'details' => [...$locked->details, 'kind' => RemoteConsolidationInterventions::IDENTITY_BLOCKERS,
                    'allowed_decisions' => ['APPLY_ANSWERS'], 'identity_total' => (int) $page['total']]])->save();
            AuditLog::query()->create(['actor_id' => $actor->id, 'project_id' => $execution->project_id, 'execution_id' => $execution->id,
                'action' => 'IDENTITY_WEB_REVIEW_OPENED', 'payload' => ['conflict_id' => $locked->id, 'snapshot' => $page['snapshot']]]);
            app(ExecutionEventRecorder::class)->record($current, 'consolidator.identity_web_review_opened', $locked->details['stage'], EventSeverity::INFO,
                message: 'Revisión de cuentas disponible en la plataforma.', payload: ['conflict_id' => $locked->id]);
        });
    }
}
