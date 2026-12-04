<?php

namespace App\Domain\Remote;

use App\Enums\ExecutionStatus;
use App\Enums\RemoteCommunicationState;
use App\Enums\RemoteFunctionalState;
use App\Exceptions\ToolOperationBlocked;
use App\Jobs\UpgradeRemoteConsolidator;
use App\Models\AuditLog;
use App\Models\Execution;
use App\Models\RemoteOperation;
use App\Models\ToolDistribution;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** An audited engine lineage, separate from the execution's immutable original binding. */
class RemoteConsolidationUpgrade
{
    public const COMMAND = 'consolidator.upgrade';

    public const TARGET = 'moodle-consolidador-8.3.3-linux-tree';

    public const SOURCE = 'moodle-consolidador-8.3.2-linux-tree';

    public const WARNINGS_TARGET = 'moodle-consolidador-8.3.4-linux-tree';

    public const BENCHMARK_TARGET = 'moodle-consolidador-8.3.5-linux-tree';

    public const PACKAGING_TARGET = 'moodle-consolidador-8.3.6-linux-tree';

    public const BASIC_BACKUP_TARGET = 'moodle-consolidador-8.3.7-linux-tree';

    /** @return array<string, mixed> */
    public function state(Execution $execution): array
    {
        if (! RemoteConsolidationPreparation::selected($execution->toolBinding)) {
            return ['available' => false, 'state' => null, 'target_version' => '', 'target_key' => null, 'description' => '', 'error' => null];
        }
        $settings = $this->settings($execution, $execution->toolBinding->configuration_snapshot ?? []);
        $currentKey = $settings['distribution_key'] ?? null;
        $operation = $execution->remoteOperations()->where('command_key', self::COMMAND)->latest('id')->first();
        $prepared = $execution->completion_summary['engine_upgrade'] ?? [];
        $run = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)->latest('id')->first();
        $stage = $run?->evidence['consolidator']['state']['stage'] ?? null;
        $verified = ($operation?->evidence['engine_upgrade']['verified'] ?? false) === true;
        $busy = in_array($prepared['state'] ?? null, ['QUEUED', 'DEPLOYING', 'RUNNING'], true)
            || ($operation !== null && $operation->communication_state !== RemoteCommunicationState::TERMINATED);
        $desired = $execution->status !== ExecutionStatus::WAITING_USER_ACTION ? null
            : match (true) {
                $currentKey === self::SOURCE && $stage === '11-plan-lote' => self::TARGET,
                $currentKey === self::TARGET && $stage === '13-aplicar-lote' => self::WARNINGS_TARGET,
                $currentKey === self::WARNINGS_TARGET && $stage === '13-aplicar-lote' => self::BENCHMARK_TARGET,
                $currentKey === self::BENCHMARK_TARGET && $stage === '16-paquete-sitio' => self::PACKAGING_TARGET,
                $currentKey === self::PACKAGING_TARGET && $stage === '16-paquete-sitio' => self::BASIC_BACKUP_TARGET,
                default => null,
            };
        $target = $desired === null ? null : ToolDistribution::query()->with('toolVersion')->where('key', $desired)->where('verification_state', 'VERIFIED')->first();
        $current = ToolDistribution::query()->with('toolVersion')->where('key', $currentKey)->first();
        $available = $target !== null && ! $busy;
        $version = $target?->toolVersion->version ?? $current?->toolVersion->version ?? '';

