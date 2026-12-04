<?php

namespace Tests\Feature\Remote;

use App\Domain\Projects\ProjectWizard;
use App\Domain\Remote\CheckRemoteDestination;
use App\Domain\Remote\PrepareRemoteDestination;
use App\Domain\Remote\RemoteServerConnections;
use App\Enums\ConnectionStatus;
use App\Enums\ConnectionType;
use App\Enums\ServerRole;
use App\Enums\UserRole;
use App\Exceptions\ToolOperationBlocked;
use App\Jobs\ObserveDestinationPreparation;
use App\Models\AuditLog;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Domain\DomainTestCase;
use Tests\Support\QueuedRemoteTransport;

/**
 * The destination preparation as a durable agent operation, driven through a
 * scripted transport: launch once, then bounded observations until the exit
 * evidence and the Consolidator's own markers settle the result.
 */
class RemoteDestinationPreparationTest extends DomainTestCase
{
    private QueuedRemoteTransport $transport;

    private User $admin;

    private Project $project;

    private Server $server;

    private string $tree;

    protected function setUp(): void
    {
        parent::setUp();
        config(['toolkit.features.remote_agent.enabled' => true]);
        $this->transport = QueuedRemoteTransport::bind($this->app);
        $this->admin = $this->user(UserRole::ADMIN);
        $this->project = app(ProjectWizard::class)->create($this->admin, ['name' => 'Consolidación', 'type' => 'CONSOLIDATE']);
        $this->server = $this->project->servers()->create(['name' => 'Destino', 'role' => ServerRole::DESTINATION, 'host' => 'campus.example.edu']);
        app(RemoteServerConnections::class)->configure($this->server, ConnectionType::AWS_SSM,
            ['instance_id' => 'i-0123456789abcdef0', 'region' => 'us-east-2'], null, null)->update(['status' => ConnectionStatus::VALID]);
        $this->tree = str_repeat('c', 64);
        $this->checked(true);
    }

    public function test_preparation_runs_on_the_server_and_succeeds_only_with_exit_zero_and_the_final_marker(): void
    {
        $this->transport->okWith('launch', fn (string $script): array => ['operation_uuid' => QueuedRemoteTransport::operationUuid($script), 'created' => true]);
        $started = $this->service()->start($this->server, 'campus', $this->admin);

        $this->assertSame('RUNNING', $started['state']);
        $this->assertStringContainsString("'consolidator.prepare' 'destination=campus' 'distribution={$this->tree}'", $this->transport->scripts[0]);

        // First observation: still running, part of the output.
        $this->transport->ok('status', $this->agentStatus(null, true));
        $first = "PREFLIGHT_OK\nConstruyendo Moodle 5.2.1...\n";
        $this->transport->ok('tail', $this->tail($first, 0));
        $running = $this->service()->observe($this->server->refresh(), 'campus');
        $this->assertSame(['RUNNING', ['PREFLIGHT_OK']], [$running['state'], $running['markers']]);
        $this->assertSame(strlen($first), $running['stdout_offset']);

        // A second request while it runs is refused under lock.
        try {
            $this->service()->start($this->server->refresh(), 'campus', $this->admin);
            $this->fail('Una segunda preparación no debe lanzarse.');
        } catch (ToolOperationBlocked) {
        }

        $this->transport->ok('status', $this->agentStatus(['exit_code' => 0, 'cancel_requested' => false], false));
        $this->transport->ok('tail', $this->tail("DESTINO_LISTO url_publica=https://campus.example.edu version=5.2.1\nEXPORT_TRANSPORT_OK owner_uid=0\n"
            ."TARGET_SHARED_EMAIL_POLICY_OK setting=allowaccountssameemail expected=1 actual=1 status=OK\n", strlen($first)));
        $done = $this->service()->observe($this->server->refresh(), 'campus');

        $this->assertSame('SUCCEEDED', $done['state']);
        $this->assertSame(PrepareRemoteDestination::MARKERS, $done['markers']);
        $this->assertSame(0, $done['exit_code']);
        $this->assertNull($done['error_code']);
        $this->assertSame(1, AuditLog::query()->where('action', 'REMOTE_DESTINATION_PREPARATION_FINISHED')->count());
        // Settled: further observations make no calls.
        $calls = count($this->transport->scripts);
        $this->service()->observe($this->server->refresh(), 'campus');
        $this->assertCount($calls, $this->transport->scripts);
    }

