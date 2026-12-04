<?php

namespace Tests\Feature\Remote;

use App\Domain\Collector\CollectorConfiguration;
use App\Domain\Executions\ExecutionPresenter;
use App\Domain\Projects\ProjectWizard;
use App\Domain\Remote\CheckRemoteDestination;
use App\Domain\Remote\DTOs\TransportResult;
use App\Domain\Remote\RemoteAgent;
use App\Domain\Remote\RemoteAgentOperations;
use App\Domain\Remote\RemoteConsolidationBackup;
use App\Domain\Remote\RemoteConsolidationInterventions;
use App\Domain\Remote\RemoteConsolidationPreparation;
use App\Domain\Remote\RemoteConsolidationUpgrade;
use App\Domain\Remote\RemoteConsolidationWorkflow;
use App\Domain\Remote\RemotePackageObjects;
use App\Domain\Remote\RemoteServerConnections;
use App\Domain\Remote\S3ClientFactory;
use App\Enums\ConflictStatus;
use App\Enums\ConnectionStatus;
use App\Enums\ConnectionType;
use App\Enums\ExecutionStatus;
use App\Enums\ExecutionStepStatus;
use App\Enums\ProjectStatus;
use App\Enums\RemoteCommunicationState;
use App\Enums\RemoteFunctionalState;
use App\Enums\ServerRole;
use App\Enums\UserRole;
use App\Jobs\ReconcileRemoteAgentOperation;
use App\Jobs\UpgradeRemoteConsolidator;
use App\Models\Artifact;
use App\Models\AuditLog;
use App\Models\Conflict;
use App\Models\Execution;
use App\Models\Project;
use App\Models\RemoteOperation;
use App\Models\Server;
use App\Models\SourcePackage;
use App\Models\ToolDistribution;
use App\Models\User;
use Database\Seeders\ToolCatalogSeeder;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Domain\DomainTestCase;
use Tests\Support\QueuedRemoteTransport;

/**
 * A CONSOLIDATE project in REMOTE_CONSOLIDATION mode runs the Consolidator's
 * assistant on its destination server, waits for the administrator when the
 * assistant asks (exit 22), resumes on Continue and reaches REVIEW only when
 * the assistant itself closed the consolidation.
 */
class RemoteConsolidationExecutionTest extends DomainTestCase
{
    private QueuedRemoteTransport $transport;

    private User $admin;

    private Project $project;

    private Server $server;

    /** @var list<SourcePackage> */
    private array $packages = [];

    private int $attempts = 0;