        return ['available' => $available, 'target_key' => $target?->key,
            'state' => $busy ? 'RUNNING' : ($available ? 'AVAILABLE' : ($verified ? 'VERIFIED' : ($prepared['state'] ?? null))),
            'target_version' => str_replace('-linux', '', $version),
            'description' => match ($desired) {
                self::BASIC_BACKUP_TARGET => 'Añade comprobación básica o exhaustiva de la copia. Reutiliza el ZIP ya sellado y evita recalcular su hash repetidamente; conserva los cursos, las incidencias y el cierre.',
                self::PACKAGING_TARGET => 'Corrige los permisos de la carpeta compartida y valida los archivos comprimidos directamente dentro del ZIP. Conserva el lote aceptado, sus incidencias y el cierre; sólo se reanudará la copia integral.',
                self::BENCHMARK_TARGET => 'Permite cerrar una medición con incidencias académicas explícitamente autorizadas y generar la copia del sitio parcial. Conserva los checkpoints válidos; la aceptación académica normal sigue siendo estricta.',
                self::WARNINGS_TARGET => 'Conserva los cursos ya restaurados y corrige la compatibilidad de intentos antiguos. Los archivos ausentes se omiten con evidencia y las entregas de grupos sin datos se conservan en grupos provisionales sin miembros, con advertencias para revisión.',
                default => 'Resuelve los códigos de cursos coincidentes y conserva las matrículas de distintas instancias del mismo método.',
            },
            'error' => $prepared['error'] ?? null];
    }

    public function request(Execution $execution, User $actor): void
    {
        DB::transaction(function () use ($execution, $actor): void {
            $locked = Execution::query()->lockForUpdate()->findOrFail($execution->id);
            $state = $this->state($locked);
            if (! $state['available'] || $locked->remoteOperations()->where('communication_state', '!=', 'TERMINATED')->exists()) {
                throw new ToolOperationBlocked('La actualización requiere el lote pausado y todas las operaciones terminadas.');
            }
            $this->record($locked, 'QUEUED');
            AuditLog::query()->create(['actor_id' => $actor->id, 'project_id' => $locked->project_id, 'execution_id' => $locked->id,
                'action' => 'CONSOLIDATOR_UPGRADE_REQUESTED', 'payload' => ['to' => $state['target_key']]]);
            UpgradeRemoteConsolidator::dispatch($locked->id, $actor->id, $state['target_key'])->afterCommit();
        });
    }

    public function prepare(Execution $execution, User $actor, string $targetKey = self::TARGET): void
    {
        if ($execution->status !== ExecutionStatus::WAITING_USER_ACTION) {
            throw new ToolOperationBlocked('La ejecución dejó de estar pausada.');
        }
        $settings = $this->settings($execution, $execution->toolBinding->configuration_snapshot);
        if ($this->state($execution)['target_key'] !== $targetKey) {
            throw new ToolOperationBlocked('La actualización ya no corresponde a la versión y etapa pausadas.');
        }
        $server = $execution->project->servers()->where('uuid', $settings['server_uuid'])->sole();
        $from = ToolDistribution::query()->where('key', $settings['distribution_key'])->sole();
        $to = ToolDistribution::query()->with('toolVersion')->where('key', $targetKey)->where('verification_state', 'VERIFIED')->sole();
        $this->record($execution, 'DEPLOYING');
        $result = app(RemoteToolDeployer::class)->deploy($server, $to, $actor);
        if (! $result['installed']) {
            throw new ToolOperationBlocked('No se pudo desplegar el motor: '.($result['error_code'] ?? 'deployment_failed'));
        }
        if ($execution->fresh()->status !== ExecutionStatus::WAITING_USER_ACTION) {
            throw new ToolOperationBlocked('La ejecución dejó de estar pausada durante el despliegue. No se modificó su motor.');
        }
        $attempt = $execution->remoteOperations()->where('command_key', self::COMMAND)->count() + 1;
        app(RemoteAgentOperations::class)->launch($execution->fresh(), $server->refresh(), 'engine-upgrade-'.$to->id.'-'.$attempt,
            self::COMMAND, ['destination' => $settings['destination_profile'], 'distribution' => $from->distribution_sha256,
                'target' => $to->distribution_sha256], $actor);
        $this->record($execution->fresh(), 'RUNNING');
    }

    public function observe(RemoteOperation $operation): void
    {
        $operation = $operation->communication_state === RemoteCommunicationState::TERMINATED
            ? $operation : app(RemoteAgentOperations::class)->reconcile($operation);
        if ($operation->communication_state !== RemoteCommunicationState::TERMINATED
            || ($operation->evidence['engine_upgrade']['verified'] ?? false) === true) {
            return;
        }
        $execution = $operation->execution;
        if ($operation->functional_state !== RemoteFunctionalState::SUCCEEDED || $operation->exit_code !== 0) {
            $this->record($execution, 'FAILED', 'El motor no se actualizó; revise el diagnóstico de la operación. Los datos se conservaron.');

            return;
        }
        $settings = $execution->toolBinding->configuration_snapshot;
        $server = $execution->project->servers()->where('uuid', $settings['server_uuid'])->sole();
        $to = ToolDistribution::query()->where('distribution_sha256', $operation->evidence['parameters']['target'])->sole();
        $check = app(CheckRemoteDestination::class)->handle($server, $settings['destination_profile'], null);
        if (! $check['ready'] || ($check['report']['tool_tree'] ?? null) !== $to->distribution_sha256
            || ($check['report']['engine_intact'] ?? false) !== true) {
            $operation->forceFill(['next_poll_at' => now()->utc()->addSeconds(30)])->save();
            $this->record($execution, 'RUNNING', 'Falta confirmar la verificación del motor instalado; se volverá a consultar.');

            return;
        }
        DB::transaction(function () use ($operation, $execution, $to): void {
            $locked = RemoteOperation::query()->lockForUpdate()->findOrFail($operation->id);
            if (($locked->evidence['engine_upgrade']['verified'] ?? false) === true) {
                return;
            }
            $evidence = $locked->evidence;
            $evidence['engine_upgrade'] = ['verified' => true, 'distribution_key' => $to->key,
                'tree_sha256' => $to->distribution_sha256, 'verified_at' => now()->utc()->toIso8601String()];
            $locked->update(['evidence' => $evidence]);
            $this->record($execution->fresh(), 'VERIFIED');
            AuditLog::query()->create(['project_id' => $execution->project_id, 'execution_id' => $execution->id,
                'action' => 'CONSOLIDATOR_ENGINE_UPGRADED', 'payload' => ['operation_uuid' => $locked->operation_uuid,
                    'original_binding_sha256' => $execution->toolBinding->distribution_sha256, 'to_tree' => $to->distribution_sha256]]);
        });
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function settings(Execution $execution, array $settings): array
    {
        $operation = $execution->remoteOperations()->where('command_key', self::COMMAND)
            ->where('evidence->engine_upgrade->verified', true)->latest('id')->first();
        if ($operation !== null) {
            $settings['distribution_key'] = $operation->evidence['engine_upgrade']['distribution_key'];
        }

        return $settings;
    }

    public function record(Execution $execution, string $state, ?string $error = null): void
    {
        DB::transaction(function () use ($execution, $state, $error): void {
            $locked = Execution::query()->lockForUpdate()->findOrFail($execution->id);
            $summary = $locked->completion_summary ?? [];
            $summary['engine_upgrade'] = ['state' => $state, 'error' => $error, 'updated_at' => now()->utc()->toIso8601String()];
            $locked->forceFill(['completion_summary' => $summary])->save();
        });
    }
}