    public function test_a_failed_preparation_keeps_the_redacted_end_of_stderr_and_exit_zero_without_markers_is_not_success(): void
    {
        $this->launch();
        $this->transport->ok('status', $this->agentStatus(['exit_code' => 1, 'cancel_requested' => false], false, 120));
        $this->transport->ok('tail', $this->tail("PREFLIGHT_OK\n", 0));
        $this->transport->ok('tail', $this->tail("Construyendo...\nMOODLE_DB_PASSWORD=supersecreto123\nERROR: Falló la instalación inicial.\n", 0));
        $failed = $this->service()->observe($this->server->refresh(), 'campus');

        $this->assertSame(['FAILED', 'prepare_failed', 1], [$failed['state'], $failed['error_code'], $failed['exit_code']]);
        $this->assertSame('ERROR: Falló la instalación inicial.', $failed['last_error_line']);
        $this->assertStringNotContainsString('supersecreto123', (string) json_encode($this->server->refresh()->metadata));

        $this->launch();
        $this->transport->ok('status', $this->agentStatus(['exit_code' => 0, 'cancel_requested' => false], false));
        $this->transport->ok('tail', $this->tail("PREFLIGHT_OK\n", 0));
        $this->transport->ok('tail', $this->tail('', 0));
        $this->assertSame(['FAILED', 'markers_missing'], array_values(array_intersect_key(
            $this->service()->observe($this->server->refresh(), 'campus'), array_flip(['state', 'error_code']))));
    }