    /** @var list<string> */
    private array $verifiedObjects = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['toolkit.features.remote_agent.enabled' => true, 'toolkit.features.consolidador_800.enabled' => true,
            'toolkit.workspaces.root' => Storage::fake('remote-consolidation')->path('workspaces')]);
        $this->transport = QueuedRemoteTransport::bind($this->app);
        $this->seed(ToolCatalogSeeder::class);
        $this->admin = $this->user(UserRole::ADMIN);
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        $this->post(route('projects.store'), ['name' => 'Consolidación remota', 'type' => 'CONSOLIDATE'])->assertRedirect();
        $this->project = Project::query()->where('type', 'CONSOLIDATE')->sole();
        $distribution = ToolDistribution::query()->with('toolVersion')->where('key', CheckRemoteDestination::DISTRIBUTION_KEY)->sole();
        $this->artisan('consolidator:enable-remote')->assertSuccessful();
        $collect = app(ProjectWizard::class)->create($this->admin, ['name' => 'Recolección', 'type' => 'COLLECT']);
        $this->packages = [$this->package($collect, 'pregrado'), $this->package($collect, 'posgrado')];
        // Creating the project registered its destination; the test gives it a prepared profile.
        $this->server = $this->project->servers()->sole();
        $this->server->update(['name' => 'Destino EC2', 'role' => ServerRole::DESTINATION, 'host' => 'campus.example.edu',
            'metadata' => ['remote_tools' => [CheckRemoteDestination::DISTRIBUTION_KEY => ['tree_sha256' => $distribution->distribution_sha256]],
                'remote_destinations' => ['campus' => ['ready' => true, 'report' => ['target_running' => true, 'destination_written' => false]]],
                'remote_destination_preparations' => ['campus' => ['state' => 'SUCCEEDED']],
                'remote_destination_copias' => ['campus' => ['write_locked' => false, 'packages' => $this->listing()]]]]);
        app(RemoteServerConnections::class)->configure($this->server, ConnectionType::AWS_SSM,
            ['instance_id' => 'i-0d69555bdfa275322', 'region' => 'us-east-2'], null, null)->update(['status' => ConnectionStatus::VALID]);
        $this->server->refresh();
    }

    public function test_configuration_accepts_a_destination_profile_and_distinct_current_packages(): void
    {
        $source = $this->project->servers()->create(['name' => 'Origen', 'role' => ServerRole::SOURCE, 'host' => 'origen.example.edu']);
        $url = route('projects.consolidation.remote-configuration', $this->project);
        $this->put($url, [...$this->input(), 'server_uuid' => $source->uuid])->assertSessionHasErrors('consolidation');
        $this->put($url, [...$this->input(), 'source_packages' => [$this->packages[0]->uuid]])->assertSessionHasErrors('source_packages');
        $this->put($url, [...$this->input(), 'path' => '/srv'])->assertStatus(422);
        $revoked = $this->package(app(ProjectWizard::class)->create($this->admin, ['name' => 'Otra', 'type' => 'COLLECT']), 'revocado');
        SourcePackage::query()->whereKey($revoked->getKey())->update(['availability' => 'REVOKED', 'revoked_at' => now()]);
        $this->put($url, [...$this->input(), 'source_packages' => [$this->packages[0]->uuid, $revoked->uuid]])->assertSessionHasErrors('consolidation');
        $twin = $this->package(app(ProjectWizard::class)->create($this->admin, ['name' => 'Gemela', 'type' => 'COLLECT']), 'pregrado');
        $this->put($url, [...$this->input(), 'source_packages' => [$this->packages[0]->uuid, $twin->uuid]])->assertSessionHasErrors('consolidation');

        $this->put($url, $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $options = $this->project->fresh()->configuration->settings['options'];
        $this->assertSame(['REMOTE_CONSOLIDATION', 'consolidator-remote.v1', 'campus', 'auto'],
            [$options['mode'], $options['schema_version'], $options['destination_profile'], $options['workers']]);
        $this->assertEqualsCanonicalizing(collect($this->packages)->pluck('sha256')->all(), array_column($options['source_packages'], 'sha256'));
    }

    public function test_preflight_requires_copias_to_hold_exactly_the_configured_packages(): void
    {
        $this->setCopias([...$this->listing(), ['name' => 'otro.zip', 'size' => 10, 'sidecar_sha256' => str_repeat('d', 64)]]);
        $this->put(route('projects.consolidation.remote-configuration', $this->project), $this->input())->assertRedirect();
        $this->post(route('projects.wizard.preflight', $this->project))->assertRedirect();
        $checks = collect($this->project->fresh()->configuration->settings['preflight']['checks'])->keyBy('id');
        $this->assertSame('ERROR', $checks['destination.copias']['result']);
        $this->assertStringContainsString('otro.zip', $checks['destination.copias']['detail']);
        foreach (['remote.connection', 'consolidator.distribution', 'remote.destination', 'destination.prepared', 'destination.unwritten'] as $id) {
            $this->assertSame('SUCCESS', $checks[$id]['result'], $id);
        }
        $this->assertSame('WARNING', $checks['consolidation.oauth']['result']);
        $this->post(route('projects.wizard.confirm', $this->project), ['configuration_version' => 2, 'accepted_warning_ids' => ['consolidation.oauth']])
            ->assertSessionHasErrors();

        $this->setCopias($this->listing());
        $this->post(route('projects.wizard.preflight', $this->project))->assertRedirect();
        $this->post(route('projects.wizard.confirm', $this->project), ['configuration_version' => 2, 'accepted_warning_ids' => ['consolidation.oauth']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(ProjectStatus::READY, $this->project->fresh()->status);
    }

    public function test_the_assistant_waits_for_the_administrator_resumes_on_continue_and_reaches_review(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->assertSame(RemoteConsolidationPreparation::ADAPTER_KEY, $execution->toolBinding->adapter_key);
        $this->assertSame('consolidator-remote.v1', $execution->toolBinding->configuration_snapshot['schema_version']);
        $this->assertSame(['campus', 'auto'], [$run->evidence['parameters']['destination'], $run->evidence['parameters']['workers']]);
        $this->assertCount(23, $execution->steps);

        // The assistant imported the packages and moved on to OAuth2.
        $this->queueStatus(alive: true);
        $this->queueReport(['stage' => '02-oauth2', 'status' => 'running', 'message' => '2. Configurar y validar Google OAuth2']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $execution->refresh();
        $this->assertSame(4, $execution->progress);
        $this->assertSame([ExecutionStepStatus::SUCCESS, ExecutionStepStatus::RUNNING],
            [$this->stepStatus($execution, '01-importar-paquetes'), $this->stepStatus($execution, '02-oauth2')]);

        // It stops for the manual OAuth2 configuration: exit 22.
        $this->queueStatus(alive: false, exit: ['exit_code' => 22, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '02-oauth2', 'status' => 'waiting_manual',
            'message' => 'Google OAuth2 aún no está listo. MOODLE_DB_PASSWORD=supersecreto123'], ['reports\\oauth2-configuracion-manual.txt']);
        $this->queueIntervention('oauth2', [
            'oauth2_manual' => "1. Registre en Google Cloud la URI https://campus.example.edu/admin/oauth2callback.php\nclient_secret=no-debe-salir\n\n"
                ."5. Regrese al asistente y use reintentar/continuar. Si la ejecución\nestaba en segundo plano, ejecute de nuevo\n./INICIAR-SEGUNDO-PLANO.sh.\n",
            'oauth2_validation' => (string) json_encode(['callback_uri' => 'https://campus.example.edu/admin/oauth2callback.php',
                'issues' => ['No existe un servicio Google habilitado.', ['message' => 'Falta mostrarlo en la página de acceso.']]]),
            'oauth2_live' => null,
        ]);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $execution->refresh();
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->status);
        $this->assertSame(ExecutionStepStatus::WAITING_USER, $this->stepStatus($execution, '02-oauth2'));
        $this->assertStringNotContainsString('supersecreto123', (string) json_encode($run->fresh()->evidence));
        $conflict = $execution->conflicts()->sole();
        $this->assertSame(['OAUTH2_CONFIGURATION', ['CONFIRM_COMPLETED']], [$conflict->type, $conflict->details['allowed_decisions']]);
        $this->assertSame('02-oauth2', $conflict->step->step_key);
        $page = $this->getJson(route('projects.executions.events', [$this->project, $execution]))->assertOk();
        $page->assertJsonPath('execution.consolidation.stage', '02-oauth2')
            ->assertJsonPath('execution.consolidation.review_paths.0', 'reports/oauth2-configuracion-manual.txt')
            ->assertJsonPath('execution.conflicts.0.intervention.callback_uri', 'https://campus.example.edu/admin/oauth2callback.php')
            ->assertJsonPath('execution.conflicts.0.intervention.issues', ['No existe un servicio Google habilitado.', 'Falta mostrarlo en la página de acceso.']);
        $this->assertStringContainsString('Registre en Google Cloud', (string) $page->json('execution.conflicts.0.intervention.instructions'));
        // The console steps are for the server's administrator, not for the web user.
        $this->assertStringContainsString('5. Vuelva a esta página y confirme la intervención.', (string) $page->json('execution.conflicts.0.intervention.instructions'));
        $this->assertStringNotContainsString('INICIAR-SEGUNDO-PLANO', (string) $page->json('execution.conflicts.0.intervention.instructions'));
        $this->assertStringContainsString('./INICIAR-SEGUNDO-PLANO.sh', (string) $page->json('execution.conflicts.0.intervention.server_instructions'));
        $this->assertStringNotContainsString('no-debe-salir', (string) json_encode($conflict->details));
        // Waiting is a resting state: the scheduler does not call the server.
        $this->artisan('executions:reconcile-remote-operations')->assertSuccessful();
        $this->assertSame(0, $this->transport->pending());

        // The audited decision on the intervention launches the next run on the same Execution.
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        $this->resolve($execution, $conflict, 'CONFIRM_COMPLETED', 'oauth-done')->assertSessionHasNoErrors();
        $execution->refresh();
        $this->assertSame(ExecutionStatus::RUNNING, $execution->status);
        $second = $execution->remoteOperations()->orderByDesc('id')->first();
        $this->assertSame(['consolidator-run-2', ExecutionStepStatus::RUNNING], [$second->idempotency_key, $this->stepStatus($execution, '02-oauth2')]);
        $this->assertSame('RESOLVED', $conflict->fresh()->status->value);
        // The same decision again changes nothing.
        $this->resolve($execution, $conflict, 'CONFIRM_COMPLETED', 'oauth-done');
        $this->assertSame(2, $execution->remoteOperations()->count());

        // The assistant closes: stage 16 done, closure consolidated and the site package sealed.
        $this->queueStatus(alive: false, exit: ['exit_code' => 0, 'cancel_requested' => false, 'finished_at' => '2026-10-21T13:00:00Z']);
        $this->queueReport(['stage' => 'completed', 'status' => 'completed', 'message' => 'Consolidación verificada y cerrada.'], [],
            ['closure_status' => 'evidence_consolidated', 'courses_verified' => 14, 'total_courses_verified' => 15, 'failed_courses' => 0,
                'sources' => [['id' => 'pregrado'], ['id' => 'posgrado']]], ['package_sha256' => str_repeat('e', 64)], true);
        dispatch_sync(new ReconcileRemoteAgentOperation($second->id));
        $execution->refresh();
        $this->assertSame(ExecutionStatus::REVIEW, $execution->status);
        $this->assertSame(ProjectStatus::REVIEW, $this->project->fresh()->status);
        foreach (array_keys(RemoteConsolidationPreparation::STAGES) as $key) {
            $this->assertSame(ExecutionStepStatus::SUCCESS, $this->stepStatus($execution, $key), $key);
        }
        $verification = $execution->verifications()->sole();
        $this->assertSame(['consolidator-remote-closure', 'evidence_consolidated'], [$verification->key, $verification->details['closure']['closure_status']]);
        $this->assertSame($execution->review_fingerprint, $verification->fingerprint);
        $this->getJson(route('projects.executions.events', [$this->project, $execution]))->assertOk()
            ->assertJsonPath('execution.consolidation.site_package_sha256', str_repeat('e', 64))
            ->assertJsonPath('execution.consolidation.closure.total_courses_verified', 15);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_review_is_confirmed_with_the_closing_reports_after_a_live_check(): void
    {
        $execution = $this->reviewedConsolidation();
        $this->queueLiveReports(str_repeat('e', 64));

        $this->post(route('projects.executions.finalize', [$this->project, $execution]), [], ['Idempotency-Key' => 'finalize-consolidation'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $execution->refresh();
        $this->assertSame(ExecutionStatus::COMPLETED, $execution->status);
        $this->assertSame(ProjectStatus::COMPLETED, $this->project->fresh()->status);
        $this->assertSame(RemoteConsolidationPreparation::ADAPTER_KEY, $execution->completion_summary['adapter']);
        $this->assertSame(4, $execution->artifacts()->count(), 'Los cuatro informes de cierre; la copia integral queda en el destino.');
        $this->assertSame(ExecutionStepStatus::SUCCESS, $this->stepStatus($execution, 'finalization'));
        $json = $execution->artifacts()->where('type', 'JSON_REPORT')->sole();
        $report = json_decode((string) Storage::disk($json->disk)->get($json->path), true);
        $this->assertSame(['REMOTE_CONSOLIDATION', 'campus', str_repeat('e', 64), 'DESTINATION'], [$report['mode'], $report['destination']['profile'],
            $report['site_package']['sha256'], $report['site_package']['location']]);
        $this->assertEqualsCanonicalizing(collect($this->packages)->pluck('sha256')->all(), array_column($report['source_packages'], 'sha256'));
        $this->assertSame('evidence_consolidated', $report['closure']['closure_status']);
        $this->assertSame(0, $this->transport->pending(), 'El destino se lee en vivo solo al iniciar y al cerrar la finalización.');
    }

    public function test_the_site_package_is_backed_up_in_review_verified_and_closed_with_the_execution(): void
    {
        $this->fakeS3Verification();
        $execution = $this->reviewedConsolidation();
        $this->queueLaunch(RemoteConsolidationBackup::COMMAND);
        $this->post(route('projects.executions.consolidation.backup', [$this->project, $execution]))->assertRedirect();
        $upload = $execution->remoteOperations()->where('command_key', RemoteConsolidationBackup::COMMAND)->sole();
        $this->assertSame([str_repeat('e', 64), $execution->uuid], [$upload->evidence['parameters']['sha'], $upload->evidence['parameters']['execution']]);
        $this->getJson(route('projects.executions.events', [$this->project, $execution]))->assertOk()
            ->assertJsonPath('execution.consolidation.backup.state', 'RUNNING')->assertJsonPath('execution.consolidation.can_backup', false);
        // Confirming waits for the backup to end.
        $this->post(route('projects.executions.finalize', [$this->project, $execution]), [], ['Idempotency-Key' => 'finalize-during-backup']);
        $this->assertSame(ExecutionStatus::REVIEW, $execution->fresh()->status);

        $key = 'mwt/'.$this->project->uuid.'/consolidated/'.$execution->uuid.'/'.str_repeat('e', 64).'.zip';
        $this->queueStatus(alive: false, exit: ['exit_code' => 0, 'cancel_requested' => false, 'finished_at' => '2026-10-21T14:00:00Z'],
            command: RemoteConsolidationBackup::COMMAND);
        $this->transport->ok('site-upload-report', ['operation_uuid' => $upload->operation_uuid, 'result_base64' => base64_encode((string) json_encode(
            ['bucket' => 'kevin-moodle-backups-2026', 'region' => 'us-east-2', 'key' => $key, 'sha256' => str_repeat('e', 64), 'size' => 900_000_000]))]);
        $this->transport->ok('copias-release', ['destination' => 'campus', 'released' => 2, 'freed_bytes' => 8192]);
        dispatch_sync(new ReconcileRemoteAgentOperation($upload->id));

        $backup = $execution->artifacts()->where('category', 'FULL_BACKUP')->sole();
        $this->assertSame(['REFERENCE', 's3', 'kevin-moodle-backups-2026/'.$key, str_repeat('e', 64)], [$backup->storage_mode, $backup->disk, $backup->path, $backup->sha256]);
        $this->assertSame(['kevin-moodle-backups-2026/'.$key], $this->verifiedObjects);
        $this->getJson(route('projects.executions.events', [$this->project, $execution]))->assertOk()
            ->assertJsonPath('execution.consolidation.backup.state', 'SUCCEEDED')->assertJsonPath('execution.consolidation.backup.released', 2)
            ->assertJsonPath('execution.consolidation.can_backup', false);
        $this->assertSame(ExecutionStatus::REVIEW, $execution->fresh()->status);

        $this->queueLiveReports(str_repeat('e', 64));
        $this->post(route('projects.executions.finalize', [$this->project, $execution]), [], ['Idempotency-Key' => 'finalize-with-backup'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(ExecutionStatus::COMPLETED, $execution->fresh()->status);
        $this->assertSame(5, $execution->artifacts()->count(), 'La referencia S3 del respaldo y los cuatro informes de cierre.');
        $json = $execution->artifacts()->where('type', 'JSON_REPORT')->sole();
        $report = json_decode((string) Storage::disk($json->disk)->get($json->path), true);
        $this->assertSame([$key, 'ADMINISTRATOR'], [$report['site_package']['backup']['key'], $report['site_package']['backup']['retention']]);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_failed_backup_can_be_taken_again(): void
    {
        $this->fakeS3Verification();
        $execution = $this->reviewedConsolidation();
        $this->queueLaunch(RemoteConsolidationBackup::COMMAND);
        $this->post(route('projects.executions.consolidation.backup', [$this->project, $execution]))->assertRedirect();
        $upload = $execution->remoteOperations()->where('command_key', RemoteConsolidationBackup::COMMAND)->sole();
        $this->queueStatus(alive: false, exit: ['exit_code' => 74, 'cancel_requested' => false, 'finished_at' => '2026-10-21T14:00:00Z'],
            command: RemoteConsolidationBackup::COMMAND);
        dispatch_sync(new ReconcileRemoteAgentOperation($upload->id));

        $this->assertSame(0, $execution->artifacts()->count());
        $this->getJson(route('projects.executions.events', [$this->project, $execution]))->assertOk()
            ->assertJsonPath('execution.consolidation.backup.state', 'FAILED')->assertJsonPath('execution.consolidation.can_backup', true);
        $this->queueLaunch(RemoteConsolidationBackup::COMMAND);
        $this->post(route('projects.executions.consolidation.backup', [$this->project, $execution]))->assertRedirect();
        $this->assertSame('consolidator-site-upload-2', $execution->remoteOperations()->where('command_key', RemoteConsolidationBackup::COMMAND)
            ->orderByDesc('id')->first()->idempotency_key);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_destination_that_changed_after_review_is_never_confirmed(): void
    {
        $execution = $this->reviewedConsolidation();
        $this->queueLiveReports(str_repeat('f', 64));

        $this->post(route('projects.executions.finalize', [$this->project, $execution]), [], ['Idempotency-Key' => 'finalize-changed']);

        $this->assertNotSame(ExecutionStatus::COMPLETED, $execution->fresh()->status);
        $this->assertSame(0, $execution->artifacts()->where('type', 'FINAL_SUMMARY')->count());
    }

    public function test_failed_pilot_diagnostic_can_be_refreshed_without_advancing_or_hiding_incomplete_cleanup(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $state = ['stage' => '09-aplicar-piloto', 'status' => 'blocked', 'message' => 'La restauración falló y fue revertida.'];
        $this->queueReport($state, written: true);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $version = $conflict->version;
        $diagnostic = ['primary_error' => 'Class "backup_nested_element" not found', 'primary_error_class' => 'Error',
            'safe_to_retry' => false, 'course_cleanup' => 'failed: Class missing', 'temp_cleanup' => 'ok',
            'primary_exception' => ['chain' => [['file' => '[moodle]/theme/degrade/backup/moodle2/backup_theme_degrade_plugin.class.php', 'line' => 34]]],
            'unapproved_private_field' => 'must-not-be-stored'];
        $this->transport->ok('consolidator-report', ['write_locked' => true, 'assistant_state_base64' => base64_encode(json_encode($state)),
            'restore_diagnostic_base64' => base64_encode(json_encode($diagnostic)), 'observed_at' => now()->toIso8601String()]);
        $this->post(route('projects.executions.consolidation.diagnostic', [$this->project, $execution]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $this->assertSame(1, $execution->remoteOperations()->count());
        $conflict->refresh();
        $this->assertSame($version + 1, $conflict->version);
        $this->assertTrue($conflict->details['automatic_restore_recovery']);
        $this->assertStringContainsString('limpieza quedó incompleta', $conflict->details['message']);
        $this->assertSame($state['message'], $conflict->details['original_message']);
        $detail = app(ExecutionPresenter::class)->execution($execution->fresh())['failure'];
        $this->assertSame('RESTORE_DEPENDENCY_MISSING', $detail['code']);
        $this->assertStringNotContainsString('must-not-be-stored', json_encode($run->fresh()->evidence));
        $this->assertDatabaseHas('audit_logs', ['action' => 'CONSOLIDATION_FAILURE_REFRESHED', 'execution_id' => $execution->id]);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_large_batch_state_can_be_refreshed_without_resuming_or_losing_the_intervention(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-11-26T01:00:00Z']);
        $this->transport->ok('consolidator-report', ['write_locked' => true, 'assistant_state_base64' => 'too_large']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $version = $conflict->version;
        $this->queueReport(['stage' => '13-aplicar-lote', 'status' => 'waiting_manual', 'message' => 'Hay cursos pendientes.']);
        $this->post(route('projects.executions.consolidation.diagnostic', [$this->project, $execution]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $this->assertSame(1, $execution->remoteOperations()->count());
        $this->assertSame('13-aplicar-lote', $run->fresh()->evidence['consolidator']['state']['stage']);
        $this->assertSame($version + 1, $conflict->fresh()->version);
        $this->assertSame('13-aplicar-lote', $conflict->fresh()->details['stage']);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_blocked_stage_waits_for_the_administrator_and_continues_on_the_same_execution(): void
    {
        [$execution, $run] = $this->startExecution();
        // Blocked on a configuration decision (exit 20): the assistant keeps its checkpoints.
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '05b-readiness', 'status' => 'blocked',
            'message' => 'V8_READINESS_INPUT_MISSING: exports/phase4/plan_summary.json']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $execution->refresh();
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->status);
        $this->assertSame(ExecutionStepStatus::WAITING_USER, $this->stepStatus($execution, '05b-readiness'));
        $conflict = $execution->conflicts()->sole();
        $this->assertSame(['CONSOLIDATOR_INTERVENTION', ['CONFIRM_COMPLETED']], [$conflict->type, $conflict->details['allowed_decisions']]);

        // Once the administrator set the policy, Continue resumes the assistant.
        $this->transport->ok('copias-list', ['write_locked' => true, 'packages' => []]);
        $this->queueLaunch();
        $this->resolve($execution, $conflict, 'CONFIRM_COMPLETED', 'theme-set')->assertSessionHasNoErrors();
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame('consolidator-run-2', $execution->remoteOperations()->orderByDesc('id')->value('idempotency_key'));
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_failed_consolidation_gets_a_new_attempt_that_continues_on_the_written_destination(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 74, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '06-aplicar-usuarios', 'status' => 'failed', 'message' => 'Fallo inesperado del runtime.'], written: true);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $execution->refresh();
        $this->assertSame(ExecutionStatus::FAILED, $execution->status);
        $this->getJson(route('projects.executions.events', [$this->project, $execution]))->assertOk()
            ->assertJsonPath('execution.consolidation.can_retry', true);
        // The destination now holds this consolidation's writes.
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destination_copias']['campus'] = ['write_locked' => true, 'packages' => []];
        $this->server->update(['metadata' => $metadata]);
        $url = route('projects.executions.consolidation.retry', [$this->project, $execution]);
        $this->postJson($url, ['configuration_version' => 1], ['Idempotency-Key' => 'consolidation-retry-stale-version'])->assertJsonValidationErrors('configuration_version');

        $this->transport->ok('copias-list', ['write_locked' => true, 'packages' => []]);
        $this->queueLaunch();
        $this->postJson($url, ['configuration_version' => 2], ['Idempotency-Key' => 'consolidation-retry-first-attempt'])->assertCreated();
        $retry = $this->project->executions()->where('id', '!=', $execution->id)->sole();
        $this->assertSame([$execution->id, ExecutionStatus::RUNNING], [$retry->retried_from_execution_id, $retry->status]);
        $this->assertSame(1, $retry->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)->count());
        $this->assertSame(ExecutionStatus::FAILED, $execution->fresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'CONSOLIDATION_RETRY_APPROVED')->count());
        // The same request again, and an older attempt, add nothing.
        $this->postJson($url, ['configuration_version' => 2], ['Idempotency-Key' => 'consolidation-retry-first-attempt'])->assertOk();
        $this->postJson($url, ['configuration_version' => 2], ['Idempotency-Key' => 'consolidation-retry-second-attempt'])->assertJsonValidationErrors('execution');
        $this->assertSame(2, $this->project->executions()->count());
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_waiting_consolidation_is_cancelled_without_calling_the_server(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 22, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '04-identidades', 'status' => 'waiting_manual', 'message' => 'V8_IDENTITY_REVIEW_REQUIRED']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $this->assertSame('IDENTITY_BLOCKERS', $execution->conflicts()->sole()->type);

        $this->post(route('projects.executions.cancel', [$this->project, $execution]), [], ['Idempotency-Key' => 'cancel-waiting'])->assertRedirect();
        $this->assertSame(ExecutionStatus::CANCELLED, $execution->fresh()->status);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_rejected_start_reports_integrity_failure_without_waiting_for_a_process_report(): void
    {
        $this->confirm();
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->transport->error('launch', 'engine_modified');
        $this->postJson(route('projects.executions.store', $this->project), ['configuration_version' => 2],
            ['Idempotency-Key' => 'integrity-rejection-start'])->assertCreated();
        $execution = $this->project->executions()->sole();
        $run = $execution->remoteOperations()->sole();
        $this->assertSame(RemoteCommunicationState::TERMINATED, $run->communication_state);
        $this->assertSame(RemoteFunctionalState::FAILED, $run->functional_state);
        $this->assertNull($run->process_id);
        app(RemoteConsolidationWorkflow::class)->advance($run);
        $this->assertSame(ExecutionStatus::FAILED, $execution->fresh()->status);
        $this->assertStringContainsString('manifiesto de integridad', $execution->events()->where('type', 'consolidator.failed')->sole()->message);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_plugins_are_revalidated_or_approved_through_the_typed_intervention(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->stopAtPlugins($run, 'PLUGIN_TECHNICAL_VALIDATION_FAILED');
        $conflict = $execution->conflicts()->sole();
        $this->assertSame(['PLUGIN_INTERVENTION', ['CONFIRM_COMPLETED']], [$conflict->type, $conflict->details['allowed_decisions']]);
        $this->assertSame([['component' => 'mod_vpl', 'display_name' => 'VPL', 'observed_state' => 'missing']], $conflict->details['needs']);
        // Accepting is not offered until the assistant is ready for approval.
        $this->resolve($execution, $conflict, 'ACCEPT', 'too-early')->assertSessionHasErrors('decision');

        // Revalidating relaunches the assistant, which stops again, now ready for approval.
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        $this->resolve($execution, $conflict, 'CONFIRM_COMPLETED', 'revalidate');
        $second = $execution->remoteOperations()->orderByDesc('id')->first();
        $this->stopAtPlugins($second, 'READY_FOR_APPROVAL');
        $ready = $execution->conflicts()->where('status', 'OPEN')->sole();
        $this->assertSame(['ACCEPT', 'CONFIRM_COMPLETED'], $ready->details['allowed_decisions']);
        $this->assertSame(['mod_vpl'], $ready->details['new_plugins']);

        // Approving runs the sealed approval on the destination, then the next run.
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::APPROVE_COMMAND);
        $this->resolve($execution, $ready, 'ACCEPT', 'approve');
        $approval = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::APPROVE_COMMAND)->sole();
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame(1, $execution->events()->where('type', 'consolidator.plugins_approval_requested')->count());

        $this->queueStatus(alive: false, exit: ['exit_code' => 0, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:30:00Z'],
            command: RemoteConsolidationWorkflow::APPROVE_COMMAND);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        dispatch_sync(new ReconcileRemoteAgentOperation($approval->id));
        $third = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)->orderByDesc('id')->first();
        $this->assertSame(['consolidator-run-3', ExecutionStatus::RUNNING], [$third->idempotency_key, $execution->fresh()->status]);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_lock_that_asks_for_no_plugin_continues_without_plugins_from_the_web(): void
    {
        [$execution, $run] = $this->startExecution();
        // Consolidator rc12: the pins no longer match the image although nothing is installed.
        $this->queueStatus(alive: false, exit: ['exit_code' => 22, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '03-plugins', 'status' => 'WAITING_USER_ACTION', 'message' => 'PLUGIN_INTERVENTION_PENDING: instalación y revisión de plugins.']);
        $this->queueIntervention('plugins', [
            'plugin_needs' => (string) json_encode(['original_compatibility_needs' => []]),
            'plugin_diff' => null,
            'plugin_technical' => (string) json_encode(['issues' => ['PLUGIN_TECHNICAL_VALIDATION_FAILED: destino, URL o pins inconsistentes.']]),
            'plugin_checkpoint' => (string) json_encode(['status' => 'PLUGIN_INTERVENTION_APPROVED']),
            'plugin_lock' => (string) json_encode(['lock_status' => 'ARTIFACTS_VERIFIED_PENDING_STAGING', 'compatibility_needs_sha256' => str_repeat('d', 64),
                'plugins' => [], 'unknown_plugins' => []]),
        ]);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $this->assertSame(['CONTINUE_WITHOUT_PLUGINS', 'CONFIRM_COMPLETED'], $conflict->details['allowed_decisions']);
        $this->getJson(route('projects.executions.events', [$this->project, $execution]))->assertOk()
            ->assertJsonPath('execution.conflicts.0.intervention.plugins_none', true);

        // The destination seals the empty lock, then the next run continues.
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::NONE_COMMAND);
        $this->resolve($execution, $conflict, 'CONTINUE_WITHOUT_PLUGINS', 'no-plugins')->assertSessionHasNoErrors();
        $sealing = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::NONE_COMMAND)->sole();
        $this->assertSame(1, AuditLog::query()->where('action', 'CONSOLIDATOR_PLUGINS_NONE_ACCEPTED')->count());
        $this->queueStatus(alive: false, exit: ['exit_code' => 0, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:30:00Z'],
            command: RemoteConsolidationWorkflow::NONE_COMMAND);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        dispatch_sync(new ReconcileRemoteAgentOperation($sealing->id));
        $this->assertSame(['consolidator-run-2', ExecutionStatus::RUNNING], [
            $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)->orderByDesc('id')->value('idempotency_key'),
            $execution->fresh()->status]);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_the_fuzzy_identity_review_is_decided_in_the_platform_and_applied_by_the_consolidator(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '05b-readiness', 'status' => 'WAITING_USER_ACTION',
            'message' => 'V8_IDENTITY_REVIEW_REQUIRED: IDENTITY_REVIEW_PREPARED; WAITING_USER_ACTION.']);
        $account = fn (string $source, string $id, string $name, string $email): array => ['source' => $source, 'user_id' => $id,
            'canonical_id' => 'CAN-'.$source.'-'.$id, 'name' => $name, 'email' => $email, 'google' => 'none', 'members' => [$source.':'.$id],
            // Agent 1.14: each member's existing username; a malformed key never reaches the page.
            'accounts' => [['key' => $source.':'.$id, 'name' => $name, 'email' => $email, 'username' => 'u'.$id, 'document' => '…1234'],
                ['key' => '../etc:1', 'username' => 'root']]];
        $this->transport->ok('identity-candidates', ['total' => 2, 'offset' => 0, 'candidates' => [
            ['group' => 'FUZZ-0001', 'type' => 'POSSIBLE_IDENTITY_MATCH', 'confidence' => 'high', 'name_similarity' => '0.96', 'email_similarity' => '0.80',
                'a' => $account('pregrado', '12', 'Ana María Pérez', 'ana.perez@ufps.edu.co'), 'b' => $account('posgrado', '7', 'Ana Maria Perez', 'anaperez@gmail.com')],
            ['group' => 'FUZZ-0002', 'type' => 'POSSIBLE_IDENTITY_MATCH', 'confidence' => 'low',
                'a' => $account('pregrado', '30', 'Luis Gómez', 'lgomez@ufps.edu.co'), 'b' => $account('posgrado', '31', 'Luis Gomes', 'luisg@gmail.com')],
        ]]);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $this->assertSame(['IDENTITY_REVIEW', ['APPLY_ANSWERS', 'CONFIRM_COMPLETED']], [$conflict->type, $conflict->details['allowed_decisions']]);
        $this->assertSame(['FUZZ-0001', 'FUZZ-0002'], array_column($conflict->details['candidates'], 'group'));
        // jsonb stores keys by length, then bytes: document before username.
        $this->assertSame([['key' => 'pregrado:12', 'name' => 'Ana María Pérez', 'email' => 'ana.perez@ufps.edu.co', 'document' => '…1234', 'username' => 'u12']],
            $conflict->details['candidates'][0]['a']['accounts']);
        // The personal data reaches the administrator's review only, never the events.
        $this->assertStringNotContainsString('ana.perez@ufps.edu.co', (string) json_encode($execution->events()->get()));

        $url = route('projects.executions.conflicts.answers', [$this->project, $execution, $conflict->id]);
        $merge = ['group' => 'FUZZ-0001', 'resolution' => 'MERGE', 'justification' => 'Misma persona: cédula y nombre.',
            'canonical_target' => 'pregrado:12', 'canonical_email' => 'Ana.Perez@ufps.edu.co', 'canonical_username' => 'ana.perez', 'oauth_policy' => 'canonical_account'];
        $separate = ['group' => 'FUZZ-0002', 'resolution' => 'KEEP_SEPARATE', 'justification' => 'Personas distintas.'];
        $key = ['Idempotency-Key' => 'consolidation-identity-review-answers'];
        $this->postJson($url, ['conflict_version' => 1, 'decisions' => [$merge]], $key)->assertJsonValidationErrors('decisions');
        $this->postJson($url, ['conflict_version' => 1, 'decisions' => [[...$merge, 'canonical_target' => 'otro:99'], $separate]], $key)
            ->assertJsonValidationErrors('decisions.0.canonical_target');

        $this->transport->ok('identity-review-submit', ['destination' => 'campus', 'decided' => 2]);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::IDENTITY_COMMAND);
        $this->postJson($url, ['conflict_version' => 1, 'decisions' => [$merge, $separate]], $key)->assertSuccessful();
        $submit = collect($this->transport->scripts)->first(fn (string $script): bool => str_contains($script, "'identity-review-submit'"));
        preg_match_all("/'([A-Za-z0-9_-]{1,160})'/", substr((string) $submit, (int) strpos((string) $submit, "'campus'") + 8), $chunks);
        $sent = json_decode((string) base64_decode(strtr(implode('', $chunks[1]), '-_', '+/')), true);
        $this->assertSame(['ana.perez@ufps.edu.co', 'KEEP_SEPARATE'], [$sent['decisions'][0]['canonical_email'], $sent['decisions'][1]['resolution']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $sent['decision_timestamp_utc']);
        $this->assertSame('RESOLVED', $conflict->fresh()->status->value);
        $this->assertSame(2, count($conflict->fresh()->details['answers']['decisions']));
        // The page keeps confirming what was answered, without the personal data.
        $summary = RemoteConsolidationInterventions::present($conflict->fresh()->details)['answer_summary'];
        $this->assertSame([1, 1, 0], [$summary['merge'], $summary['keep_separate'], $summary['ignore']]);
        $this->assertStringNotContainsString('ana.perez', (string) json_encode($summary));
        $apply = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::IDENTITY_COMMAND)->sole();

        $this->queueStatus(alive: false, exit: ['exit_code' => 0, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:30:00Z'],
            command: RemoteConsolidationWorkflow::IDENTITY_COMMAND);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        dispatch_sync(new ReconcileRemoteAgentOperation($apply->id));
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame('consolidator-run-2', $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)
            ->orderByDesc('id')->value('idempotency_key'));
        $this->assertSame(0, $this->transport->pending());

        // 2026-10-24: the next stop (themes) reached the page only after a manual reload. Its
        // conflict is announced with its own event, so the tracking poll brings the new form.
        $resolved = (int) $execution->events()->where('type', 'conflict.resolved')->value('sequence');
        $next = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)->orderByDesc('id')->firstOrFail();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-10-21T13:00:00Z']);
        $this->queueReport(['stage' => '05b-readiness', 'status' => 'blocked', 'message' => 'V8_THEME_SELECTION_REQUIRED: defina global_theme_selection.']);
        $this->transport->ok('theme-options', ['themes' => ['boost'], 'selected' => '', 'default' => 'boost', 'legacy_sources' => [], 'legacy_accepted' => false]);
        dispatch_sync(new ReconcileRemoteAgentOperation($next->id));
        $theme = $execution->conflicts()->where('status', 'OPEN')->sole();
        // Every conflict announces itself once, after the stop that opened it (events() is ordered ascending).
        $opened = $execution->events()->where('type', 'consolidator.intervention_opened')->get();
        $this->assertSame([[$conflict->key, 'IDENTITY_REVIEW'], [$theme->key, 'THEME_SELECTION']],
            $opened->map(fn ($event): array => [$event->payload['conflict_key'], $event->payload['conflict_type']])->all());
        $this->assertGreaterThan($execution->events()->where('type', 'consolidator.waiting_user_action')->max('sequence'), $opened->last()->sequence);
        $poll = $this->getJson(route('projects.executions.events', [$this->project, $execution]).'?after='.$resolved)->assertOk();
        $this->assertSame('WAITING_USER_ACTION', $poll->json('execution.status'));
        // The presenter lists the conflicts in the order they were opened (id ascending).
        $this->assertSame([[$conflict->id, 'RESOLVED'], [$theme->id, 'OPEN']],
            array_map(fn (array $item): array => [$item['id'], $item['status']], $poll->json('execution.conflicts')));
        $this->assertContains('consolidator.intervention_opened', array_column($poll->json('events'), 'type'));
    }

    public function test_the_global_theme_is_chosen_in_the_platform_and_a_rejected_answer_opens_the_intervention_again(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '05b-readiness', 'status' => 'blocked',
            'message' => 'V8_THEME_SELECTION_REQUIRED: defina global_theme_selection; selection_source se registrará como config.']);
        $this->transport->ok('theme-options', ['themes' => ['boost', 'classic'], 'selected' => '', 'default' => 'boost',
            'legacy_sources' => [], 'legacy_accepted' => false, 'profile_source' => '',
            'profiles' => [['source' => 'pregrado', 'theme' => 'classic', 'settings' => 3, 'skipped' => 2, 'scss' => true],
                ['source' => 'posgrado', 'theme' => 'classic', 'settings' => 0, 'skipped' => 1, 'scss' => false],
                ['source' => '../x', 'theme' => 'classic', 'settings' => 9, 'skipped' => 0, 'scss' => true]]]);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $this->assertSame(['THEME_SELECTION', ['boost', 'classic'], 'boost'], [$conflict->type, $conflict->details['themes'], $conflict->details['theme_default']]);
        // Only well-formed sources reach the page, as counts.
        $this->assertSame(['pregrado', 'posgrado'], array_column($conflict->details['theme_profiles'], 'source'));
        $url = route('projects.executions.conflicts.answers', [$this->project, $execution, $conflict->id]);
        $this->postJson($url, ['conflict_version' => 1, 'theme' => 'moove'], ['Idempotency-Key' => 'consolidation-theme-unknown'])
            ->assertJsonValidationErrors('theme');

        // The destination rejects it: the Execution keeps waiting with the same intervention open again.
        $this->transport->error('theme-policy-set', 'destination_already_written');
        $this->postJson($url, ['conflict_version' => 1, 'theme' => 'boost'], ['Idempotency-Key' => 'consolidation-theme-first'])->assertSuccessful();
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $again = $execution->conflicts()->where('status', 'OPEN')->sole();
        $this->assertSame('THEME_SELECTION', $again->type);
        $this->assertStringContainsString('destination_already_written', (string) $again->details['message']);
        $this->assertArrayNotHasKey('answers', $again->details);
        // The reopened intervention is announced too, after the rejection, so the page shows its form.
        $this->assertSame([$conflict->key, $again->key], $execution->events()->where('type', 'consolidator.intervention_opened')->get()
            ->map(fn ($event): string => $event->payload['conflict_key'])->all());
        $this->assertGreaterThan($execution->events()->where('type', 'consolidator.continue_blocked')->value('sequence'),
            $execution->events()->where('type', 'consolidator.intervention_opened')->max('sequence'));

        $answersUrl = route('projects.executions.conflicts.answers', [$this->project, $execution, $again->id]);
        // A customization comes only from a source that brings some for the chosen theme.
        foreach (['posgrado', 'otro'] as $invalid) {
            $this->postJson($answersUrl, ['conflict_version' => 1, 'theme' => 'classic', 'profile_source' => $invalid],
                ['Idempotency-Key' => 'consolidation-theme-'.$invalid])->assertJsonValidationErrors('profile_source');
        }
        $this->postJson($answersUrl, ['conflict_version' => 1, 'theme' => 'boost', 'profile_source' => 'pregrado'],
            ['Idempotency-Key' => 'consolidation-theme-boost'])->assertJsonValidationErrors('profile_source');
        $this->transport->ok('theme-policy-set', ['destination' => 'campus', 'theme' => 'classic', 'legacy_accepted' => false, 'profile_source' => 'pregrado']);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        $this->postJson($answersUrl, ['conflict_version' => 1, 'theme' => 'classic', 'profile_source' => 'pregrado'],
            ['Idempotency-Key' => 'consolidation-theme-second'])->assertSuccessful();
        $this->assertStringContainsString("'theme-policy-set' 'campus' 'classic' '0' 'pregrado'", implode("\n", $this->transport->scripts));
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_the_category_map_is_drawn_in_the_platform_checked_and_written_on_the_destination(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 22, 'cancel_requested' => false, 'finished_at' => '2026-10-25T12:00:00Z']);
        $this->queueReport(['stage' => '05a-mapa-categorias', 'status' => 'waiting_manual',
            'message' => 'V8_CATEGORY_MAP_REQUIRED: CATEGORY_MAP_PROPOSAL_READY; WAITING_USER_ACTION. Revise exports/category-map/proposal.json.']);
        $sha = str_repeat('c', 64);
        $category = fn (string $source, int $id, string $name): array => ['k' => 'c', 'source' => $source, 'id' => $id, 'parent_id' => 0, 'name' => $name,
            'depth' => 1, 'course_count' => 1, 'courses' => [['id' => $id * 10, 'shortname' => 'ING-101', 'fullname' => 'Ingeniería I']]];
        // Two pages: the header and the existing category first, then the rest.
        $this->transport->ok('category-map-proposal', ['total' => 4, 'offset' => 0, 'next' => 2, 'header' => ['proposal_sha256' => $sha,
            'sources' => [['source' => 'posgrado', 'alias' => 'POS', 'name' => 'Posgrado'], ['source' => 'pregrado', 'alias' => 'PRE', 'name' => 'Pregrado']],
            'pilot' => ['source' => 'posgrado', 'source_category_id' => 7, 'shortname' => 'ING-101'], 'issues' => []],
            'items' => [['k' => 'e', 'id' => 1, 'parent_id' => 0, 'name' => 'Categoría 1', 'depth' => 1, 'course_count' => 0], $category('posgrado', 7, 'Ingeniería')]]);
        $this->transport->ok('category-map-proposal', ['total' => 4, 'offset' => 2, 'next' => 4, 'header' => null,
            'items' => [$category('pregrado', 2, 'Ingenieria'), ['k' => 's', 'kind' => 'same', 'score' => 1, 'a' => ['source' => 'posgrado', 'id' => 7],
                'b' => ['source' => 'pregrado', 'id' => 2]]]]);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $this->assertSame(['CATEGORY_MAP', true, 2, 1, ['APPLY_ANSWERS', 'CONFIRM_COMPLETED']], [$conflict->type, $conflict->details['map_complete'],
            count($conflict->details['categories']), count($conflict->details['suggestions']), $conflict->details['allowed_decisions']]);
        $this->assertSame(ExecutionStepStatus::WAITING_USER, $this->stepStatus($execution, '05a-mapa-categorias'));

        $url = route('projects.executions.conflicts.answers', [$this->project, $execution, $conflict->id]);
        $nodes = [['key' => 'ING', 'name' => 'Ingeniería', 'parent' => '@top']];
        $assignments = [['source' => 'posgrado', 'source_category_id' => 7, 'node' => 'ING'], ['source' => 'pregrado', 'source_category_id' => 2, 'node' => 'ING']];
        // A map that leaves a source category without destination is refused before anything travels.
        $this->postJson($url, ['conflict_version' => 1, 'nodes' => $nodes, 'assignments' => [$assignments[0]], 'confirm' => true],
            ['Idempotency-Key' => 'category-map-unmapped'])->assertJsonValidationErrors('category_map');
        // A new category beside the existing «Categoría 1» with its name is refused too.
        $this->postJson($url, ['conflict_version' => 1, 'nodes' => [['key' => 'ING', 'name' => 'categoría 1', 'parent' => '@top']],
            'assignments' => $assignments, 'confirm' => true], ['Idempotency-Key' => 'category-map-homonym'])->assertJsonValidationErrors('category_map');

        $this->transport->ok('category-map-submit', ['destination' => 'campus', 'received' => 1, 'total' => 1,
            'written' => ['nodes' => 1, 'assignments' => 2, 'sha256' => str_repeat('d', 64)]]);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        $this->postJson($url, ['conflict_version' => 1, 'nodes' => $nodes, 'assignments' => $assignments, 'confirm' => true,
            'operations' => ['Unir «Ingenieria» con «Ingeniería»']], ['Idempotency-Key' => 'category-map-valid'])->assertSuccessful();
        $submit = collect($this->transport->scripts)->first(fn (string $script): bool => str_contains($script, "'category-map-submit'"));
        $this->assertStringContainsString("'category-map-submit' 'campus' ", (string) $submit);
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $audit = AuditLog::query()->where('action', 'CATEGORY_MAP_SUBMITTED')->sole();
        $this->assertSame([$sha, str_repeat('d', 64), 1, 2, ['Unir «Ingenieria» con «Ingeniería»']], [$audit->payload['proposal_sha256'],
            $audit->payload['category_map_sha256'], $audit->payload['categories'], $audit->payload['assignments'], $audit->payload['operations']]);
        $this->assertSame(['categories' => 1, 'merged' => 1], array_intersect_key(
            RemoteConsolidationInterventions::present($conflict->fresh()->details)['answer_summary'], ['categories' => 0, 'merged' => 0]));
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_plugin_outside_the_catalog_is_inspected_and_added_from_the_platform(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 22, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '03-plugins', 'status' => 'WAITING_USER_ACTION', 'message' => 'PLUGIN_INTERVENTION_PENDING: instalación y revisión de plugins.']);
        $this->queueIntervention('plugins', [...$this->pluginDocuments('PLUGIN_TECHNICAL_VALIDATION_FAILED'),
            'plugin_lock' => (string) json_encode(['lock_status' => 'DISCOVERY_REQUIRED', 'plugins' => [], 'unknown_plugins' => [['component' => 'mod_vpl']]])]);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $this->assertSame([['mod_vpl'], ['APPLY_ANSWERS', 'CONFIRM_COMPLETED']], [$conflict->details['unknown'], $conflict->details['allowed_decisions']]);

        $inspect = route('projects.executions.conflicts.plugin-inspect', [$this->project, $execution, $conflict->id]);
        $commit = str_repeat('a1', 20);
        $this->post($inspect, ['component' => 'mod_vpl', 'repository' => 'https://gitlab.com/x/vpl.git', 'commit' => $commit])->assertSessionHasErrors('repository');
        $this->post($inspect, ['component' => 'mod_quiz', 'repository' => 'https://github.com/jcrodriguez-dis/moodle-mod_vpl.git', 'commit' => $commit])
            ->assertSessionHasErrors('component');
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::INSPECT_COMMAND);
        $this->post($inspect, ['component' => 'mod_vpl', 'repository' => 'https://github.com/jcrodriguez-dis/moodle-mod_vpl.git', 'commit' => $commit])
            ->assertSessionHasNoErrors();
        $inspection = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::INSPECT_COMMAND)->sole();
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status, 'La inspección no mueve la Ejecución.');
        $this->assertSame('RUNNING', $conflict->fresh()->details['inspections']['mod_vpl']['state']);

        $this->queueStatus(alive: false, exit: ['exit_code' => 0, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:10:00Z'],
            command: RemoteConsolidationWorkflow::INSPECT_COMMAND);
        $entry = ['repository' => 'https://github.com/jcrodriguez-dis/moodle-mod_vpl.git', 'commit' => $commit, 'version' => 2026050100, 'requires' => 2024100700,
            'release' => '4.4.1', 'path' => 'public/mod/vpl', 'tree_sha256' => str_repeat('c', 64), 'dependencies' => []];
        $this->transport->ok('plugin-proposal', ['destination' => 'campus', 'component' => 'mod_vpl',
            'proposal_base64' => base64_encode((string) json_encode(['component' => 'mod_vpl', 'entry' => $entry]))]);
        dispatch_sync(new ReconcileRemoteAgentOperation($inspection->id));
        $details = $conflict->fresh()->details;
        $this->assertSame(['SUCCEEDED', 2026050100, 'public/mod/vpl'], [$details['inspections']['mod_vpl']['state'],
            $details['proposals']['mod_vpl']['version'], $details['proposals']['mod_vpl']['path']]);

        // Confirmed, the proposal enters the catalog on the destination and the plugin stage is revalidated.
        $answers = route('projects.executions.conflicts.answers', [$this->project, $execution, $conflict->id]);
        $this->postJson($answers, ['conflict_version' => 1, 'promote' => ['mod_vpl']], ['Idempotency-Key' => 'consolidation-plugin-promote-unconfirmed'])
            ->assertJsonValidationErrors('confirm');
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::PROMOTE_COMMAND);
        $this->postJson($answers, ['conflict_version' => 1, 'promote' => ['mod_vpl'], 'confirm' => true], ['Idempotency-Key' => 'consolidation-plugin-promote'])
            ->assertSuccessful();
        $promote = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::PROMOTE_COMMAND)->sole();
        $this->assertStringContainsString("'components=mod_vpl'", (string) collect($this->transport->scripts)
            ->first(fn (string $script): bool => str_contains($script, RemoteConsolidationWorkflow::PROMOTE_COMMAND)));
        $this->queueStatus(alive: false, exit: ['exit_code' => 0, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:20:00Z'],
            command: RemoteConsolidationWorkflow::PROMOTE_COMMAND);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        dispatch_sync(new ReconcileRemoteAgentOperation($promote->id));
        $this->assertSame(['consolidator-run-2', ExecutionStatus::RUNNING], [
            $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::COMMAND)->orderByDesc('id')->value('idempotency_key'),
            $execution->fresh()->status]);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_plugins_needed_by_the_sources_never_offer_continuing_without_them(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->stopAtPlugins($run, 'PLUGIN_TECHNICAL_VALIDATION_FAILED');
        $conflict = $execution->conflicts()->sole();
        $this->assertSame(['CONFIRM_COMPLETED'], $conflict->details['allowed_decisions']);
        $this->resolve($execution, $conflict, 'CONTINUE_WITHOUT_PLUGINS', 'not-offered')->assertSessionHasErrors('decision');
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_failed_plugin_approval_waits_again_with_a_new_intervention(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->stopAtPlugins($run, 'READY_FOR_APPROVAL');
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::APPROVE_COMMAND);
        $this->resolve($execution, $execution->conflicts()->sole(), 'ACCEPT', 'approve');
        $approval = $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::APPROVE_COMMAND)->sole();

        $this->queueStatus(alive: false, exit: ['exit_code' => 61, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:30:00Z'],
            command: RemoteConsolidationWorkflow::APPROVE_COMMAND);
        $this->queueIntervention('plugins', $this->pluginDocuments('READY_FOR_APPROVAL'));
        dispatch_sync(new ReconcileRemoteAgentOperation($approval->id));
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $open = $execution->conflicts()->where('status', 'OPEN')->sole();
        $this->assertSame('PLUGIN_INTERVENTION', $open->type);
        $this->assertStringContainsString('código 61', (string) $open->details['message']);
        $this->assertSame(0, $this->transport->pending());
    }

    /** The platform's own S3 check of a backup, recorded instead of calling AWS. */
    private function fakeS3Verification(): void
    {
        config(['toolkit.remote.package_bucket' => 'kevin-moodle-backups-2026', 'toolkit.remote.package_region' => 'us-east-2']);
        $verified = &$this->verifiedObjects;
        $this->app->instance(RemotePackageObjects::class, new class(app(S3ClientFactory::class), $verified) extends RemotePackageObjects
        {
            /** @param list<string> $verified */
            public function __construct(S3ClientFactory $clients, private array &$verified)
            {
                parent::__construct($clients);
            }

            public function verifyPackage(string $region, string $bucket, string $key, string $sha256, int $size): array
            {
                $this->verified[] = $bucket.'/'.$key;

                return ['size' => $size, 'checksum_verification' => 'S3_COMPOSITE_SHA256'];
            }
        });
    }

    /** A consolidation the assistant closed in a single run, now in REVIEW. */
    private function reviewedConsolidation(): Execution
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 0, 'cancel_requested' => false, 'finished_at' => '2026-10-21T13:00:00Z']);
        $this->queueReport(...$this->closedReport(str_repeat('e', 64)));
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $this->assertSame(ExecutionStatus::REVIEW, $execution->fresh()->status);

        return $execution->fresh();
    }

    /** The destination as read live while confirming: when finalization starts and before it closes. */
    private function queueLiveReports(string $site): void
    {
        for ($read = 0; $read < 2; $read++) {
            $this->queueReport(...$this->closedReport($site));
        }
    }

    /** @return array{0: array<string, mixed>, 1: list<string>, 2: array<string, mixed>, 3: array<string, mixed>, 4: bool} */
    private function closedReport(string $site): array
    {
        return [['stage' => 'completed', 'status' => 'completed', 'message' => 'Consolidación verificada y cerrada.'], [],
            ['closure_status' => 'evidence_consolidated', 'courses_verified' => 14, 'total_courses_verified' => 15, 'failed_courses' => 0,
                'sources' => [['id' => 'pregrado'], ['id' => 'posgrado']]], ['package_sha256' => $site], true];
    }

    private function stopAtPlugins(RemoteOperation $run, string $checkpoint): void
    {
        $this->queueStatus(alive: false, exit: ['exit_code' => 22, 'cancel_requested' => false, 'finished_at' => '2026-10-21T12:00:00Z']);
        $this->queueReport(['stage' => '03-plugins', 'status' => 'WAITING_USER_ACTION', 'message' => 'PLUGIN_INTERVENTION_PENDING: instalación y revisión de plugins.']);
        $this->queueIntervention('plugins', $this->pluginDocuments($checkpoint));
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $run->execution->fresh()->status);
    }

    /** @return array<string, string|null> */
    private function pluginDocuments(string $checkpoint): array
    {
        return [
            'plugin_needs' => (string) json_encode(['original_compatibility_needs' => [['component' => 'mod_vpl', 'display_name' => 'VPL', 'observed_state' => 'missing']]]),
            'plugin_diff' => $checkpoint === 'READY_FOR_APPROVAL' ? (string) json_encode(['newly_detected_plugins' => [['component' => 'mod_vpl', 'name' => 'VPL']],
                'updated_plugins' => [], 'removed_plugins' => []]) : null,
            'plugin_technical' => $checkpoint === 'READY_FOR_APPROVAL' ? null : (string) json_encode(['issues' => ['mod_vpl no está instalado.']]),
            'plugin_checkpoint' => (string) json_encode(['status' => $checkpoint]),
        ];
    }

    /** @param array<string, string|null> $documents */
    private function queueIntervention(string $kind, array $documents): void
    {
        $this->transport->ok('consolidator-intervention', ['destination' => 'campus', 'kind' => $kind,
            'documents' => array_map(fn (?string $document): ?string => $document === null ? null : base64_encode($document), $documents)]);
    }

    private function resolve(Execution $execution, Conflict $conflict, string $decision, string $key): TestResponse
    {
        return $this->post(route('projects.executions.conflicts.resolve', [$this->project, $execution, $conflict->id]),
            ['decision' => $decision, 'conflict_version' => $conflict->fresh()->version], ['Idempotency-Key' => 'resolve-'.$key.'-'.md5($key)]);
    }

    public function test_the_first_run_is_never_launched_onto_a_copias_that_changed(): void
    {
        $this->confirm();
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => array_slice($this->listing(), 0, 1)]);
        $this->postJson(route('projects.executions.store', $this->project), ['configuration_version' => 2], ['Idempotency-Key' => 'start-changed'])->assertCreated();
        $execution = $this->project->executions()->sole();
        $this->assertSame(ExecutionStatus::FAILED, $execution->status);
        $this->assertSame(0, RemoteOperation::query()->count());
        $this->assertStringContainsString('posgrado', (string) $execution->events()->where('type', 'consolidator.failed')->value('message'));
        // Without any run the destination's writes, if any, are not this consolidation's.
        $this->postJson(route('projects.executions.consolidation.retry', [$this->project, $execution]), ['configuration_version' => 2],
            ['Idempotency-Key' => 'consolidation-retry-without-runs'])->assertJsonValidationErrors('execution');
    }

    public function test_the_report_keeps_whitelisted_fields_only(): void
    {
        $report = app(RemoteConsolidationWorkflow::class)->report([
            'assistant_state_base64' => base64_encode("\xEF\xBB\xBF".json_encode(['stage' => '13-aplicar-lote', 'status' => 'running', 'message' => 'token=abc123',
                'review_paths' => ['exports\\phase6\\plan.csv', '../../etc/passwd'], 'secret' => 'x'])),
            'workers_status_base64' => base64_encode((string) json_encode(['completed' => 3, 'total' => 10, 'active' => [['worker' => 1, 'source' => 'pregrado',
                'course_key' => 'c1', 'shortname' => 'MAT101', 'elapsed_seconds' => 5]]])),
            'closure_summary_base64' => 'too_large', 'site_package_summary_base64' => null, 'write_locked' => true,
        ]);

        $this->assertSame(['stage' => '13-aplicar-lote', 'status' => 'running'], $report['state']);
        $this->assertStringNotContainsString('abc123', (string) $report['message']);
        $this->assertSame(['exports/phase6/plan.csv'], $report['review_paths']);
        $this->assertSame([['worker' => 1, 'source' => 'pregrado', 'course_key' => 'c1', 'elapsed_seconds' => 5]], $report['workers']['active']);
        $this->assertNull($report['closure']);
        $this->assertTrue($report['write_locked']);
    }

    public function test_identity_blockers_are_reviewed_in_pages_and_preserved_through_a_durable_step(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-11-25T01:00:00Z']);
        $this->queueReport(['stage' => '04-identidades', 'status' => 'blocked', 'message' => 'Quedan identidades pendientes.']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $this->assertSame('IDENTITY_BLOCKERS', $conflict->type);
        $page = ['snapshot' => str_repeat('c', 64), 'total' => 2312, 'blocking' => 1, 'pending_relink' => 2311,
            'filtered_total' => 1, 'offset' => 0, 'items' => [], 'can_keep_all' => true];
        $url = route('projects.executions.conflicts.identity-review', [$this->project, $execution, $conflict]);
        $this->transport->ok('identity-blockers', $page);
        $this->getJson($url)->assertOk()->assertJsonPath('pending_relink', 2311)->assertHeader('Cache-Control', 'no-store, private');
        $answers = route('projects.executions.conflicts.answers', [$this->project, $execution, $conflict]);
        $input = ['snapshot' => $page['snapshot'], 'mode' => 'KEEP_ALL', 'allow_technical' => false,
            'justification' => 'Conservar cuentas separadas para esta prueba.', 'confirm' => true, 'conflict_version' => 1];
        $this->transport->ok('identity-blockers', $page);
        $this->postJson($answers, $input, ['Idempotency-Key' => 'identity-missing-approval'])->assertJsonValidationErrors('identity_review');
        $this->assertSame('OPEN', $conflict->fresh()->status->value);
        $this->transport->ok('identity-blockers', $page);
        $this->postJson($answers, [...$input, 'snapshot' => str_repeat('a', 64)], ['Idempotency-Key' => 'identity-stale'])->assertJsonValidationErrors('identity_review');
        $this->transport->ok('identity-blockers', $page);
        $this->transport->ok('identity-blockers-submit', ['kept' => 2312, 'merged' => 0, 'excluded' => 0, 'technical_pending' => 1]);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::IDENTITY_RECONCILE_COMMAND);
        $this->postJson($answers, [...$input, 'allow_technical' => true], ['Idempotency-Key' => 'identity-approved'])->assertSuccessful();
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame(1, $execution->remoteOperations()->where('command_key', 'consolidator.identity-reconcile')->count());
        $this->assertSame(1, $conflict->fresh()->details['answers']['technical_pending']);
        $this->assertSame(2312, $conflict->fresh()->details['answers']['kept_accounts']);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_large_identity_reviews_are_paged_and_can_keep_every_candidate_without_merging(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 22, 'cancel_requested' => false, 'finished_at' => '2026-11-25T02:00:00Z']);
        $this->queueReport(['stage' => '05b-readiness', 'status' => 'waiting_manual', 'message' => 'V8_IDENTITY_REVIEW_REQUIRED']);
        $page = ['total' => 911, 'offset' => 0, 'review_sha256' => str_repeat('c', 64), 'candidates' => []];
        $this->transport->ok('identity-candidates', $page);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $this->assertFalse($conflict->details['candidates_complete']);
        $this->assertTrue($conflict->details['bulk_review_available']);
        // An existing pre-upgrade intervention can be enabled without replacing the execution.
        $conflict->update(['details' => [...$conflict->details, 'bulk_review_available' => false, 'allowed_decisions' => ['CONFIRM_COMPLETED']]]);
        $url = route('projects.executions.conflicts.identity-review', [$this->project, $execution, $conflict]);
        $this->transport->ok('identity-candidates', $page);
        $this->post($url, ['conflict_version' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $conflict->fresh()->version);
        $this->transport->ok('identity-candidates', [...$page, 'offset' => 900]);
        $this->getJson($url.'?offset=900')->assertOk()->assertJsonPath('total', 911)->assertJsonPath('offset', 900);
        $answers = route('projects.executions.conflicts.answers', [$this->project, $execution, $conflict]);
        $input = ['conflict_version' => 2, 'mode' => 'IGNORE_ALL', 'review_sha256' => str_repeat('a', 64),
            'justification' => 'Conservar todas las cuentas sin unir ni excluir.', 'confirm' => true];
        $this->transport->ok('identity-candidates', $page);
        $this->postJson($answers, $input, ['Idempotency-Key' => 'large-identity-stale'])->assertJsonValidationErrors('identity_review');
        $this->transport->ok('identity-candidates', $page);
        $this->transport->ok('identity-review-submit', ['decided' => 911]);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::IDENTITY_COMMAND);
        $this->postJson($answers, [...$input, 'review_sha256' => $page['review_sha256']], ['Idempotency-Key' => 'large-identity-keep-all'])->assertSuccessful();
        $summary = RemoteConsolidationInterventions::present($conflict->fresh()->details)['answer_summary'];
        $this->assertSame([0, 0, 911], [$summary['merge'], $summary['keep_separate'], $summary['ignore']]);
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame(1, $execution->remoteOperations()->where('command_key', RemoteConsolidationWorkflow::IDENTITY_COMMAND)->count());
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_profile_placeholders_require_their_own_consent_and_remain_visible(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-11-25T01:00:00Z']);
        $this->queueReport(['stage' => '05-plan-usuarios', 'status' => 'blocked', 'message' => 'El plan de usuarios contiene bloqueos.']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $page = ['snapshot' => str_repeat('c', 64), 'total' => 2437, 'affected_accounts' => 2435, 'blocking' => 126,
            'email_blocking' => 0, 'profile_blocking' => 126, 'missing_firstname' => 3, 'missing_lastname' => 126,
            'technical_pending' => 1, 'technical_profile_pending' => 0, 'pending_relink' => 2311, 'items' => [], 'can_keep_all' => true];
        $url = route('projects.executions.conflicts.answers', [$this->project, $execution, $conflict]);
        $input = ['conflict_version' => 1, 'snapshot' => $page['snapshot'], 'mode' => 'KEEP_ALL', 'allow_technical' => false,
            'allow_profile' => false, 'justification' => 'Mantener las cuentas con etiquetas técnicas explícitas.', 'confirm' => true];
        $this->transport->ok('identity-blockers', $page);
        $this->postJson($url, $input, ['Idempotency-Key' => 'profile-without-consent'])->assertJsonValidationErrors('identity_review');
        $this->transport->ok('identity-blockers', $page);
        $this->transport->ok('identity-blockers-submit', ['kept' => 2435, 'merged' => 0, 'excluded' => 0, 'technical_pending' => 1, 'profile_pending' => 126]);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch(RemoteConsolidationWorkflow::IDENTITY_RECONCILE_COMMAND);
        $this->postJson($url, [...$input, 'allow_profile' => true], ['Idempotency-Key' => 'profile-with-consent'])->assertSuccessful();
        $answers = $conflict->fresh()->details['answers'];
        $this->assertSame([126, 1, 2435], [$answers['profile_pending'], $answers['technical_pending'], $answers['kept_accounts']]);
        $presented = app(ExecutionPresenter::class)->execution($execution->fresh());
        $this->assertSame(126, $presented['consolidation']['identity_notice']['profile_pending']);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_an_existing_console_identity_pause_opens_as_an_audited_web_review(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-11-25T01:00:00Z']);
        $this->queueReport(['stage' => '04-identidades', 'status' => 'blocked', 'message' => 'Revisión requerida.']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $conflict->update(['type' => 'CONSOLIDATOR_INTERVENTION', 'details' => [...$conflict->details, 'kind' => 'CONSOLIDATOR_INTERVENTION',
            'allowed_decisions' => ['CONFIRM_COMPLETED']]]);
        $this->transport->ok('identity-blockers', ['snapshot' => str_repeat('c', 64), 'total' => 2312, 'blocking' => 1, 'items' => []]);
        $this->post(route('projects.executions.conflicts.identity-review.prepare', [$this->project, $execution, $conflict]), ['conflict_version' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['IDENTITY_BLOCKERS', 2, ['APPLY_ANSWERS']], [$conflict->fresh()->type, $conflict->fresh()->version, $conflict->fresh()->details['allowed_decisions']]);
        $this->assertSame(1, AuditLog::where('action', 'IDENTITY_WEB_REVIEW_OPENED')->count());
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
    }

    public function test_identity_review_denies_auditors_and_cross_project_requests_before_contacting_the_server(): void
    {
        [$execution, $run] = $this->startExecution();
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-11-25T01:00:00Z']);
        $this->queueReport(['stage' => '04-identidades', 'status' => 'blocked', 'message' => 'Revisión requerida.']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $conflict = $execution->conflicts()->sole();
        $this->actingAs($this->user(UserRole::AUDITOR));
        $this->getJson(route('projects.executions.conflicts.identity-review', [$this->project, $execution, $conflict]))->assertForbidden();
        $other = app(ProjectWizard::class)->create($this->admin, ['name' => 'Otro', 'type' => 'COLLECT']);
        $this->actingAs($this->admin)->getJson(route('projects.executions.conflicts.identity-review', [$other, $execution, $conflict]))->assertNotFound();
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_paused_engine_upgrade_keeps_binding_and_requires_remote_verification(): void
    {
        [$execution, $run] = $this->startExecution(RemoteConsolidationUpgrade::SOURCE);
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-11-25T14:20:37Z']);
        $this->queueReport(['stage' => '11-plan-lote', 'status' => 'blocked', 'message' => 'El plan contiene diez bloqueos.']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $execution->refresh();
        $binding = $execution->toolBinding->toArray();
        $upgrade = app(RemoteConsolidationUpgrade::class);
        $this->assertTrue($upgrade->state($execution)['available']);
        Queue::fake();
        $url = route('projects.executions.consolidation.engine-upgrade', [$this->project, $execution]);
        $this->post($url, ['confirm' => false])->assertSessionHasErrors('confirm');
        $this->post($url, ['confirm' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $this->assertFalse($upgrade->state($execution->fresh())['available']);
        $conflict = $execution->conflicts()->where('status', 'OPEN')->sole();
        $this->resolve($execution, $conflict, 'CONFIRM_COMPLETED', 'upgrade-still-running')->assertSessionHasErrors('conflict');
        $this->assertSame(ConflictStatus::OPEN, $conflict->fresh()->status);
        Queue::assertPushed(UpgradeRemoteConsolidator::class, 1);
        $this->post($url, ['confirm' => true])->assertRedirect();
        Queue::assertPushed(UpgradeRemoteConsolidator::class, 1);

        $this->queueLaunch(RemoteConsolidationUpgrade::COMMAND);
        $target = ToolDistribution::query()->where('key', RemoteConsolidationUpgrade::TARGET)->sole();
        $operation = app(RemoteAgentOperations::class)->launch($execution, $this->server, 'upgrade-test',
            RemoteConsolidationUpgrade::COMMAND, ['destination' => 'campus',
                'distribution' => $binding['distribution_sha256'], 'target' => $target->distribution_sha256], $this->admin);
        $operation->forceFill(['communication_state' => RemoteCommunicationState::TERMINATED,
            'functional_state' => RemoteFunctionalState::SUCCEEDED, 'exit_code' => 0])->save();
        $this->mock(CheckRemoteDestination::class)->shouldReceive('handle')->once()->andReturn(['ready' => true,
            'report' => ['tool_tree' => $target->distribution_sha256, 'engine_intact' => true]]);
        $upgrade->observe($operation->fresh());
        $this->assertSame($binding, $execution->fresh()->toolBinding->toArray());
        $this->assertSame('VERIFIED', $upgrade->state($execution->fresh())['state']);
        $this->assertSame($target->key, $upgrade->settings($execution, $execution->toolBinding->configuration_snapshot)['distribution_key']);
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['execution_id' => $execution->id, 'action' => 'CONSOLIDATOR_ENGINE_UPGRADED']);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_basic_backup_choice_is_validated_audited_and_keeps_the_original_binding(): void
    {
        [$execution, $run] = $this->startExecution(RemoteConsolidationUpgrade::PACKAGING_TARGET);
        $binding = $execution->toolBinding->toArray();
        $run->forceFill(['evidence' => [...$run->evidence, 'consolidator' => ['state' => ['stage' => '16-paquete-sitio', 'status' => 'running']]]])->save();
        $url = route('projects.executions.consolidation.backup-verification', [$this->project, $execution]);
        $this->postJson($url, ['mode' => 'invalid'])->assertUnprocessable();
        $this->assertNull($execution->fresh()->completion_summary['backup_verification'] ?? null);
        $this->transport->queue(new TransportResult('COMPLETED', 0,
            json_encode(['mode' => 'basic', 'paused_redundant_verifier' => true]), ''));
        $this->post($url, ['mode' => 'basic'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('basic', $execution->fresh()->completion_summary['backup_verification']['mode']);
        $this->assertSame($run->operation_uuid, $execution->fresh()->completion_summary['backup_verification']['operation_uuid']);
        $this->assertSame($binding, $execution->fresh()->toolBinding->toArray());
        $this->assertDatabaseHas('audit_logs', ['action' => 'CONSOLIDATOR_BACKUP_VERIFICATION_SELECTED', 'execution_id' => $execution->id]);
        $this->assertStringContainsString('unique_readonly_verifier_required', end($this->transport->scripts));
        $this->queueStatus(alive: false, exit: ['exit_code' => 143, 'cancel_requested' => false, 'finished_at' => '2026-11-26T17:00:00Z']);
        $this->queueReport(['stage' => '16-paquete-sitio', 'status' => 'waiting_manual', 'message' => 'Comprobación básica solicitada.'], site: ['package_sha256' => str_repeat('a', 64)]);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $this->assertSame(RemoteConsolidationUpgrade::BASIC_BACKUP_TARGET, app(RemoteConsolidationUpgrade::class)->state($execution->fresh())['target_key']);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_paused_batch_upgrade_uses_verified_lineage_and_preserves_original_binding(): void
    {
        [$execution, $run] = $this->startExecution(RemoteConsolidationUpgrade::SOURCE);
        $this->queueStatus(alive: false, exit: ['exit_code' => 20, 'cancel_requested' => false, 'finished_at' => '2026-11-25T19:00:00Z']);
        $this->queueReport(['stage' => '13-aplicar-lote', 'status' => 'blocked', 'message' => 'Hay cursos pendientes.']);
        dispatch_sync(new ReconcileRemoteAgentOperation($run->id));
        $execution->refresh();
        $binding = $execution->toolBinding->toArray();
        $prior = ToolDistribution::query()->where('key', RemoteConsolidationUpgrade::TARGET)->sole();
        $next = ToolDistribution::query()->where('key', RemoteConsolidationUpgrade::WARNINGS_TARGET)->sole();
        $this->queueLaunch(RemoteConsolidationUpgrade::COMMAND);
        $first = app(RemoteAgentOperations::class)->launch($execution, $this->server, 'prior-verified-upgrade',
            RemoteConsolidationUpgrade::COMMAND, ['destination' => 'campus',
                'distribution' => $binding['distribution_sha256'], 'target' => $prior->distribution_sha256], $this->admin);
        $first->forceFill(['communication_state' => RemoteCommunicationState::TERMINATED,
            'functional_state' => RemoteFunctionalState::SUCCEEDED, 'exit_code' => 0,
            'evidence' => [...$first->evidence, 'engine_upgrade' => ['verified' => true, 'distribution_key' => $prior->key]]])->save();
        $upgrade = app(RemoteConsolidationUpgrade::class);
        $this->assertSame($next->key, $upgrade->state($execution)['target_key']);
        $this->assertTrue($upgrade->state($execution)['available']);
        Queue::fake();
        $this->post(route('projects.executions.consolidation.engine-upgrade', [$this->project, $execution]), ['confirm' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        Queue::assertPushed(UpgradeRemoteConsolidator::class, fn ($job) => $job->targetKey === $next->key);
        $this->queueLaunch(RemoteConsolidationUpgrade::COMMAND);
        $second = app(RemoteAgentOperations::class)->launch($execution, $this->server, 'next-warning-upgrade',
            RemoteConsolidationUpgrade::COMMAND, ['destination' => 'campus',
                'distribution' => $prior->distribution_sha256, 'target' => $next->distribution_sha256], $this->admin);
        $second->forceFill(['communication_state' => RemoteCommunicationState::TERMINATED,
            'functional_state' => RemoteFunctionalState::SUCCEEDED, 'exit_code' => 0])->save();
        $this->mock(CheckRemoteDestination::class)->shouldReceive('handle')->once()->andReturn(['ready' => true,
            'report' => ['tool_tree' => $next->distribution_sha256, 'engine_intact' => true]]);
        $upgrade->observe($second->fresh());
        $this->assertSame($next->key, $upgrade->settings($execution, $execution->toolBinding->configuration_snapshot)['distribution_key']);
        $this->assertSame($binding, $execution->fresh()->toolBinding->toArray());
        $this->assertTrue($first->fresh()->evidence['engine_upgrade']['verified']);
        $this->assertSame(ExecutionStatus::WAITING_USER_ACTION, $execution->fresh()->status);
        $this->assertSame(RemoteConsolidationUpgrade::BENCHMARK_TARGET, $upgrade->state($execution->fresh())['target_key']);
        $this->assertTrue($upgrade->state($execution->fresh())['available']);
        $benchmark = ToolDistribution::query()->where('key', RemoteConsolidationUpgrade::BENCHMARK_TARGET)->sole();
        $this->queueLaunch(RemoteConsolidationUpgrade::COMMAND);
        $third = app(RemoteAgentOperations::class)->launch($execution, $this->server, 'benchmark-compatible-upgrade',
            RemoteConsolidationUpgrade::COMMAND, ['destination' => 'campus',
                'distribution' => $next->distribution_sha256, 'target' => $benchmark->distribution_sha256], $this->admin);
        $third->forceFill(['communication_state' => RemoteCommunicationState::TERMINATED,
            'functional_state' => RemoteFunctionalState::SUCCEEDED, 'exit_code' => 0])->save();
        $this->mock(CheckRemoteDestination::class)->shouldReceive('handle')->once()->andReturn(['ready' => true,
            'report' => ['tool_tree' => $benchmark->distribution_sha256, 'engine_intact' => true]]);
        $upgrade->observe($third->fresh());
        $this->assertSame($benchmark->key, $upgrade->settings($execution->fresh(), $execution->toolBinding->configuration_snapshot)['distribution_key']);
        $this->assertSame($binding, $execution->fresh()->toolBinding->toArray());
        $this->assertSame('VERIFIED', $upgrade->state($execution->fresh())['state']);
        $runEvidence = $run->fresh()->evidence;
        $runEvidence['consolidator']['state']['stage'] = '16-paquete-sitio';
        $runEvidence['consolidator']['state']['status'] = 'blocked';
        $run->forceFill(['evidence' => $runEvidence])->save();
        $packaging = ToolDistribution::query()->where('key', RemoteConsolidationUpgrade::PACKAGING_TARGET)->sole();
        $this->assertSame($packaging->key, $upgrade->state($execution->fresh())['target_key']);
        // Queue::fake never executes the earlier job's normal unique-lock release.
        (new UniqueLock(app('cache')->store()))->release(new UpgradeRemoteConsolidator($execution->id, $this->admin->id, $next->key));
        $this->post(route('projects.executions.consolidation.engine-upgrade', [$this->project, $execution]), ['confirm' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        Queue::assertPushed(UpgradeRemoteConsolidator::class, fn ($job) => $job->targetKey === $packaging->key);
        $this->queueLaunch(RemoteConsolidationUpgrade::COMMAND);
        $fourth = app(RemoteAgentOperations::class)->launch($execution, $this->server, 'packaging-compatible-upgrade',
            RemoteConsolidationUpgrade::COMMAND, ['destination' => 'campus',
                'distribution' => $benchmark->distribution_sha256, 'target' => $packaging->distribution_sha256], $this->admin);
        $fourth->forceFill(['communication_state' => RemoteCommunicationState::TERMINATED,
            'functional_state' => RemoteFunctionalState::SUCCEEDED, 'exit_code' => 0])->save();
        $this->mock(CheckRemoteDestination::class)->shouldReceive('handle')->once()->andReturn(['ready' => true,
            'report' => ['tool_tree' => $packaging->distribution_sha256, 'engine_intact' => true]]);
        $upgrade->observe($fourth->fresh());
        $this->assertSame($binding, $execution->fresh()->toolBinding->toArray());
        $this->assertSame(RemoteConsolidationUpgrade::BASIC_BACKUP_TARGET, $upgrade->state($execution->fresh())['target_key']);
        $basic = ToolDistribution::query()->where('key', RemoteConsolidationUpgrade::BASIC_BACKUP_TARGET)->sole();
        $this->queueLaunch(RemoteConsolidationUpgrade::COMMAND);
        $fifth = app(RemoteAgentOperations::class)->launch($execution, $this->server, 'basic-backup-compatible-upgrade',
            RemoteConsolidationUpgrade::COMMAND, ['destination' => 'campus',
                'distribution' => $packaging->distribution_sha256, 'target' => $basic->distribution_sha256], $this->admin);
        $fifth->forceFill(['communication_state' => RemoteCommunicationState::TERMINATED,
            'functional_state' => RemoteFunctionalState::SUCCEEDED, 'exit_code' => 0])->save();
        $this->mock(CheckRemoteDestination::class)->shouldReceive('handle')->once()->andReturn(['ready' => true,
            'report' => ['tool_tree' => $basic->distribution_sha256, 'engine_intact' => true]]);
        $upgrade->observe($fifth->fresh());
        $this->assertSame($binding, $execution->fresh()->toolBinding->toArray());
        $this->assertSame('VERIFIED', $upgrade->state($execution->fresh())['state']);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_missing_file_evidence_is_paginated_and_read_only(): void
    {
        [$execution] = $this->startExecution();
        $url = route('projects.executions.consolidation.missing-files', [$this->project, $execution]);
        $this->getJson($url.'?offset=-1')->assertUnprocessable();
        $this->transport->ok('consolidator-warnings', ['total_references' => 5, 'affected_courses' => 1,
            'omitted_references' => 0, 'pending_references' => 5, 'incomplete_documents' => 0, 'items' => [
                ['course_key' => 'COURSE-PREGRADO-AAAAAAAAAAAA', 'source' => 'pregrado', 'source_course_id' => 104,
                    'file_id' => 17, 'filename' => 'comienza aquí.svg', 'component' => 'mod_label', 'filearea' => 'intro',
                    'contenthash' => str_repeat('a', 40), 'classification' => 'unexpected_missing_payload_warning',
                    'state' => 'PENDING', 'private_user_data' => 'must not leak'],
            ]]);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('pending_references', 5)
            ->assertJsonPath('items.0.filename', 'comienza aquí.svg')->assertJsonPath('items.0.state', 'PENDING');
        $this->assertStringNotContainsString('must not leak', $response->getContent());
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame(1, $execution->remoteOperations()->count());
        $this->assertSame(0, $execution->conflicts()->count());
        $other = app(ProjectWizard::class)->create($this->admin, ['name' => 'Otro proyecto', 'type' => 'COLLECT']);
        $this->getJson(route('projects.executions.consolidation.missing-files', [$other, $execution]))->assertNotFound();
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_provisional_groups_show_pending_review_without_exposing_member_data_or_advancing_execution(): void
    {
        [$execution] = $this->startExecution();
        $url = route('projects.executions.consolidation.missing-files', [$this->project, $execution]);
        $this->getJson($url.'?kind=unsupported')->assertUnprocessable();
        $this->transport->ok('consolidator-warnings', ['total_groups' => 36, 'affected_courses' => 3,
            'created_groups' => 1, 'pending_groups' => 35, 'affected_submission_rows' => 122, 'incomplete_documents' => 0,
            'items' => [['course_key' => 'COURSE-SISTEMAS-AAAAAAAAAAAA', 'source' => 'sistemas', 'source_course_id' => 308,
                'group_id' => 44, 'target_group_id' => 90, 'name' => 'Grupo pendiente SIS-308-44',
                'submission_rows' => 3, 'members_created' => 0, 'manual_review_required' => true,
                'state' => 'CREATED', 'private_members' => ['must not leak']]]]);
        $response = $this->getJson($url.'?kind=groups')->assertOk()->assertJsonPath('total_groups', 36)
            ->assertJsonPath('items.0.name', 'Grupo pendiente SIS-308-44')->assertJsonPath('items.0.members_created', 0);
        $this->assertStringNotContainsString('must not leak', $response->getContent());
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame(1, $execution->remoteOperations()->count());
        $this->assertSame(0, $execution->conflicts()->count());
        $other = app(ProjectWizard::class)->create($this->admin, ['name' => 'Otro destino', 'type' => 'COLLECT']);
        $this->getJson(route('projects.executions.consolidation.missing-files', [$other, $execution]).'?kind=groups')->assertNotFound();
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_empty_activity_notices_are_read_only_and_report_approval_separately_from_application(): void
    {
        [$execution] = $this->startExecution();
        $url = route('projects.executions.consolidation.missing-files', [$this->project, $execution]);
        $this->transport->ok('consolidator-warnings', ['total_references' => 3, 'affected_courses' => 2,
            'omitted_references' => 0, 'pending_references' => 3, 'incomplete_documents' => 0,
            'items' => [['course_key' => 'COURSE-SISTEMAS-AAAAAAAAAAAA', 'source' => 'sistemas', 'source_course_id' => 748,
                'source_module_id' => 57668, 'module_type' => 'scorm', 'approved' => true, 'state' => 'PENDING',
                'private_source_document' => 'must not leak']]]);
        $response = $this->getJson($url.'?kind=modules')->assertOk()->assertJsonPath('items.0.source_module_id', 57668)
            ->assertJsonPath('items.0.approved', true)->assertJsonPath('items.0.state', 'PENDING');
        $this->assertStringNotContainsString('must not leak', $response->getContent());
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame(1, $execution->remoteOperations()->count());
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_course_failure_reasons_are_read_only_and_exclude_raw_logs(): void
    {
        [$execution] = $this->startExecution();
        $url = route('projects.executions.consolidation.missing-files', [$this->project, $execution]);
        $this->transport->ok('consolidator-warnings', ['total_pending_courses' => 1, 'incomplete_documents' => 0,
            'items' => [['course_key' => 'COURSE-SISTEMAS-AAAAAAAAAAAA', 'source' => 'sistemas', 'source_course_id' => 308,
                'code' => 'PHP_MEMORY_EXHAUSTED', 'stage' => '', 'error_class' => '', 'safe_to_retry' => null,
                'message' => 'private SQL and password must not leak']]]);
        $response = $this->getJson($url.'?kind=incidents')->assertOk()->assertJsonPath('total_pending_courses', 1)
            ->assertJsonPath('items.0.code', 'PHP_MEMORY_EXHAUSTED')->assertJsonPath('items.0.safe_to_retry', null);
        $this->assertStringNotContainsString('private SQL', $response->getContent());
        $this->assertSame(ExecutionStatus::RUNNING, $execution->fresh()->status);
        $this->assertSame(1, $execution->remoteOperations()->count());
        $this->assertSame(0, $execution->conflicts()->count());
        $this->assertSame(0, $this->transport->pending());
    }

    /** @return array{Execution, RemoteOperation} */
    private function startExecution(?string $historicalKey = null): array
    {
        $this->confirm($historicalKey);
        $this->transport->ok('copias-list', ['write_locked' => false, 'packages' => $this->listing()]);
        $this->queueLaunch();
        $this->postJson(route('projects.executions.store', $this->project), ['configuration_version' => $this->project->fresh()->configuration->version],
            ['Idempotency-Key' => 'consolidation-start'])->assertCreated();
        $execution = $this->project->executions()->sole();
        $this->assertSame(ExecutionStatus::RUNNING, $execution->status);

        return [$execution->fresh(), $execution->remoteOperations()->sole()];
    }

    private function confirm(?string $historicalKey = null): void
    {
        $this->put(route('projects.consolidation.remote-configuration', $this->project), $this->input())->assertRedirect()->assertSessionHasNoErrors();
        if ($historicalKey !== null) {
            // Build a historical revision before binding; database immutability remains enforced.
            $historical = ToolDistribution::query()->with('toolVersion')->where('key', $historicalKey)->sole();
            $historical->toolVersion->update(['enabled' => true]);
            $options = $this->project->fresh()->configuration->settings['options'];
            $options['distribution_key'] = $historicalKey;
            app(CollectorConfiguration::class)->persist($this->project, $this->admin, $options);
            $metadata = $this->server->fresh()->metadata;
            $metadata['remote_tools'][$historicalKey] = ['tree_sha256' => $historical->distribution_sha256];
            $metadata['remote_destinations']['campus']['report']['tool_tree'] = $historical->distribution_sha256;
            $this->server->update(['metadata' => $metadata]);
        }
        $this->post(route('projects.wizard.preflight', $this->project))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('projects.wizard.confirm', $this->project), ['configuration_version' => $this->project->fresh()->configuration->version, 'accepted_warning_ids' => ['consolidation.oauth']])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        return ['server_uuid' => $this->server->uuid, 'destination_profile' => 'campus', 'workers' => 'auto',
            'source_packages' => collect($this->packages)->pluck('uuid')->all()];
    }

    /** @return list<array{name: string, size: int, sidecar_sha256: string}> */
    private function listing(): array
    {
        return array_map(fn (SourcePackage $package): array => ['name' => $package->source_id.'.zip', 'size' => 4096, 'sidecar_sha256' => $package->sha256],
            $this->packages);
    }

    /** @param list<array<string, mixed>> $packages */
    private function setCopias(array $packages): void
    {
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destination_copias']['campus'] = ['write_locked' => false, 'packages' => $packages];
        $this->server->update(['metadata' => $metadata]);
    }

    private function stepStatus(Execution $execution, string $key): ExecutionStepStatus
    {
        return $execution->steps()->where('step_key', $key)->sole()->status;
    }

    private function queueLaunch(string $command = RemoteConsolidationWorkflow::COMMAND): void
    {
        $this->transport->okWith('launch', fn (string $script): array => ['operation_uuid' => QueuedRemoteTransport::operationUuid($script),
            'created' => true, 'launch' => $this->launchEvidence(QueuedRemoteTransport::operationUuid($script), $command)]);
    }

    /** @param array<string, mixed>|null $exit */
    private function queueStatus(bool $alive, ?array $exit = null, string $command = RemoteConsolidationWorkflow::COMMAND): void
    {
        $this->transport->okWith('status', function (string $script) use ($alive, $exit, $command): array {
            $uuid = QueuedRemoteTransport::operationUuid($script);
            $now = now()->utc()->toIso8601String();

            return ['operation_uuid' => $uuid, 'launch' => $this->launchEvidence($uuid, $command), 'run' => ['pid' => 7, 'started_at' => $now],
                'exit' => $exit, 'cancel_requested' => ($exit['cancel_requested'] ?? false) === true, 'process_alive' => $alive, 'heartbeat_at' => $now,
                'stdout_bytes' => 0, 'stderr_bytes' => 0, 'observed_at' => $now];
        });
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>  $paths
     * @param  array<string, mixed>|null  $closure
     * @param  array<string, mixed>|null  $site
     */
    private function queueReport(array $state, array $paths = [], ?array $closure = null, ?array $site = null, bool $written = false): void
    {
        $encode = fn (?array $document): ?string => $document === null ? null : base64_encode((string) json_encode($document));
        $this->transport->ok('consolidator-report', ['destination' => 'campus', 'write_locked' => $written,
            'assistant_state_base64' => $encode(['schema_version' => '1.0', 'assistant_version' => '8.0.0-linux-rc12', ...$state, 'review_paths' => $paths]),
            'workers_status_base64' => null, 'closure_summary_base64' => $encode($closure), 'site_package_summary_base64' => $encode($site),
            'observed_at' => now()->utc()->toIso8601String()]);
    }

    /** @return array<string, mixed> */
    private function launchEvidence(string $uuid, string $command = RemoteConsolidationWorkflow::COMMAND): array
    {
        $distribution = app(RemoteAgent::class)->distribution();

        return ['operation_uuid' => $uuid, 'command_key' => $command, 'launcher' => 'systemd', 'unit' => 'mwt-op-'.$uuid,
            'agent_version' => $distribution['version'], 'agent_sha256' => $distribution['sha256'], 'argv_sha256' => str_repeat('b', 64),
            'launched_at' => now()->utc()->toIso8601String(), 'parameters' => []];
    }

    /** A sealed package registered in S3 by a remote collection of another project. */
    private function package(Project $project, string $sourceId): SourcePackage
    {
        $execution = $this->execution($project, ExecutionStatus::COMPLETED, ++$this->attempts);
        $sha = hash('sha256', $sourceId.Str::uuid());
        $key = 'mwt/'.$project->uuid.'/'.$sourceId.'/'.$sha.'.zip';
        $artifact = Artifact::query()->create(['execution_id' => $execution->getKey(), 'type' => 'source_package', 'category' => 'SOURCE_PACKAGE',
            'storage_mode' => 'REFERENCE', 'disk' => 's3', 'path' => 'kevin-moodle-backups-2026/'.$key, 'filename' => $sourceId.'.zip',
            'mime_type' => 'application/zip', 'size' => 4096, 'sha256' => $sha,
            'metadata' => ['s3' => ['region' => 'us-east-2', 'bucket' => 'kevin-moodle-backups-2026', 'key' => $key]]]);

        return SourcePackage::query()->forceCreate(['uuid' => (string) Str::uuid(), 'project_id' => $project->getKey(),
            'producer_execution_id' => $execution->getKey(), 'artifact_id' => $artifact->getKey(), 'producer_tool_version' => '7.4.2-linux',
            'schema_version' => '1.0', 'source_id' => $sourceId, 'name' => $sourceId, 'size_bytes' => 4096, 'sha256' => $sha,
            'validation_state' => 'VALID', 'validated_at' => now(), 'availability' => 'AVAILABLE', 'sensitivity' => 'CONFIDENTIAL']);
    }
}
