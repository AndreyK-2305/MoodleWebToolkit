<?php

namespace App\Domain\Executions;

use App\Domain\Artifacts\SensitiveValueRedactor;
use App\Domain\Remote\OperatorText;
use App\Models\Execution;
use App\Models\ExecutionLog;
use App\Models\RemoteOperation;

/** A bounded explanation from recorded evidence; reading it never contacts a server. */
class ExecutionFailureDetails
{
    public function __construct(private readonly SensitiveValueRedactor $redactor) {}

    /** @return array<string, mixed>|null */
    public function forExecution(Execution $execution): ?array
    {
        $operation = $execution->remoteOperations()->whereIn('functional_state', ['FAILED', 'UNKNOWN'])
            ->where(fn ($query) => $query->whereNull('exit_code')->orWhere('exit_code', '!=', 22))->latest('id')->first();
        $stepFailed = $execution->remoteOperations()->latest('id')->first();
        if (($stepFailed?->evidence['consolidator']['state']['status'] ?? null) === 'STEP_FAILED') {
            $operation = $stepFailed;
        } elseif ($execution->status->value !== 'FAILED'
            && (! in_array($execution->status->value, ['REVIEW', 'WAITING_USER_ACTION'], true)
                || $operation === null || $operation->id !== $stepFailed?->id)) {
            return null;
        }

        $report = $operation?->evidence['collector'] ?? $operation?->evidence['consolidator'] ?? [];
        $restore = is_array($report['restore_failure'] ?? null) ? $report['restore_failure'] : null;
        $stage = $report['status']['stage'] ?? $report['state']['stage'] ?? null;
        $logs = ExecutionLog::query()->where('execution_id', $execution->id)
            ->when($operation !== null, fn ($query) => $query->where('remote_operation_id', $operation->id))
            ->latest('id')->limit(100)->pluck('message')->all();
        $events = $execution->events()->whereIn('severity', ['WARNING', 'ERROR'])->latest('sequence')->limit(5)->pluck('message')->all();
        $candidates = array_merge([$restore['primary_error'] ?? null, $operation?->evidence['failure_tail'] ?? null, $operation?->last_error, $report['message'] ?? null], $logs, $events);
        $lines = [];
        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }
            $clean = preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $candidate) ?? '';
            $clean = $this->redactor->redactString($clean);
            foreach (array_reverse(array_slice(preg_split('/\R/u', $clean) ?: [], -30)) as $line) {
                if (trim($line) !== '') {
                    $lines[] = mb_substr($line, 0, 2000);
                }
            }
        }
        $lines = array_values(array_unique($lines));
        [$code, $title, $message, $action, $evidence] = $this->explain($lines, $operation);
        if (($restore['primary_error'] ?? null) === 'Class "backup_nested_element" not found') {
            [$code, $title, $message, $action] = ['RESTORE_DEPENDENCY_MISSING', 'Falta una dependencia de restauración',
                'Un plugin de tema necesita la clase de Moodle backup_nested_element y el proceso no la había cargado.',
                'La recuperación comprobará el piloto incompleto y cargará las dependencias necesarias antes de reintentar. Los usuarios ya verificados se conservarán.'];
        }
        if ($restore !== null && ($restore['safe_to_retry'] ?? null) === false) {
            $message .= ' La limpieza del piloto quedó incompleta; requiere recuperación controlada.';
        }
        $technical = array_slice(array_values(array_unique(array_filter([$evidence, $restore === null ? null : json_encode($restore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $report['message'] ?? null, $operation?->last_error]))), 0, 4);
        if ($technical === []) {
            $technical = array_slice(array_values(array_filter($lines, fn (string $line): bool => preg_match('/error|fail|exception|denied|agot|fall|termin[oó].*c[oó]digo/iu', $line) === 1)), 0, 4);
        }

        return [
            'code' => $code, 'title' => $title, 'message' => $message, 'recommendation' => $action,
            'stage' => is_string($stage) ? $this->stage($stage, $execution) : null,
            'exit_code' => $operation?->exit_code,
            'operation_uuid' => $operation?->operation_uuid,
            'occurred_at' => ($operation->terminated_at ?? $execution->finished_at)?->toIso8601String(),
            'technical_detail' => mb_substr($this->redactor->redactString(implode("\n\n", $technical)), 0, 6000),
        ];
    }

    /**
     * @param  list<string>  $lines
     * @return array{string, string, string, string, ?string}
     */
    private function explain(array $lines, ?RemoteOperation $operation): array
    {
        if ($operation?->last_error === 'launch_rejected:engine_modified') {
            return ['ENGINE_INTEGRITY_FAILED', 'El Consolidador no superó la verificación de integridad',
                'Los archivos del motor no coinciden con su manifiesto. El servidor rechazó el inicio y no se creó un proceso remoto.',
                'Verifica la distribución del Consolidador y prepara de nuevo el destino antes de reintentar.', $operation->last_error];
        }
        if (str_starts_with((string) $operation?->last_error, 'launch_rejected:')) {
            return ['LAUNCH_REJECTED', 'El servidor rechazó el inicio del proceso',
                'La herramienta no llegó a iniciarse. El agente rechazó la solicitud por el motivo indicado en el detalle técnico.',
                'Revisa el motivo del rechazo y corrige la configuración o los requisitos indicados antes de reintentar.', $operation->last_error];
        }
        foreach ($lines as $line) {
            if (preg_match('/Allowed memory size of (\d+) bytes exhausted/i', $line, $match) === 1) {
                $limit = (int) round((float) $match[1] / 1048576);

                return ['PHP_MEMORY_LIMIT', 'PHP agotó su límite de memoria',
                    'El proceso alcanzó el límite de '.$limit.' MiB de memoria de PHP y no pudo continuar.',
                    'Solicita al administrador aumentar el límite de memoria de PHP del proceso y comprobar la memoria disponible antes de reintentar.', $line];
            }
            if (preg_match('/No space left on device|disk (?:is )?full|espacio (?:en disco )?insuficiente/i', $line) === 1) {
                return ['DISK_FULL', 'El servidor se quedó sin espacio',
                    'El proceso no pudo escribir los archivos necesarios porque el volumen se llenó.',
                    'Solicita al administrador revisar el espacio del volumen de trabajo y ampliarlo o liberar archivos prescindibles, conservando las copias reutilizables.', $line];
            }
            if (preg_match('/SQLSTATE\[08|connection to (?:server|database).*failed|Error reading from database|Error connecting to the database|database connection failed|could not connect to server/i', $line) === 1) {
                return ['DATABASE_ERROR', 'Error al acceder a la base de datos',
                    'La base de datos no pudo completar una operación requerida por la herramienta.',
                    'Revisa con el administrador la disponibilidad de la base de datos y el error específico indicado en el detalle técnico.', $line];
            }
            if (preg_match('/Permission denied|AccessDenied|Access Denied|not authorized to perform|ssm_access_denied/i', $line) === 1) {
                return ['ACCESS_DENIED', 'El proceso no tiene el acceso necesario',
                    'El servidor o AWS rechazó el acceso a un recurso requerido por la herramienta.',
                    'Revisa con el administrador los permisos del usuario de ejecución o del rol de AWS sobre el recurso indicado en el detalle técnico.', $line];
            }
        }
        $specific = collect($lines)->first(fn (string $line): bool => preg_match('/fatal|exception|error|failed|fall[oó]|termin[oó].*c[oó]digo/iu', $line) === 1);
        if ($operation?->functional_state->value === 'UNKNOWN' && $operation->exit_code === null) {
            return ['REMOTE_RESULT_UNKNOWN', 'No se pudo confirmar el resultado',
                'La plataforma no tiene evidencia suficiente para determinar cómo terminó el proceso remoto.',
                'Solicita al administrador comprobar la conexión y el estado del proceso en el servidor antes de iniciar otro intento.', $operation->last_error ?? $specific];
        }
        $readable = OperatorText::forWebUser(is_string($specific) ? $specific : null);

        return ['PROCESS_FAILED', 'El proceso se detuvo por un error',
            $readable ?: 'El servidor no registró una causa detallada para este intento.'.($operation?->exit_code !== null ? ' Código de salida: '.$operation->exit_code.'.' : ''),
            'Revisa el detalle del fallo antes de reintentar. Si la causa no está identificada, facilita este detalle al administrador.', $specific];
    }

    private function stage(string $stage, Execution $execution): string
    {
        return match ($stage) {
            'identities' => 'Lectura de identidades',
            'course-backups', 'courses' => 'Copias de los cursos',
            'sealing' => 'Generación del paquete ZIP',
            default => (string) ($execution->steps()->where('step_key', $stage)->value('name') ?? $stage),
        };
    }
}