    public function test_a_long_build_log_is_settled_from_its_end_when_the_reading_is_behind(): void
    {
        $this->launch();
        // The incremental reading is far behind a long build log when the process ends.
        $this->transport->ok('status', ['exit' => ['exit_code' => 0, 'cancel_requested' => false], 'process_alive' => false,
            'heartbeat_at' => null, 'stdout_bytes' => 200000, 'stderr_bytes' => 0]);
        $this->transport->ok('tail', $this->tail('', 0));
        $end = "DESTINO_LISTO url_publica=https://campus.example.edu\nEXPORT_TRANSPORT_OK owner_uid=0\nTARGET_SHARED_EMAIL_POLICY_OK status=OK\n";
        $this->transport->ok('tail', ['offset' => 183616, 'next_offset' => 183616 + strlen($end), 'size' => 200000, 'data_base64' => base64_encode($end)]);

        $done = $this->service()->observe($this->server->refresh(), 'campus');

        $this->assertSame(['SUCCEEDED', null], [$done['state'], $done['error_code']]);
        $this->assertStringContainsString("'tail' '".$done['operation_uuid']."' 'stdout' '183616'", $this->transport->scripts[3]);
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_lost_process_or_a_launch_that_never_arrived_is_settled_without_guessing_success(): void
    {
        $this->launch();
        $this->travel(5)->minutes();
        $this->transport->ok('status', $this->agentStatus(null, false));
        $this->transport->ok('tail', $this->tail('', 0));
        $this->assertSame(['UNKNOWN', 'process_lost'], array_values(array_intersect_key(
            $this->service()->observe($this->server->refresh(), 'campus'), array_flip(['state', 'error_code']))));

        // The launch call itself was lost: the preparation waits as STARTING until the agent can answer.
        $this->transport->unreachable();
        $this->assertSame('STARTING', $this->service()->start($this->server->refresh(), 'campus', $this->admin)['state']);
        $this->transport->unreachable();
        $observed = $this->service()->observe($this->server->refresh(), 'campus');
        $this->assertSame(['STARTING', 'ssm_instance_not_managed'], [$observed['state'], $observed['observe_error']]);
        $this->transport->error('status', 'operation_not_found', 4);
        $this->assertSame('STARTING', $this->service()->observe($this->server->refresh(), 'campus')['state'], 'Aún dentro del margen.');
        $this->travel(5)->minutes();
        $this->transport->error('status', 'operation_not_found', 4);
        $this->assertSame(['FAILED', 'launch_not_received'], array_values(array_intersect_key(
            $this->service()->observe($this->server->refresh(), 'campus'), array_flip(['state', 'error_code']))));
    }

    public function test_cancellation_is_signalled_and_settled_from_the_exit_evidence(): void
    {
        $this->launch();
        $this->transport->ok('cancel', ['signalled' => true, 'already_finished' => false]);
        $this->assertSame('CANCELLING', $this->service()->cancel($this->server->refresh(), 'campus', $this->admin)['state']);
        $this->transport->ok('status', $this->agentStatus(['exit_code' => 143, 'cancel_requested' => true], false));
        $this->transport->ok('tail', $this->tail('', 0));
        $this->transport->ok('tail', $this->tail('', 0));
        $this->assertSame(['CANCELLED', 'cancelled'], array_values(array_intersect_key(
            $this->service()->observe($this->server->refresh(), 'campus'), array_flip(['state', 'error_code']))));
        $this->expectException(ToolOperationBlocked::class);
        $this->service()->cancel($this->server->refresh(), 'campus', $this->admin);
    }

    public function test_only_a_checked_unwritten_destination_with_a_valid_connection_is_prepared(): void
    {
        $this->checked(false);
        $this->assertBlocked();
        $this->checked(true, ['destination_written' => true]);
        $this->assertBlocked();
        $this->checked(true);
        $this->server->connections()->update(['status' => ConnectionStatus::INVALID->value]);
        $this->assertBlocked();
        $this->assertSame([], $this->transport->scripts);

        $this->server->connections()->update(['status' => ConnectionStatus::VALID->value]);
        $this->transport->error('launch', 'engine_modified');
        $rejected = $this->service()->start($this->server->refresh(), 'campus', $this->admin);
        $this->assertSame(['FAILED', 'engine_modified'], [$rejected['state'], $rejected['error_code']]);
    }

    public function test_a_destination_in_use_needs_an_administrator_who_types_confirmar_to_clean_or_reuse_it(): void
    {
        $this->checked(true, ['target_running' => true, 'target_volumes' => 3, 'copias_packages' => 2]);
        $operator = $this->user();
        foreach ([[$operator, 'CONFIRMAR'], [$this->admin, null], [$this->admin, 'confirmar']] as [$actor, $typed]) {
            try {
                $this->service()->start($this->server->refresh(), 'campus', $actor, true, $typed);
                $this->fail('Un destino en uso exige un administrador y CONFIRMAR.');
            } catch (ToolOperationBlocked) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->transport->scripts);

        // Cleaning: copias/ and its transfers are forgotten and the profile is checked again at the end.
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destination_copias']['campus'] = ['write_locked' => false, 'packages' => [['name' => 'pregrado.zip']]];
        $metadata['remote_destination_fetches']['campus'] = ['x' => ['state' => 'SUCCEEDED']];
        $this->server->update(['metadata' => $metadata]);
        $this->transport->okWith('launch', fn (string $script): array => ['operation_uuid' => QueuedRemoteTransport::operationUuid($script), 'created' => true]);
        $started = $this->service()->start($this->server->refresh(), 'campus', $this->admin, true, 'CONFIRMAR');
        $this->assertSame(['RUNNING', true], [$started['state'], $started['reset']]);
        $this->assertStringContainsString("'reset=1'", $this->transport->scripts[0]);
        $metadata = $this->server->refresh()->metadata;
        $this->assertArrayNotHasKey('campus', $metadata['remote_destination_copias'] ?? []);
        $this->assertArrayNotHasKey('campus', $metadata['remote_destination_fetches'] ?? []);
        $this->assertFalse($metadata['remote_destinations']['campus']['ready']);
        $this->assertSame(1, AuditLog::query()->where('action', 'REMOTE_DESTINATION_RESET_STARTED')->count());

        $this->transport->ok('status', $this->agentStatus(['exit_code' => 0, 'cancel_requested' => false], false));
        $this->transport->ok('tail', $this->tail("DESTINATION_RESET_DONE\nPREFLIGHT_OK\nDESTINO_LISTO\nEXPORT_TRANSPORT_OK\nTARGET_SHARED_EMAIL_POLICY_OK\n", 0));
        $this->transport->error('destination-check', 'destination_runtime_missing');
        $this->assertSame('SUCCEEDED', $this->service()->observe($this->server->refresh(), 'campus')['state']);
        $this->assertStringContainsString("'destination-check' 'campus'", (string) end($this->transport->scripts));
        $this->assertSame(0, $this->transport->pending());
    }

    public function test_a_written_destination_is_only_prepared_again_after_cleaning_it(): void
    {
        $this->checked(true, ['destination_written' => true]);
        try {
            $this->service()->start($this->server->refresh(), 'campus', $this->admin, false, 'CONFIRMAR');
            $this->fail('Un destino escrito no se prepara encima.');
        } catch (ToolOperationBlocked $exception) {
            $this->assertStringContainsString('límpielo', $exception->getMessage());
        }
        $this->transport->okWith('launch', fn (string $script): array => ['operation_uuid' => QueuedRemoteTransport::operationUuid($script), 'created' => true]);
        $this->assertSame('RUNNING', $this->service()->start($this->server->refresh(), 'campus', $this->admin, true, 'CONFIRMAR')['state']);
        // A clean destination needs no confirmation.
        $this->assertFalse(CheckRemoteDestination::used(['target_running' => false, 'destination_written' => false, 'target_volumes' => 0, 'copias_packages' => 0]));
    }

    public function test_a_written_destination_on_an_earlier_consolidator_moves_to_the_deployed_one_by_cleaning_it(): void
    {
        // The site was written with 8.1.0; 8.2.0 was deployed and the profile was not re-pointed.
        $old = str_repeat('a', 64);
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destinations']['campus'] = ['ready' => false, 'error_code' => null, 'blockers' => ['tool_tree_mismatch'],
            'warnings' => ['destination_written'], 'report' => ['destination_written' => true, 'tool_tree' => $old]];
        $this->server->update(['metadata' => $metadata]);

        $this->actingAs($this->admin)->get(route('projects.show', $this->project->uuid))->assertInertia(fn (Assert $page) => $page
            ->where('remoteAccess.servers.0.destinations.0.upgradable', true)
            ->where('remoteAccess.servers.0.consolidator.version', '8.3.8'));
        // Not over the old site, not without CONFIRMAR, not by an operator.
        foreach ([[false, 'CONFIRMAR', $this->admin], [true, null, $this->admin], [true, 'CONFIRMAR', $this->user()]] as [$reset, $confirmation, $actor]) {
            try {
                $this->service()->start($this->server->refresh(), 'campus', $actor, $reset, $confirmation);
                $this->fail('Solo la limpieza confirmada por un administrador pasa a la versión desplegada.');
            } catch (ToolOperationBlocked) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->transport->scripts);

        $this->transport->okWith('launch', fn (string $script): array => ['operation_uuid' => QueuedRemoteTransport::operationUuid($script), 'created' => true]);
        $started = $this->service()->start($this->server->refresh(), 'campus', $this->admin, true, 'CONFIRMAR');

        $this->assertSame('RUNNING', $started['state']);
        // The agent receives the deployed tree; it re-points the profile itself before restoring the runtime.
        $this->assertStringContainsString("'distribution={$this->tree}' 'reset=1'", $this->transport->scripts[0]);
        $audit = AuditLog::query()->where('action', 'REMOTE_DESTINATION_RESET_STARTED')->sole();
        $this->assertSame([$this->tree, $old], [$audit->payload['tool_tree'], $audit->payload['upgrade_from']]);
    }

