<?php

namespace Tests\Feature\Remote;

use App\Domain\Projects\ProjectWizard;
use App\Domain\Remote\CheckRemoteDestination;
use App\Domain\Remote\DetectRemoteDestinations;
use App\Domain\Remote\DTOs\RemoteTarget;
use App\Domain\Remote\PrepareRemoteDestination;
use App\Domain\Remote\RemoteAgent;
use App\Domain\Remote\RemoteAgentInstaller;
use App\Domain\Remote\RemoteServerConnections;
use App\Domain\Remote\RemoteToolDeployer;
use App\Enums\ConnectionStatus;
use App\Enums\ConnectionType;
use App\Enums\ServerRole;
use App\Enums\UserRole;
use App\Jobs\DeployRemoteTool;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\ToolDistribution;
use Database\Seeders\ToolCatalogSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;
use Tests\Feature\Domain\DomainTestCase;

/**
 * The Consolidator on a destination server: the real tree deployed through
 * the test-only local transport, the administrator's profile helper and the
 * agent's destination checks, which never return a value of the site's .env.
 */
class RemoteDestinationTest extends DomainTestCase
{
    private const URL = 'https://campus.example.edu';

    private string $root;

    private Server $server;

    private ToolDistribution $distribution;

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows' || trim((string) shell_exec('command -v setsid')) === '') {
            $this->markTestSkipped('El agente requiere Linux con setsid.');
        }
        $this->root = sys_get_temp_dir().'/mwt-destination-'.Str::uuid()->toString();
        mkdir($this->root, 0755, true);
        config([
            'toolkit.features.remote_agent.enabled' => true,
            'toolkit.remote.local_transport' => true,
            'toolkit.remote.agent_install_root' => $this->root.'/opt',
            'toolkit.remote.agent_state_dir' => $this->root.'/state',
            'toolkit.remote.agent_tools_dir' => $this->root.'/tools',
            'toolkit.remote.agent_sources_dir' => $this->root.'/sources',
            'toolkit.remote.agent_destinations_dir' => $this->root.'/destinations',
        ]);
        $this->seed(ToolCatalogSeeder::class);
        $this->distribution = ToolDistribution::query()->where('key', CheckRemoteDestination::DISTRIBUTION_KEY)->sole();
        $this->server = $this->project()->servers()->create(['name' => 'Destino', 'role' => ServerRole::DESTINATION, 'host' => 'campus.example.edu']);
        $connections = app(RemoteServerConnections::class);
        $connections->configure($this->server, ConnectionType::AWS_SSM, ['instance_id' => 'i-0123456789abcdef0', 'region' => 'us-east-2'], null, null)
            ->update(['status' => ConnectionStatus::VALID]);
        $this->assertTrue(app(RemoteAgentInstaller::class)->install($connections->target($this->server))->ok);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            File::deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    public function test_the_whole_consolidator_tree_is_deployed_in_the_background_and_matches_the_catalog(): void
    {
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);

        $metadata = $this->server->refresh()->metadata;
        $this->assertSame('DEPLOYED', $metadata['remote_tool_deployments'][CheckRemoteDestination::DISTRIBUTION_KEY]['state']);
        $this->assertSame($this->distribution->distribution_sha256, $metadata['remote_tools'][CheckRemoteDestination::DISTRIBUTION_KEY]['tree_sha256']);
        $status = app(RemoteToolDeployer::class)->status($this->server, $this->distribution);
        $this->assertTrue($status['matches']);
        // Excluded and mutable files travel too: the copy is the catalog tree, byte for byte.
        $this->assertSame($this->distribution->file_count, $status['file_count']);
        $this->assertFileExists($this->installedTree().'/config/oauth2.json');
        $this->assertFileExists($this->installedTree().'/FILES.sha256');
    }

    public function test_a_failed_deployment_is_recorded_without_leaving_the_tree(): void
    {
        $this->server->connections()->update(['status' => ConnectionStatus::INVALID->value]);

        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);

        $deployment = $this->server->refresh()->metadata['remote_tool_deployments'][CheckRemoteDestination::DISTRIBUTION_KEY];
        $this->assertSame(['FAILED', 'deployment_blocked'], [$deployment['state'], $deployment['error_code']]);
        $this->assertArrayNotHasKey('remote_tools', $this->server->metadata);
    }

    public function test_the_profile_helper_creates_a_runtime_whose_check_reports_closed_facts_only(): void
    {
        $this->requireRoot();
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';

        $created = $this->helper(['campus', '--public-url', self::URL.'/', '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime]);

        $this->assertSame(0, $created->getExitCode(), $created->getErrorOutput());
        $env = (string) file_get_contents($runtime.'/.env');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($runtime.'/.env')), -4));
        $this->assertStringContainsString('MOODLE_PUBLIC_URL='.self::URL."\n", $env);
        $this->assertStringContainsString("MOODLE_REVERSE_PROXY=1\nMOODLE_SSL_PROXY=1\n", $env);
        $this->assertDirectoryExists($runtime.'/managed-config');
        // Inside the runtime: the assistant's container writes only there.
        $this->assertStringContainsString('MOODLE_MANAGED_CONFIG_DIR='.$runtime."/managed-config\n", $env);
        preg_match('/^MOODLE_ADMIN_PASSWORD=(.+)$/m', $env, $password);
        $this->assertStringContainsString($password[1], $created->getOutput(), 'La clave se muestra una vez al administrador.');

        $detected = app(DetectRemoteDestinations::class)->handle($this->server, null);
        $this->assertSame([['id' => 'campus', 'valid' => true, 'public_url' => self::URL, 'error_code' => null]], $detected['destinations']);
        $this->assertStringNotContainsString($runtime, (string) json_encode($this->server->refresh()->metadata));

        $check = app(CheckRemoteDestination::class)->handle($this->server, 'campus', null);
        $this->assertNull($check['error_code']);
        $report = $check['report'];
        foreach (['env_present', 'env_protected', 'env_complete', 'env_matches_url', 'tool_present', 'engine_intact', 'engine_matches_tool'] as $field) {
            $this->assertTrue($report[$field], $field);
        }
        $this->assertSame($this->distribution->distribution_sha256, $report['tool_tree']);
        $this->assertFalse($report['destination_written']);
        // This test host has no Docker daemon: only the Docker facts may block.
        $this->assertSame([], array_diff($check['blockers'], ['docker_unavailable', 'compose_v2_missing', 'flock_missing', 'python3_missing', 'run_as_not_docker']));
        // The runtime belongs to the unprivileged user the helper created; the Consolidator refuses root.
        $this->assertSame(['mwt-campus', true], [$report['run_as'], $report['runtime_owned']]);
        $this->assertSame('mwt-campus', posix_getpwuid(fileowner($runtime.'/.env'))['name']);
        $this->assertSame($check['blockers'] === [], $check['ready']);
        foreach (['MOODLE_ADMIN_PASSWORD', 'MOODLE_DB_PASSWORD', 'MARIADB_ROOT_PASSWORD'] as $secret) {
            preg_match('/^'.$secret.'=(.+)$/m', $env, $value);
            $this->assertStringNotContainsString($value[1], (string) json_encode($check));
            $this->assertStringNotContainsString($value[1], (string) json_encode(AuditLog::query()->get()));
        }
        $this->assertStringNotContainsString($runtime, (string) json_encode($check));

        // An existing runtime is kept: without --force the helper refuses, with it the URL must match.
        $this->assertSame(2, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        $this->assertSame(2, $this->helper(['campus', '--public-url', 'https://otro.example.edu', '--runtime-dir', $runtime, '--force'])->getExitCode());
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--runtime-dir', $runtime, '--force'])->getExitCode());
        $this->assertSame($env, file_get_contents($runtime.'/.env'));
    }

    public function test_a_tampered_or_exposed_runtime_is_not_ready(): void
    {
        $this->requireRoot();
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());

        file_put_contents($runtime.'/scripts/phase6-lib.php', "\n// alterado\n", FILE_APPEND);
        chmod($runtime.'/.env', 0644);
        file_put_contents($runtime.'/.env', str_replace('MOODLE_PUBLIC_URL='.self::URL, 'MOODLE_PUBLIC_URL=https://otro.example.edu', (string) file_get_contents($runtime.'/.env')));
        $check = app(CheckRemoteDestination::class)->handle($this->server, 'campus', null);
        $this->assertFalse($check['ready']);
        $this->assertSame([], array_diff(['engine_modified', 'env_unprotected', 'env_url_mismatch'], $check['blockers']));

        // A profile that names another tree than the deployed one.
        file_put_contents($this->root.'/destinations/campus.conf', "RUNTIME_DIR={$runtime}\nPUBLIC_URL=".self::URL."\nTOOL_TREE=".str_repeat('a', 64)."\nRUN_AS=mwt-campus\n");
        $check = app(CheckRemoteDestination::class)->handle($this->server, 'campus', null);
        $this->assertSame([], array_diff(['tool_missing', 'tool_tree_mismatch'], $check['blockers']));

        // A runtime file left to root keeps the Consolidator from running as its user.
        touch($runtime.'/de-root');
        $this->assertContains('runtime_not_owned', app(CheckRemoteDestination::class)->handle($this->server, 'campus', null)['blockers']);
        unlink($runtime.'/de-root');
        // Neither root nor a missing user can run the Consolidator.
        foreach (['root' => 'destination_user_invalid', 'mwt-nadie' => 'destination_user_missing'] as $user => $code) {
            file_put_contents($this->root.'/destinations/campus.conf', "RUNTIME_DIR={$runtime}\nPUBLIC_URL=".self::URL."\nTOOL_TREE=".str_repeat('a', 64)."\nRUN_AS={$user}\n");
            $this->assertSame($code, app(CheckRemoteDestination::class)->handle($this->server, 'campus', null)['error_code']);
        }

        chmod($this->root.'/destinations/campus.conf', 0666);
        $this->assertSame('destination_profile_unsafe', app(CheckRemoteDestination::class)->handle($this->server, 'campus', null)['error_code']);
        file_put_contents($this->root.'/destinations/campus.conf', "RUNTIME_DIR={$runtime}\nPUBLIC_URL=http://campus.example.edu\nTOOL_TREE=".str_repeat('a', 64)."\n");
        chmod($this->root.'/destinations/campus.conf', 0600);
        $this->assertSame('destination_profile_invalid', app(CheckRemoteDestination::class)->handle($this->server, 'campus', null)['error_code']);
        $this->assertSame('destination_not_found', app(CheckRemoteDestination::class)->handle($this->server, 'otro', null)['error_code']);
    }

    public function test_repointing_a_profile_does_not_make_an_older_runtime_runnable(): void
    {
        $this->requireRoot();
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        $key = 'moodle-consolidador-9.0.1-linux-tree';
        $staging = $this->root.'/tools/'.$key.'/'.str_repeat('e', 64);
        mkdir(dirname($staging), 0755, true);
        (new Process(['cp', '-a', $this->installedTree(), $staging]))->mustRun();
        file_put_contents($staging.'/FILES.sha256', "\n", FILE_APPEND);
        $newer = (string) $this->agent()->call($this->target(), 'tool-status', [$key, str_repeat('e', 64)])->data['tree_sha256'];
        rename($staging, dirname($staging).'/'.$newer);
        $this->assertTrue($this->agent()->call($this->target(), 'destination-repoint', [$newer])->data['destinations'][0]['repointed']);

        $check = app(CheckRemoteDestination::class)->handle($this->server->refresh(), 'campus', null);
        $this->assertTrue($check['report']['engine_intact']);
        $this->assertFalse($check['report']['engine_matches_tool']);
        $this->assertContains('engine_version_mismatch', $check['blockers']);
        $response = $this->agent()->call($this->target(), 'launch', [(string) Str::uuid(), 'consolidator.run',
            'destination=campus', 'distribution='.$newer, 'workers=1']);
        $this->assertFalse($response->ok);
        $this->assertSame('engine_modified', $response->errorCode);
    }

    public function test_the_real_preparation_runs_the_consolidator_from_the_verified_runtime(): void
    {
        $this->requireRoot();
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        app(CheckRemoteDestination::class)->handle($this->server, 'campus', null);
        // This host has no Docker: mark the check ready so the real launch path runs to the Consolidator itself.
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destinations']['campus']['ready'] = true;
        $this->server->update(['metadata' => $metadata]);

        $started = app(PrepareRemoteDestination::class)->start($this->server->refresh(), 'campus', null);
        $this->assertSame('RUNNING', $started['state'], (string) ($started['error_code'] ?? ''));
        $deadline = hrtime(true) + 60_000_000_000;
        do {
            usleep(500_000);
            $observed = app(PrepareRemoteDestination::class)->observe($this->server->refresh(), 'campus');
        } while (in_array($observed['state'], PrepareRemoteDestination::ACTIVE, true) && hrtime(true) < $deadline);

        // The Consolidator's own preflight refuses to continue without Docker, and says so.
        $this->assertSame(['FAILED', 'prepare_failed'], [$observed['state'], $observed['error_code']]);
        $this->assertStringContainsString('Docker', (string) $observed['last_error_line']);
        $this->assertDirectoryDoesNotExist($runtime.'/reports/destination-write.lock.json');

        // A modified runtime is refused by the agent before any process starts.
        file_put_contents($runtime.'/scripts/phase6-lib.php', "\n// alterado\n", FILE_APPEND);
        $refused = app(PrepareRemoteDestination::class)->start($this->server->refresh(), 'campus', null);
        $this->assertSame(['FAILED', 'engine_modified'], [$refused['state'], $refused['error_code']]);
    }

    public function test_the_real_reset_restores_the_runtime_keeping_only_the_env_before_preparing(): void
    {
        $this->requireRoot();
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        $env = (string) file_get_contents($runtime.'/.env');
        // What a previous site left: its packages, reports, exports, settings and a modified engine file.
        file_put_contents($runtime.'/copias/pregrado.zip', 'zip');
        file_put_contents($runtime.'/reports/assistant-state.json', '{}');
        file_put_contents($runtime.'/reports/destination-write.lock.json', '{}');
        mkdir($runtime.'/exports/phase7', 0755, true);
        file_put_contents($runtime.'/exports/phase7/closure_summary.json', '{}');
        file_put_contents($runtime.'/managed-config/current.json', '{}');
        file_put_contents($runtime.'/scripts/phase6-lib.php', "\n// alterado\n", FILE_APPEND);
        $check = app(CheckRemoteDestination::class)->handle($this->server, 'campus', null);
        $this->assertSame([true, true, 1], [$check['report']['destination_written'], $check['report']['assistant_started'], $check['report']['copias_packages']]);
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destinations']['campus']['ready'] = true;
        $this->server->update(['metadata' => $metadata]);

        $admin = $this->user(UserRole::ADMIN);
        $started = app(PrepareRemoteDestination::class)->start($this->server->refresh(), 'campus', $admin, true, 'CONFIRMAR');
        $this->assertSame('RUNNING', $started['state'], (string) ($started['error_code'] ?? ''));
        $deadline = hrtime(true) + 60_000_000_000;
        do {
            usleep(500_000);
            $observed = app(PrepareRemoteDestination::class)->observe($this->server->refresh(), 'campus');
        } while (in_array($observed['state'], PrepareRemoteDestination::ACTIVE, true) && hrtime(true) < $deadline);

        // The reset finished; the Consolidator's own preflight then stops without Docker.
        $this->assertStringContainsString('DESTINATION_RESET_DONE', (string) $observed['tail']);
        $this->assertSame(['FAILED', 'prepare_failed'], [$observed['state'], $observed['error_code']]);
        $this->assertSame($env, file_get_contents($runtime.'/.env'));
        foreach (['/copias/pregrado.zip', '/reports/assistant-state.json', '/reports/destination-write.lock.json',
            '/exports/phase7/closure_summary.json', '/managed-config/current.json'] as $left) {
            $this->assertFileDoesNotExist($runtime.$left);
        }
        $this->assertDirectoryExists($runtime.'/managed-config');
        $this->assertStringNotContainsString('alterado', (string) file_get_contents($runtime.'/scripts/phase6-lib.php'));
        $this->assertSame('mwt-campus', posix_getpwuid(fileowner($runtime.'/scripts/phase6-lib.php'))['name']);
        // The profile was checked again by itself: the engine is intact and nothing was written.
        $report = $this->server->refresh()->metadata['remote_destinations']['campus']['report'];
        $this->assertSame([true, false, 0], [$report['engine_intact'], $report['destination_written'], $report['copias_packages']]);
    }

    public function test_the_real_cleaning_moves_a_written_destination_to_a_newer_consolidator(): void
    {
        $this->requireRoot();
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        $env = (string) file_get_contents($runtime.'/.env');
        file_put_contents($runtime.'/reports/destination-write.lock.json', '{}');
        // A newer Consolidator deployed after the site was written: the same tree plus one
        // file, installed under its own canonical hash as the deployer would leave it.
        $key = 'moodle-consolidador-9.0.0-linux-tree';
        $staging = $this->root.'/tools/'.$key.'/'.str_repeat('e', 64);
        mkdir(dirname($staging), 0755, true);
        (new Process(['cp', '-a', $this->installedTree(), $staging]))->mustRun();
        file_put_contents($staging.'/NUEVA-VERSION.txt', "9.0.0\n");
        $newer = (string) $this->agent()->call($this->target(), 'tool-status', [$key, str_repeat('e', 64)])->data['tree_sha256'];
        rename($staging, dirname($staging).'/'.$newer);
        // The deployment re-pointed nothing (the site was written); the check now blocks only on the tree.
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_tools'][CheckRemoteDestination::DISTRIBUTION_KEY]['tree_sha256'] = $newer;
        $this->server->update(['metadata' => $metadata]);
        $this->assertSame('destination_written', $this->agent()->call($this->target(), 'destination-repoint', [$newer])->data['destinations'][0]['reason']);
        $check = app(CheckRemoteDestination::class)->handle($this->server->refresh(), 'campus', null);
        $this->assertContains('tool_tree_mismatch', $check['blockers']);
        // This test host has no Docker: keep only the tree blocker, as on a real destination.
        $metadata = $this->server->refresh()->metadata;
        $metadata['remote_destinations']['campus']['blockers'] = ['tool_tree_mismatch'];
        $this->server->update(['metadata' => $metadata]);

        $started = app(PrepareRemoteDestination::class)->start($this->server->refresh(), 'campus', $this->user(UserRole::ADMIN), true, 'CONFIRMAR');
        $this->assertSame('RUNNING', $started['state'], (string) ($started['error_code'] ?? ''));
        $deadline = hrtime(true) + 90_000_000_000;
        do {
            usleep(500_000);
            $observed = app(PrepareRemoteDestination::class)->observe($this->server->refresh(), 'campus');
        } while (in_array($observed['state'], PrepareRemoteDestination::ACTIVE, true) && hrtime(true) < $deadline);

        $this->assertStringContainsString('PROFILE_REPOINTED tree='.$newer, (string) $observed['tail']);
        $this->assertStringContainsString('DESTINATION_RESET_DONE', (string) $observed['tail']);
        $this->assertStringContainsString('TOOL_TREE='.$newer."\n", (string) file_get_contents($this->root.'/destinations/campus.conf'));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->root.'/destinations/campus.conf')), -4));
        // The runtime is the newer tree, the .env the same and the site's writes gone.
        $this->assertFileExists($runtime.'/NUEVA-VERSION.txt');
        $this->assertSame($env, file_get_contents($runtime.'/.env'));
        $this->assertFileDoesNotExist($runtime.'/reports/destination-write.lock.json');
        // Checked again by itself: it now points at the deployed tree.
        $report = $this->server->refresh()->metadata['remote_destinations']['campus']['report'];
        $this->assertSame([$newer, false], [$report['tool_tree'], $report['destination_written']]);
        $this->assertNotContains('tool_tree_mismatch', $this->server->metadata['remote_destinations']['campus']['blockers']);
    }

    public function test_the_real_agent_pages_the_category_proposal_and_writes_the_map_in_parts(): void
    {
        $this->requireRoot();
        if (trim((string) shell_exec('command -v python3')) === '') {
            $this->markTestSkipped('Estos subcomandos usan python3, que la comprobación del destino exige.');
        }
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        $courses = array_map(fn (int $index): array => ['id' => $index, 'shortname' => 'CURSO-'.$index, 'fullname' => str_repeat('Curso largo ', 8).$index], range(1, 50));
        $categories = array_map(fn (int $id): array => ['id' => $id, 'parent_id' => 0, 'name' => 'Categoría «'.$id.'»', 'idnumber' => '', 'depth' => 1,
            'course_count' => 50, 'courses' => $courses], range(1, 12));
        $proposal = (string) json_encode(['schema_version' => '1.0', 'phase' => 'v8-category-map-proposal',
            'sources' => [['source' => 'pregrado', 'alias' => 'PRE', 'name' => 'Pregrado', 'categories' => $categories]],
            'existing' => [['id' => 1, 'parent_id' => 0, 'name' => 'Categoría 1', 'idnumber' => '', 'depth' => 1, 'course_count' => 0]],
            'pilot' => ['source' => 'pregrado', 'source_course_id' => 3, 'shortname' => 'CURSO-3', 'source_category_id' => 2],
            'suggestions' => [], 'destination_write_performed' => false], JSON_UNESCAPED_UNICODE);
        mkdir($runtime.'/exports/category-map', 0755, true);
        file_put_contents($runtime.'/exports/category-map/proposal.json', $proposal);

        // Every page fits one answer: twelve categories of fifty courses take several.
        $items = [];
        $header = null;
        $offset = 0;
        $pages = 0;
        do {
            $page = $this->agent()->call($this->target(), 'category-map-proposal', ['campus', (string) $offset]);
            $this->assertTrue($page->ok, (string) $page->errorCode);
            $items = [...$items, ...$page->data['items']];
            $header ??= $page->data['header'];
            $offset = $page->data['next'];
            $pages++;
        } while ($offset < $page->data['total']);
        $this->assertGreaterThan(1, $pages);
        $this->assertSame([13, hash('sha256', $proposal), 'PRE', 2], [count($items), $header['proposal_sha256'], $header['sources'][0]['alias'],
            $header['pilot']['source_category_id']]);
        $this->assertSame(['e', 'Categoría «1»', 20], [$items[0]['k'], $items[1]['name'], count($items[1]['courses'])]);

        $answers = ['proposal_sha256' => hash('sha256', $proposal), 'operator' => 'Admin <admin@example.edu>',
            'decision_timestamp_utc' => '2026-10-25T15:00:00Z', 'evidence_reference' => 'plataforma',
            'nodes' => [['E-1', null, null, 1], ['W-1', 'Ingeniería', '@top', null]],
            'assignments' => array_map(fn (int $id): array => ['pregrado', $id, $id === 1 ? 'E-1' : 'W-1'], range(1, 12))];
        $encode = fn (array $value): array => array_chunk(str_split(rtrim(strtr(base64_encode((string) json_encode($value, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '='), 150), 3);
        // A map drawn on another proposal is refused.
        $stale = $encode([...$answers, 'proposal_sha256' => str_repeat('0', 64)]);
        foreach ($stale as $index => $chunks) {
            $response = $this->agent()->call($this->target(), 'category-map-submit', ['campus', 'aaaaaaaaaaaaaaaa', (string) $index, (string) count($stale), ...$chunks]);
        }
        $this->assertSame('category_map_invalid', $response->errorCode);
        $this->assertFileDoesNotExist($runtime.'/config/category-map.json');

        $parts = $encode($answers);
        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $index => $chunks) {
            $response = $this->agent()->call($this->target(), 'category-map-submit', ['campus', 'bbbbbbbbbbbbbbbb', (string) $index, (string) count($parts), ...$chunks]);
            $this->assertTrue($response->ok, (string) $response->errorCode);
        }
        $written = json_decode((string) file_get_contents($runtime.'/config/category-map.json'), true);
        $this->assertSame([['key' => 'E-1', 'existing_category_id' => 1], ['key' => 'W-1', 'name' => 'Ingeniería', 'parent' => '@top']], $written['nodes']);
        $this->assertSame(['source' => 'pregrado', 'source_category_id' => 2, 'node' => 'W-1'], $written['assignments'][1]);
        $this->assertSame(hash_file('sha256', $runtime.'/config/category-map.json'), $response->data['written']['sha256']);
        $this->assertSame('mwt-campus', posix_getpwuid(fileowner($runtime.'/config/category-map.json'))['name']);
        $this->assertDirectoryDoesNotExist($runtime.'/exports/category-map/incoming-bbbbbbbbbbbbbbbb');
    }

    public function test_the_real_agent_reads_the_review_and_writes_the_administrators_answers(): void
    {
        $this->requireRoot();
        if (trim((string) shell_exec('command -v python3')) === '') {
            $this->markTestSkipped('Estos subcomandos usan python3, que la comprobación del destino exige.');
        }
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        $headers = ['candidate_group', 'candidate_type', 'source_a', 'source_user_id_a', 'canonical_id_a', 'canonical_members_a', 'name_a', 'email_a',
            'google_identity_state_a', 'source_b', 'source_user_id_b', 'canonical_id_b', 'canonical_members_b', 'name_b', 'email_b', 'google_identity_state_b',
            'name_similarity', 'email_similarity', 'institutional_identifier_match', 'other_evidence', 'confidence_band', 'resolution', 'canonical_target',
            'canonical_email', 'canonical_username', 'oauth_policy', 'operator', 'decision_timestamp_utc', 'evidence_reference', 'justification'];
        $row = fn (string $group, string $a, string $b): array => array_combine($headers, [$group, 'POSSIBLE_IDENTITY_MATCH', 'pregrado', $a, 'C-'.$a,
            'pregrado:'.$a, 'Ana "Mía" Pérez, M.', 'ana@ufps.edu.co', 'none', 'posgrado', $b, 'C-'.$b, 'posgrado:'.$b, 'Ana Perez', 'ana@gmail.com', 'none',
            '0.9', '0.7', 'no', 'cedula', 'high', '', '', '', '', '', '', '', '', '']);
        $csv = fopen($runtime.'/exports/identity_candidate_review.csv', 'w');
        fputcsv($csv, $headers, ',', '"', '');
        foreach ([$row('FUZZ-0001', '1', '2'), $row('FUZZ-0002', '3', '4')] as $line) {
            fputcsv($csv, $line, ',', '"', '');
        }
        fclose($csv);

        $page = $this->agent()->call($this->target(), 'identity-candidates', ['campus', '0']);
        $this->assertTrue($page->ok, (string) $page->errorCode);
        $this->assertSame([2, 'FUZZ-0001', 'Ana "Mía" Pérez, M.', ['posgrado:2']], [$page->data['total'], $page->data['candidates'][0]['group'],
            $page->data['candidates'][0]['a']['name'], $page->data['candidates'][0]['b']['members']]);

        $answers = ['operator' => 'Admin <admin@example.edu>', 'decision_timestamp_utc' => '2026-10-22T15:00:00Z', 'evidence_reference' => 'plataforma',
            'decisions' => [['group' => 'FUZZ-0001', 'resolution' => 'MERGE', 'canonical_target' => 'pregrado:1', 'canonical_email' => 'ana@ufps.edu.co',
                'canonical_username' => 'ana', 'oauth_policy' => 'canonical_account', 'justification' => 'Misma persona'],
                ['group' => 'FUZZ-0002', 'resolution' => 'IGNORE', 'justification' => 'Coincidencia débil']]];
        $chunks = str_split(rtrim(strtr(base64_encode((string) json_encode($answers)), '+/', '-_'), '='), 150);
        // A review that leaves a group undecided is refused.
        $partial = str_split(rtrim(strtr(base64_encode((string) json_encode([...$answers, 'decisions' => [$answers['decisions'][0]]])), '+/', '-_'), '='), 150);
        $this->assertSame('identity_review_invalid', $this->agent()->call($this->target(), 'identity-review-submit', ['campus', ...$partial])->errorCode);
        $this->assertSame(2, $this->agent()->call($this->target(), 'identity-review-submit', ['campus', ...$chunks])->data['decided']);
        $stream = fopen($runtime.'/exports/identity_candidate_review.csv', 'r');
        fgetcsv($stream, 0, ',', '"', '');
        $written = array_combine($headers, (array) fgetcsv($stream, 0, ',', '"', ''));
        fclose($stream);
        $this->assertSame(['MERGE', 'pregrado:1', 'Admin <admin@example.edu>', 'Ana "Mía" Pérez, M.', 'pregrado:1'],
            [$written['resolution'], $written['canonical_target'], $written['operator'], $written['name_a'], $written['canonical_members_a']]);
        $this->assertSame('mwt-campus', posix_getpwuid(fileowner($runtime.'/exports/identity_candidate_review.csv'))['name']);

        mkdir($runtime.'/exports/phase2', 0755, true);
        file_put_contents($runtime.'/exports/phase2/plugin_inventory_after.json', (string) json_encode(['plugins' => [
            ['component' => 'theme_boost', 'installation_status' => 'installed'], ['component' => 'theme_classic', 'installation_status' => 'installed'],
            ['component' => 'theme_moove', 'installation_status' => 'missing'], ['component' => 'mod_quiz', 'installation_status' => 'installed']]]));
        // Agent 1.16.0: each source's customization of each installed theme, as counts only.
        mkdir($runtime.'/exports/packages/pregrado', 0755, true);
        file_put_contents($runtime.'/exports/packages/pregrado/manifest.json', (string) json_encode(['source_id' => 'pregrado']));
        file_put_contents($runtime.'/exports/packages/pregrado/inventario-origen.json', (string) json_encode(['themes' => ['profiles' => [
            'classic' => ['component' => 'theme_classic', 'settings' => ['scss' => ['state' => 'config_value', 'value' => '.x{}'],
                'brandcolor' => ['state' => 'config_value', 'value' => '#123456'], 'logo' => ['state' => 'file_reference', 'value' => '/l.png'],
                'version' => ['state' => 'config_value', 'value' => '2024100700']]],
            'moove' => ['component' => 'theme_moove', 'settings' => ['scss' => ['state' => 'config_value', 'value' => '.y{}']]]]]]));
        $options = $this->agent()->call($this->target(), 'theme-options', ['campus']);
        $this->assertSame([['boost', 'classic'], 'boost'], [$options->data['themes'], $options->data['default']]);
        $this->assertSame([['source' => 'pregrado', 'theme' => 'classic', 'settings' => 2, 'skipped' => 2, 'scss' => true]], $options->data['profiles']);
        $this->assertStringNotContainsString('#123456', (string) json_encode($options->data));
        $this->assertTrue($this->agent()->call($this->target(), 'theme-policy-set', ['campus', 'classic', '0'])->ok);
        $policy = json_decode((string) file_get_contents($runtime.'/config/theme-policy.json'), true);
        $this->assertSame(['classic', 'operator', ''], [$policy['global_theme_selection'], $policy['selection_source'], $policy['global_theme_profile_source']]);
        $this->assertSame('invalid_arguments', $this->agent()->call($this->target(), 'theme-policy-set', ['campus', 'classic', '0', '../x'])->errorCode);
        $this->assertTrue($this->agent()->call($this->target(), 'theme-policy-set', ['campus', 'classic', '0', 'pregrado'])->ok);
        $policy = json_decode((string) file_get_contents($runtime.'/config/theme-policy.json'), true);
        $this->assertSame('pregrado', $policy['global_theme_profile_source']);

        // Once the Consolidator wrote to the destination, its review and policy are fixed.
        file_put_contents($runtime.'/reports/destination-write.lock.json', '{}');
        $this->assertSame('destination_already_written', $this->agent()->call($this->target(), 'theme-policy-set', ['campus', 'boost', '0'])->errorCode);
        $this->assertSame('destination_already_written', $this->agent()->call($this->target(), 'identity-review-submit', ['campus', ...$chunks])->errorCode);
    }

    public function test_the_agents_plugin_inspector_writes_a_proposal_the_catalog_promotes(): void
    {
        $this->requireRoot();
        if (trim((string) shell_exec('command -v git')) === '') {
            $this->markTestSkipped('La inspección requiere git.');
        }
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        // A plugin repository with a pinned commit, as a public Git host would serve it.
        $repository = $this->root.'/vpl';
        mkdir($repository, 0755, true);
        file_put_contents($repository.'/version.php', "<?php\n\$plugin->component = 'local_mwttest';\n\$plugin->version = 2026050100;\n"
            ."\$plugin->requires = 2024100700;\n\$plugin->release = '4.4.1';\n\$plugin->dependencies = ['local_extra' => ANY_VERSION];\n");
        file_put_contents($repository.'/lib.php', "<?php\n");
        $git = fn (string ...$arguments): string => trim((string) (new Process(['git', '-C', $repository, '-c', 'user.email=t@example.edu', '-c', 'user.name=t', ...$arguments]))
            ->mustRun()->getOutput());
        $git('init', '-q');
        $git('add', '.');
        $git('commit', '-q', '-m', 'v');
        $commit = $git('rev-parse', 'HEAD');
        $agent = (string) file_get_contents(base_path('remote-agent/mwt-agent'));
        $code = fn (string $name): string => preg_match("/readonly {$name}=\\$\\(cat <<'MWT_PHP'\\n(.*?)\\nMWT_PHP\\n\\)/s", $agent, $match) === 1 ? $match[1] : '';

        $inspect = new Process(['php', '-r', $code('PLUGIN_INSPECT_PHP'), '--', 'local_mwttest', 'file://'.$repository, $commit], $runtime);
        $inspect->run();
        $this->assertSame(0, $inspect->getExitCode(), $inspect->getErrorOutput());
        $proposal = json_decode((string) file_get_contents($runtime.'/exports/plugin-proposals/local_mwttest.json'), true);
        $this->assertSame(['public/local/mwttest', 2026050100, '4.4.1', 2024100700, ['local_extra' => 1]], [$proposal['entry']['path'],
            $proposal['entry']['version'], $proposal['entry']['release'], $proposal['entry']['requires'], $proposal['entry']['dependencies']]);
        $this->assertDirectoryDoesNotExist($runtime.'/cache/plugin-inspect/local_mwttest');
        // Another component than the one requested is refused.
        $other = new Process(['php', '-r', $code('PLUGIN_INSPECT_PHP'), '--', 'mod_otro', 'file://'.$repository, $commit], $runtime);
        $this->assertSame(74, $other->run());

        // The catalog accepts only public hosts: the promotion of a local repository is refused by the Consolidator itself.
        $promote = new Process(['php', '-r', $code('PLUGIN_PROMOTE_PHP'), '--', 'local_mwttest', 'Admin <admin@example.edu>'], $runtime);
        $this->assertNotSame(0, $promote->run());
        $proposal['entry']['repository'] = 'https://github.com/example/moodle-local_mwttest.git';
        file_put_contents($runtime.'/exports/plugin-proposals/local_mwttest.json', (string) json_encode($proposal));
        $this->assertSame(0, (new Process(['php', '-r', $code('PLUGIN_PROMOTE_PHP'), '--', 'local_mwttest', 'Admin <admin@example.edu>'], $runtime))->run());
        $catalog = json_decode((string) file_get_contents($runtime.'/config/plugin-compatibility-catalog.json'), true);
        $this->assertSame([$commit, 'Admin <admin@example.edu>'], [$catalog['entries']['local_mwttest']['commit'], $catalog['entries']['local_mwttest']['provenance']['reviewed_by']]);
    }

    public function test_the_real_fetch_moves_only_a_verified_package_into_copias(): void
    {
        $this->requireRoot();
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $this->assertSame(0, $this->helper(['campus', '--public-url', self::URL, '--admin-email', 'admin@example.edu', '--runtime-dir', $runtime])->getExitCode());
        // A test double of the AWS CLI reads objects from a local directory instead of S3.
        $s3 = $this->root.'/s3';
        mkdir($this->root.'/bin', 0755, true);
        file_put_contents($this->root.'/bin/aws', implode("\n", ['#!/bin/bash', 'set -e',
            'if [[ $1 == s3 && $2 == cp ]]; then src=${3#s3://}; src=${src#*/}; cp "$MWT_FAKE_S3/$src" "$4"; exit; fi',
            'if [[ $1 == s3api && $2 == head-object ]]; then shift 2; while (($#)); do case $1 in --key) key=$2; shift 2 ;; *) shift ;; esac; done',
            '    [[ -f $MWT_FAKE_S3/$key ]] || exit 254; stat -c %s "$MWT_FAKE_S3/$key"; exit; fi', 'exit 2', '']));
        chmod($this->root.'/bin/aws', 0755);
        $path = (string) getenv('PATH');
        // Symfony Process inherits $_SERVER/$_ENV, so the double is placed there as well as in the environment.
        $this->environment(['PATH' => $this->root.'/bin:'.$path, 'MWT_FAKE_S3' => $s3]);
        try {
            $project = (string) Str::uuid();
            $zip = random_bytes(5000);
            $sha = hash('sha256', $zip);
            mkdir("{$s3}/mwt/{$project}/pregrado", 0755, true);
            file_put_contents("{$s3}/mwt/{$project}/pregrado/{$sha}.zip", $zip);
            file_put_contents("{$s3}/mwt/{$project}/pregrado/{$sha}.zip.sha256", "{$sha}  pregrado.zip\n");
            $parameters = fn (string $hash): array => ['bucket=kevin-moodle-backups-2026', 'destination=campus', 'project='.$project,
                'region=us-east-2', 'sha='.$hash, 'source=pregrado'];

            $first = $this->fetchWithAgent($parameters($sha));
            $stderr = $this->agent()->call($this->target(), 'tail', [$first['operation_uuid'], 'stderr', '0', '4096'])->data['data_base64'] ?? '';
            $this->assertSame(0, $first['exit']['exit_code'], (string) base64_decode((string) $stderr));
            $this->assertSame($zip, file_get_contents($runtime.'/copias/pregrado.zip'));
            $this->assertSame("{$sha}  pregrado.zip\n", file_get_contents($runtime.'/copias/pregrado.zip.sha256'));
            $this->assertSame([], glob($runtime.'/copias/.incoming-*') ?: [], 'El staging no queda en copias/.');
            // The Consolidator moves and extracts it as the profile's user.
            $this->assertSame('mwt-campus', posix_getpwuid(fileowner($runtime.'/copias/pregrado.zip'))['name']);
            $report = json_decode((string) base64_decode((string) $this->agent()->call($this->target(), 'fetch-report', [$first['operation_uuid']])->data['result_base64']), true);
            $this->assertSame(['pregrado.zip', $sha, false], [$report['name'], $report['sha256'], $report['already_present']]);
            $this->assertTrue(json_decode((string) base64_decode((string) $this->agent()->call($this->target(), 'fetch-report',
                [$this->fetchWithAgent($parameters($sha))['operation_uuid']])->data['result_base64']), true)['already_present']);

            // A sidecar that declares another hash never reaches copias/.
            $other = hash('sha256', 'otro');
            copy("{$s3}/mwt/{$project}/pregrado/{$sha}.zip", "{$s3}/mwt/{$project}/pregrado/{$other}.zip");
            file_put_contents("{$s3}/mwt/{$project}/pregrado/{$other}.zip.sha256", "{$sha}  otro.zip\n");
            $this->assertSame(53, $this->fetchWithAgent($parameters($other))['exit']['exit_code']);
            // Right sidecar, wrong bytes: the downloaded ZIP is discarded.
            file_put_contents("{$s3}/mwt/{$project}/pregrado/{$other}.zip.sha256", "{$other}  otro.zip\n");
            $this->assertSame(58, $this->fetchWithAgent($parameters($other))['exit']['exit_code']);
            $this->assertFileDoesNotExist($runtime.'/copias/otro.zip');

            $list = $this->agent()->call($this->target(), 'copias-list', ['campus']);
            $this->assertSame([['name' => 'pregrado.zip', 'size' => 5000, 'sidecar_sha256' => $sha]], $list->data['packages']);
            $this->assertStringNotContainsString($runtime, $list->transport->stdout);

            // Once the Consolidator wrote to the site, copias/ is fixed.
            is_dir($runtime.'/reports') || mkdir($runtime.'/reports', 0700, true);
            file_put_contents($runtime.'/reports/destination-write.lock.json', '{}');
            $this->assertSame('destination_already_written', $this->agent()->call($this->target(), 'copias-remove', ['campus', 'pregrado.zip'])->errorCode);
            $this->assertSame('destination_already_written', $this->agent()->call($this->target(), 'launch',
                [(string) Str::uuid(), 'package.fetch', ...$parameters($sha)])->errorCode);
            unlink($runtime.'/reports/destination-write.lock.json');
            $this->assertTrue($this->agent()->call($this->target(), 'copias-remove', ['campus', 'pregrado.zip'])->data['removed']);
            $this->assertFileDoesNotExist($runtime.'/copias/pregrado.zip.sha256');
        } finally {
            $this->environment(['PATH' => $path, 'MWT_FAKE_S3' => null]);
        }
    }

    public function test_the_agent_creates_the_destination_from_the_web_and_never_returns_the_password(): void
    {
        DeployRemoteTool::dispatchSync($this->server->getKey(), $this->distribution->getKey(), null);
        $runtime = $this->root.'/srv/campus';
        $arguments = fn (string $id, string $directory, array $extra = []): array => [$id, 'public_url='.RemoteAgent::text(self::URL.'/'),
            'admin_email='.RemoteAgent::text('admin@example.edu'), 'runtime_dir='.RemoteAgent::text($directory), ...$this->runAs(), ...$extra];

        $created = $this->agent()->call($this->target(), 'destination-profile-create', $arguments('campus', $runtime), 600);

        $this->assertTrue($created->ok, 'Error: '.$created->errorCode);
        preg_match('/^MOODLE_ADMIN_PASSWORD=(.+)$/m', (string) file_get_contents($runtime.'/.env'), $password);
        $this->assertStringNotContainsString($password[1], $created->transport->stdout, 'La clave del administrador nunca sale del servidor.');
        $this->assertSame($runtime.'/.env (MOODLE_ADMIN_PASSWORD)', $created->data['admin_password_location']);
        $this->assertSame([true, $this->distribution->distribution_sha256], [$created->data['runtime_created'], $created->data['tool_tree']]);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->root.'/destinations/campus.conf')), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($runtime.'/.env')), -4));
        $this->assertStringContainsString('MOODLE_PUBLIC_URL='.self::URL."\n", (string) file_get_contents($runtime.'/.env'));
        // The same check the platform runs comes back with the creation.
        $this->assertSame(['destination-check', true], [$created->data['check']['command'], $created->data['check']['ok']]);
        $this->assertTrue($created->data['check']['data']['env_complete']);

        // Refusals: an existing profile without force, a runtime with another URL, invalid input.
        $this->assertSame('destination_profile_exists', $this->agent()->call($this->target(), 'destination-profile-create', $arguments('campus', $runtime))->errorCode);
        $this->assertSame('env_url_mismatch', $this->agent()->call($this->target(), 'destination-profile-create', ['campus',
            'public_url='.RemoteAgent::text('https://otro.example.edu'), 'runtime_dir='.RemoteAgent::text($runtime), ...$this->runAs(), 'force=1'])->errorCode);
        $this->assertSame('invalid_public_url', $this->agent()->call($this->target(), 'destination-profile-create', ['otro',
            'public_url='.RemoteAgent::text('http://otro.example.edu'), ...$this->runAs()])->errorCode);
        // A repeated option is refused as a whole.
        $this->assertSame('invalid_arguments', $this->agent()->call($this->target(), 'destination-profile-create',
            [...$arguments('otro', $this->root.'/srv/otro'), 'admin_email='.RemoteAgent::text('no')])->errorCode);
        $this->assertSame('invalid_admin_email', $this->agent()->call($this->target(), 'destination-profile-create', ['otro',
            'public_url='.RemoteAgent::text(self::URL), 'admin_email='.RemoteAgent::text('no'), 'runtime_dir='.RemoteAgent::text($this->root.'/srv/otro'), ...$this->runAs()])->errorCode);
        $this->assertSame('invalid_runtime_dir', $this->agent()->call($this->target(), 'destination-profile-create', ['otro',
            'public_url='.RemoteAgent::text(self::URL), 'runtime_dir='.RemoteAgent::text('/srv/../etc'), ...$this->runAs()])->errorCode);
        $this->assertDirectoryDoesNotExist($this->root.'/srv/otro');

        // A newer Consolidator: the profile follows it while the site has not been written.
        $newer = str_repeat('c', 64);
        mkdir($this->root.'/tools/moodle-consolidador-9.0.0-linux-tree/'.$newer, 0755, true);
        touch($this->root.'/tools/moodle-consolidador-9.0.0-linux-tree/'.$newer.'/moodle-consolidation.sh');
        touch($this->root.'/tools/moodle-consolidador-9.0.0-linux-tree/'.$newer.'/FILES.sha256');
        $repoint = $this->agent()->call($this->target(), 'destination-repoint', [$newer]);
        $this->assertSame([['id' => 'campus', 'repointed' => true, 'reason' => 'repointed']], $repoint->data['destinations']);
        $this->assertStringContainsString('TOOL_TREE='.$newer."\n", (string) file_get_contents($this->root.'/destinations/campus.conf'));
        $this->assertSame('already_current', $this->agent()->call($this->target(), 'destination-repoint', [$newer])->data['destinations'][0]['reason']);
        is_dir($runtime.'/reports') || mkdir($runtime.'/reports', 0700, true);
        file_put_contents($runtime.'/reports/destination-write.lock.json', '{}');
        $written = $this->agent()->call($this->target(), 'destination-repoint', [$this->distribution->distribution_sha256]);
        $this->assertSame([['id' => 'campus', 'repointed' => false, 'reason' => 'destination_written']], $written->data['destinations']);
        $this->assertStringContainsString('TOOL_TREE='.$newer."\n", (string) file_get_contents($this->root.'/destinations/campus.conf'));
        $this->assertSame('tool_not_installed', $this->agent()->call($this->target(), 'destination-repoint', [str_repeat('d', 64)])->errorCode);
    }

    public function test_readiness_blocks_on_missing_facts_and_warns_on_capacity(): void
    {
        $tree = str_repeat('b', 64);
        $report = ['public_url' => self::URL, 'env_present' => true, 'env_protected' => true, 'env_complete' => true, 'env_matches_url' => true,
            'tool_tree' => $tree, 'tool_present' => true, 'engine_intact' => true, 'engine_matches_tool' => true, 'docker_version' => '27.3.1', 'compose_version' => '2.29.7',
            'flock' => true, 'python3' => true, 'memory_bytes' => 2_000_000_000, 'runtime_free_bytes' => 10 * 1073741824, 'destination_written' => false,
            'run_as' => 'mwt-campus', 'run_as_docker' => true, 'runtime_owned' => true];

        $this->assertSame([[], ['low_memory', 'low_disk']], CheckRemoteDestination::assess($report, $tree));
        $this->assertSame([['runtime_not_owned', 'run_as_not_docker'], ['low_memory', 'low_disk']],
            CheckRemoteDestination::assess([...$report, 'runtime_owned' => false, 'run_as_docker' => false], $tree));
        $this->assertSame([['tool_tree_mismatch'], ['low_memory', 'low_disk']], CheckRemoteDestination::assess($report, null));
        foreach ([false, true] as $written) {
            $this->assertContains('engine_version_mismatch', CheckRemoteDestination::assess([...$report,
                'engine_matches_tool' => false, 'destination_written' => $written], $tree)[0]);
        }
        [$blockers] = CheckRemoteDestination::assess([...$report, 'compose_version' => '1.29.2', 'engine_intact' => false], $tree);
        $this->assertSame(['engine_modified', 'compose_v2_missing'], $blockers);
        // After the first write the Consolidator's own resolutions may differ from the shipped files.
        $this->assertSame([[], ['destination_written']], CheckRemoteDestination::assess([...$report, 'engine_intact' => false,
            'destination_written' => true, 'memory_bytes' => 8_000_000_000, 'runtime_free_bytes' => 100 * 1073741824], $tree));
    }

    public function test_the_endpoints_serve_destination_servers_only_and_queue_the_deployment(): void
    {
        Queue::fake();
        $admin = $this->user(UserRole::ADMIN);
        $project = app(ProjectWizard::class)->create($admin, ['name' => 'Consolidación', 'type' => 'CONSOLIDATE']);
        $this->server->update(['project_id' => $project->getKey()]);
        $source = $project->servers()->create(['name' => 'Origen', 'role' => ServerRole::SOURCE, 'host' => 'origen.example.edu']);

        $this->actingAs($admin)->post(route('projects.servers.consolidator.deploy', [$project->uuid, $source->uuid]))->assertStatus(422);
        $this->actingAs($admin)->post(route('projects.servers.destinations.detect', [$project->uuid, $source->uuid]))->assertStatus(422);
        $this->actingAs($this->user())->post(route('projects.servers.consolidator.deploy', [$project->uuid, $this->server->uuid]))->assertForbidden();
        Queue::assertNothingPushed();

        $this->actingAs($admin)->post(route('projects.servers.consolidator.deploy', [$project->uuid, $this->server->uuid]))
            ->assertRedirect(route('projects.show', $project->uuid));
        Queue::assertPushed(DeployRemoteTool::class, fn (DeployRemoteTool $job): bool => $job->serverId === $this->server->getKey()
            && $job->distributionId === $this->distribution->getKey());
        $this->actingAs($admin)->post(route('projects.servers.destinations.check', [$project->uuid, $this->server->uuid]), ['destination' => '../x'])
            ->assertSessionHasErrors('destination');

        $this->actingAs($admin)->get(route('projects.show', $project->uuid))->assertInertia(fn (Assert $page) => $page
            ->where('remoteAccess.servers.0.uuid', $this->server->uuid)
            ->where('remoteAccess.servers.0.consolidator.deployed', false)
            ->where('remoteAccess.servers.0.consolidator.deployment_state', 'QUEUED')
            ->where('remoteAccess.servers.0.destinations', []));
    }

    /**
     * As root the agent creates the unprivileged mwt-<id> user; without root it can only
     * prepare a runtime for its own user.
     *
     * @return list<string>
     */
    private function runAs(): array
    {
        return trim((string) shell_exec('id -u')) === '0' ? [] : ['run_as='.trim((string) shell_exec('id -un'))];
    }

    private function requireRoot(): void
    {
        if (function_exists('posix_geteuid') ? posix_geteuid() !== 0 : trim((string) shell_exec('id -u')) !== '0') {
            $this->markTestSkipped('El helper del administrador se ejecuta como root.');
        }
    }

    /** @param list<string> $arguments */
    private function helper(array $arguments): Process
    {
        $process = new Process(['bash', base_path('remote-agent/mwt-destination-profile'), ...$arguments], null, [
            'MWT_AGENT_DESTINATIONS_DIR' => $this->root.'/destinations', 'MWT_AGENT_TOOLS_DIR' => $this->root.'/tools',
        ], null, 120);
        $process->run();

        return $process;
    }

    /**
     * Launches package.fetch with the real agent and waits for its exit.
     *
     * @param  list<string>  $parameters
     * @return array<string, mixed>
     */
    private function fetchWithAgent(array $parameters): array
    {
        $uuid = (string) Str::uuid();
        $launch = $this->agent()->call($this->target(), 'launch', [$uuid, 'package.fetch', ...$parameters]);
        $this->assertTrue($launch->ok, 'Error: '.$launch->errorCode);
        $deadline = hrtime(true) + 30_000_000_000;
        do {
            usleep(200_000);
            $status = $this->agent()->call($this->target(), 'status', [$uuid])->data;
        } while ($status['exit'] === null && hrtime(true) < $deadline);
        $this->assertNotNull($status['exit'], 'La transferencia no terminó a tiempo.');

        return [...$status, 'operation_uuid' => $uuid];
    }

    private function agent(): RemoteAgent
    {
        return app(RemoteAgent::class);
    }

    private function target(): RemoteTarget
    {
        return app(RemoteServerConnections::class)->target($this->server);
    }

    /** @param array<string, string|null> $variables */
    private function environment(array $variables): void
    {
        foreach ($variables as $name => $value) {
            if ($value === null) {
                putenv($name);
                unset($_SERVER[$name], $_ENV[$name]);
            } else {
                putenv($name.'='.$value);
                $_SERVER[$name] = $_ENV[$name] = $value;
            }
        }
    }

    private function installedTree(): string
    {
        return $this->root.'/tools/'.CheckRemoteDestination::DISTRIBUTION_KEY.'/'.$this->distribution->distribution_sha256;
    }
}
