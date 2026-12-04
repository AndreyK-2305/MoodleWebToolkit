<?php

namespace Tests\Feature\Domain;

use App\Domain\Executions\ExecutionFailureDetails;
use App\Domain\Executions\ExecutionPresenter;
use App\Enums\ExecutionStatus;
use App\Models\Execution;
use App\Models\ExecutionLog;
use App\Models\RemoteOperation;
use Illuminate\Support\Str;

class ExecutionFailureDetailsTest extends DomainTestCase
{
    public function test_restore_dependency_failure_reports_incomplete_cleanup_instead_of_claiming_rollback(): void
    {
        $execution = $this->failedExecution();
        $this->operation($execution, 'consolidator.run', ['consolidator' => ['state' => ['stage' => '09-aplicar-piloto'],
            'message' => 'La restauración falló y fue revertida.',
            'restore_failure' => ['primary_error' => 'Class "backup_nested_element" not found', 'safe_to_retry' => false,
                'course_cleanup' => 'failed', 'file' => '[moodle]/theme/degrade/backup/moodle2/backup_theme_degrade_plugin.class.php', 'line' => 34]]]);
        $detail = app(ExecutionFailureDetails::class)->forExecution($execution);
        $this->assertSame('RESTORE_DEPENDENCY_MISSING', $detail['code']);
        $this->assertStringContainsString('limpieza del piloto quedó incompleta', $detail['message']);
        $this->assertStringNotContainsString('revertida', $detail['message']);
        $this->assertStringContainsString('backup_nested_element', $detail['technical_detail']);
        $this->assertStringContainsString('degrade', $detail['technical_detail']);
    }

    public function test_a_collector_fatal_explains_php_memory_and_redacts_the_technical_evidence(): void
    {
        $execution = $this->failedExecution();
        $operation = $this->operation($execution, 'collector.742', ['collector' => ['status' => ['stage' => 'identities']]]);
        $this->log($execution, $operation, 'MWT_PHP_FATAL {"message":"Allowed memory size of 536870912 bytes exhausted (tried to allocate 65761280 bytes)","password":"do-not-expose"}');

        $detail = app(ExecutionFailureDetails::class)->forExecution($execution);
        $this->assertSame('PHP_MEMORY_LIMIT', $detail['code']);
        $this->assertStringContainsString('512 MiB', $detail['message']);
        $this->assertSame('Lectura de identidades', $detail['stage']);
        $this->assertStringContainsString('administrador', $detail['recommendation']);
        $this->assertStringNotContainsString('do-not-expose', json_encode($detail));
        $this->assertSame($detail, app(ExecutionPresenter::class)->execution($execution)['failure']);
    }

    public function test_consolidation_uses_the_actual_disk_error_instead_of_the_generic_failure(): void
    {
        $execution = $this->failedExecution();
        $operation = $this->operation($execution, 'consolidator.run', ['consolidator' => ['message' => 'La consolidación no terminó.']]);
        $this->log($execution, $operation, 'ZipArchive::close(): Write error: No space left on device');
        $detail = app(ExecutionFailureDetails::class)->forExecution($execution);
        $this->assertSame('DISK_FULL', $detail['code']);
        $this->assertStringContainsString('No space left on device', $detail['technical_detail']);
        $this->assertStringContainsString('copias reutilizables', $detail['recommendation']);
    }

    public function test_missing_evidence_does_not_invent_a_memory_or_disk_diagnosis(): void
    {
        $execution = $this->failedExecution();
        $this->operation($execution, 'collector.742');
        $detail = app(ExecutionFailureDetails::class)->forExecution($execution);
        $this->assertSame('PROCESS_FAILED', $detail['code']);
        $this->assertStringContainsString('no registró una causa detallada', $detail['message']);
        $this->assertSame(255, $detail['exit_code']);
    }

    public function test_integrity_rejection_is_explained_without_requesting_unrelated_aws_permissions(): void
    {
        $execution = $this->failedExecution();
        $operation = $this->operation($execution, 'consolidator.run');
        $operation->update(['exit_code' => null, 'last_error' => 'launch_rejected:engine_modified']);
        $detail = app(ExecutionFailureDetails::class)->forExecution($execution);
        $this->assertSame('ENGINE_INTEGRITY_FAILED', $detail['code']);
        $this->assertStringContainsString('no se creó un proceso remoto', $detail['message']);
        $this->assertStringContainsString('prepara de nuevo el destino', $detail['recommendation']);
        $this->assertStringNotContainsString('permisos', $detail['recommendation']);
        $this->assertNull($detail['exit_code']);
    }

    public function test_a_rejected_command_does_not_imply_an_access_denial(): void
    {
        $execution = $this->failedExecution();
        $operation = $this->operation($execution, 'consolidator.run');
        $operation->update(['exit_code' => null, 'last_error' => 'launch_rejected:unregistered_command']);
        $detail = app(ExecutionFailureDetails::class)->forExecution($execution);
        $this->assertSame('LAUNCH_REJECTED', $detail['code']);
        $this->assertStringContainsString('unregistered_command', $detail['technical_detail']);
        $this->assertStringNotContainsString('AWS', $detail['message']);
    }

    public function test_the_final_error_is_found_even_after_a_large_unread_log_excerpt(): void
    {
        $execution = $this->failedExecution();
        $this->operation($execution, 'consolidator.run', ['failure_tail' => str_repeat("Estado anterior de la consolidación\n", 100)
            ."ZipArchive::close(): No space left on device\n"]);
        $detail = app(ExecutionFailureDetails::class)->forExecution($execution);
        $this->assertSame('DISK_FULL', $detail['code']);
    }

    public function test_a_normal_consolidation_pause_and_successful_execution_do_not_show_a_failure(): void
    {
        $execution = $this->failedExecution();
        $execution->forceFill(['status' => ExecutionStatus::WAITING_USER_ACTION])->saveQuietly();
        $operation = $this->operation($execution, 'consolidator.run');
        $operation->update(['exit_code' => 22]);
        $this->assertNull(app(ExecutionFailureDetails::class)->forExecution($execution));
        $execution->forceFill(['status' => ExecutionStatus::REVIEW])->saveQuietly();
        $this->assertNull(app(ExecutionFailureDetails::class)->forExecution($execution));
    }

    private function failedExecution(): Execution
    {
        $project = $this->project();

        return $project->executions()->create(['uuid' => Str::uuid(), 'attempt' => 1, 'status' => ExecutionStatus::FAILED,
            'finished_at' => now(), 'workspace_key' => Str::uuid()]);
    }

    /** @param array<string, mixed> $evidence */
    private function operation(Execution $execution, string $command, array $evidence = []): RemoteOperation
    {
        return $execution->remoteOperations()->create(['operation_uuid' => Str::uuid(), 'idempotency_key' => Str::uuid(),
            'provider_key' => 'remote-agent', 'runtime_key' => 'test', 'command_key' => $command,
            'command_sha256' => str_repeat('a', 64), 'communication_state' => 'TERMINATED', 'functional_state' => 'FAILED',
            'exit_code' => 255, 'terminated_at' => now(), 'evidence' => $evidence]);
    }

    private function log(Execution $execution, RemoteOperation $operation, string $message): void
    {
        ExecutionLog::query()->create(['execution_id' => $execution->id, 'remote_operation_id' => $operation->id,
            'stream' => 'STDERR', 'level' => 'ERROR', 'message' => $message, 'logged_at' => now()]);
    }
}