    public function test_other_blockers_still_block_the_cleaning_preparation(): void
    {
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destinations']['campus'] = ['ready' => false, 'error_code' => null, 'blockers' => ['tool_tree_mismatch', 'env_missing'],
            'warnings' => [], 'report' => ['destination_written' => true, 'tool_tree' => str_repeat('a', 64)]];
        $this->server->update(['metadata' => $metadata]);

        $this->expectException(ToolOperationBlocked::class);
        $this->service()->start($this->server->refresh(), 'campus', $this->admin, true, 'CONFIRMAR');
    }

    public function test_an_altered_engine_is_replaced_only_by_a_confirmed_administrator_reset(): void
    {
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destinations']['campus'] = ['ready' => false, 'error_code' => null,
            'blockers' => ['engine_modified'], 'warnings' => [], 'report' => ['tool_tree' => $this->tree, 'engine_intact' => false]];
        $this->server->update(['metadata' => $metadata]);

        foreach ([[false, 'CONFIRMAR', $this->admin], [true, null, $this->admin], [true, 'CONFIRMAR', $this->user()]] as [$reset, $confirmation, $actor]) {
            try {
                $this->service()->start($this->server->refresh(), 'campus', $actor, $reset, $confirmation);
                $this->fail('Un motor alterado solo se reemplaza mediante una limpieza confirmada por un administrador.');
            } catch (ToolOperationBlocked) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->transport->scripts);
        $this->transport->okWith('launch', fn (string $script): array => ['operation_uuid' => QueuedRemoteTransport::operationUuid($script), 'created' => true]);
        $this->assertSame('RUNNING', $this->service()->start($this->server->refresh(), 'campus', $this->admin, true, 'CONFIRMAR')['state']);
        $this->assertStringContainsString("'distribution={$this->tree}' 'reset=1'", $this->transport->scripts[0]);
    }

    public function test_engine_replacement_does_not_ignore_other_profile_failures(): void
    {
        foreach ([['engine_modified', 'env_unprotected'], ['engine_modified', 'runtime_not_owned'], ['engine_modified', 'disk_insufficient']] as $blockers) {
            $check = ['report' => ['engine_intact' => false], 'error_code' => null, 'blockers' => $blockers];
            $this->assertFalse(CheckRemoteDestination::upgradable($check));
        }
        $this->assertTrue(CheckRemoteDestination::upgradable(['report' => [], 'error_code' => null,
            'blockers' => ['tool_tree_mismatch', 'engine_modified']]));
        $this->assertTrue(CheckRemoteDestination::upgradable(['report' => [], 'error_code' => null,
            'blockers' => ['engine_version_mismatch']]));
        $this->assertFalse(CheckRemoteDestination::upgradable(['report' => [], 'error_code' => 'unreachable', 'blockers' => ['engine_modified']]));
        $this->assertFalse(CheckRemoteDestination::upgradable(['report' => [], 'error_code' => null, 'blockers' => []]));
    }

    public function test_the_endpoints_launch_and_the_scheduler_observes_active_preparations(): void
    {
        Queue::fake();
        $source = $this->project->servers()->create(['name' => 'Origen', 'role' => ServerRole::SOURCE, 'host' => 'origen.example.edu']);
        $this->actingAs($this->admin)->post(route('projects.servers.destinations.prepare', [$this->project->uuid, $source->uuid]), ['destination' => 'campus'])
            ->assertStatus(422);
        $this->actingAs($this->user())->post(route('projects.servers.destinations.prepare', [$this->project->uuid, $this->server->uuid]), ['destination' => 'campus'])
            ->assertForbidden();

        $this->transport->okWith('launch', fn (string $script): array => ['operation_uuid' => QueuedRemoteTransport::operationUuid($script), 'created' => true]);
        $this->actingAs($this->admin)->post(route('projects.servers.destinations.prepare', [$this->project->uuid, $this->server->uuid]), ['destination' => 'campus'])
            ->assertRedirect(route('projects.show', $this->project->uuid));
        $this->assertSame('RUNNING', $this->server->refresh()->metadata['remote_destination_preparations']['campus']['state']);

        $this->artisan('destinations:observe-preparations')->assertSuccessful();
        Queue::assertPushed(ObserveDestinationPreparation::class, fn (ObserveDestinationPreparation $job): bool => $job->serverId === $this->server->getKey()
            && $job->destination === 'campus');

        $this->actingAs($this->admin)->get(route('projects.show', $this->project->uuid))->assertInertia(fn (Assert $page) => $page
            ->where('remoteAccess.servers.0.uuid', $this->server->uuid)
            ->where('remoteAccess.servers.0.destinations.0.id', 'campus')
            ->where('remoteAccess.servers.0.destinations.0.preparation.state', 'RUNNING')
            ->where('remoteAccess.servers.0.destinations.0.preparation.markers', []));

        $this->transport->ok('cancel', ['signalled' => true, 'already_finished' => false]);
        $this->actingAs($this->admin)->post(route('projects.servers.destinations.prepare.cancel', [$this->project->uuid, $this->server->uuid]), ['destination' => 'campus'])
            ->assertRedirect(route('projects.show', $this->project->uuid));
        $this->assertSame('CANCELLING', $this->server->refresh()->metadata['remote_destination_preparations']['campus']['state']);
    }

    private function launch(): void
    {
        $this->transport->okWith('launch', fn (string $script): array => ['operation_uuid' => QueuedRemoteTransport::operationUuid($script), 'created' => true]);
        $this->assertSame('RUNNING', $this->service()->start($this->server->refresh(), 'campus', $this->admin)['state']);
    }

    private function assertBlocked(): void
    {
        try {
            $this->service()->start($this->server->refresh(), 'campus', $this->admin);
            $this->fail('La preparación debía bloquearse.');
        } catch (ToolOperationBlocked) {
            $this->addToAssertionCount(1);
        }
    }

    /** @param array<string, mixed> $report */
    private function checked(bool $ready, array $report = []): void
    {
        $metadata = $this->server->refresh()->metadata ?? [];
        $metadata['remote_tools'][CheckRemoteDestination::DISTRIBUTION_KEY] = ['tree_sha256' => $this->tree];
        $metadata['remote_destinations']['campus'] = ['ready' => $ready, 'blockers' => [], 'warnings' => [],
            'report' => ['destination_written' => false, 'tool_tree' => $this->tree, ...$report]];
        $this->server->update(['metadata' => $metadata]);
    }

    /**
     * @param  array<string, mixed>|null  $exit
     * @return array<string, mixed>
     */
    private function agentStatus(?array $exit, bool $alive, int $stderrBytes = 0): array
    {
        return ['exit' => $exit, 'process_alive' => $alive, 'heartbeat_at' => $alive ? now()->utc()->toIso8601String() : null,
            'stdout_bytes' => 0, 'stderr_bytes' => $stderrBytes];
    }

    /** @return array<string, mixed> */
    private function tail(string $text, int $offset): array
    {
        return ['offset' => $offset, 'next_offset' => $offset + strlen($text), 'size' => $offset + strlen($text), 'data_base64' => base64_encode($text)];
    }

    private function service(): PrepareRemoteDestination
    {
        return app(PrepareRemoteDestination::class);
    }
}
