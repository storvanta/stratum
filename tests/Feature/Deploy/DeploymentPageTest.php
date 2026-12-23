<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * Recording executor that captures all execute calls for verification.
 */
class DeploymentRecordingExecutor implements ServerExecutor
{
    /** @var array<array{server: Server, command: string, timeout: int|null, result: CommandResult}> */
    public array $executed = [];

    /** @var array<CommandResult> */
    public array $responses = [];

    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        $response = array_shift($this->responses) ?? new CommandResult(0, '', '');

        $this->executed[] = [
            'server' => $server,
            'command' => $command,
            'timeout' => $timeoutSeconds,
            'result' => $response,
        ];

        return $response;
    }

    public function disconnect(Server $server): void {}
}

/**
 * Create a restore with a backup that has compose files declaring database volumes.
 */
function createRestoreForDeploymentTest(
    User $user,
    Server $source,
    Server $target,
    array $composeFiles,
    array $dbDumps = []
): Restore {
    BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
        'manifest' => [
            'compose_files' => $composeFiles,
            'db_dumps' => $dbDumps,
            'snapshot' => ['snapshot_id' => 'snap123', 'stored_bytes' => 1024],
        ],
    ]);

    foreach ($composeFiles as $composeFile) {
        $project = $composeFile['project'] ?? 'unknown';
        Application::factory()->create([
            'server_id' => $source->id,
            'compose_project' => $project,
            'slug' => $project,
            'image' => 'postgres:16',
            'container_name' => $project.'-db-1',
            'compose_working_dir' => $composeFile['working_dir'] ?? '/opt/'.$project,
            'runtime_env' => ['POSTGRES_PASSWORD=secret', "POSTGRES_USER={$project}", "POSTGRES_DB={$project}"],
            'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
        ]);
    }

    return Restore::factory()->create([
        'server_id' => $source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);
}

test('an owned user sees status, phase, and error for a failed deployment', function (): void {
    $user = User::factory()->create();

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Volume mount failed: permission denied',
        'log_tail' => 'tail output here',
        'completed_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('servers.deployments.show', [$server, $deployment]))
        ->assertOk()
        ->assertSee('Failed')
        ->assertSee('Volumes')
        ->assertSee('Volume mount failed: permission denied');
});

test('a foreign user is forbidden from viewing a deployment', function (): void {
    $owner = User::factory()->create();
    $foreign = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::FAILED,
        'error' => 'boom',
    ]);

    $this->actingAs($foreign)
        ->get(route('servers.deployments.show', [$server, $deployment]))
        ->assertForbidden();
});

test('a deployment of a restore from another server 404s', function (): void {
    $user = User::factory()->create();

    $serverA = Server::factory()->create(['user_id' => $user->id]);
    $serverB = Server::factory()->create(['user_id' => $user->id]);

    $restore = Restore::factory()->create([
        'server_id' => $serverB->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::FAILED,
        'error' => 'boom',
    ]);

    $this->actingAs($user)
        ->get(route('servers.deployments.show', [$serverA, $deployment]))
        ->assertNotFound();
});

describe('deployment page: reset retained database modal', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->create();

        $this->source = Server::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Source Server',
            'connection_status' => ServerConnectionStatus::CONNECTED,
        ]);

        $this->target = Server::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Target Server',
            'connection_status' => ServerConnectionStatus::CONNECTED,
        ]);

        $this->actingAs($this->user);

        $this->executor = new DeploymentRecordingExecutor;
        $this->executor->responses = [
            new CommandResult(0, "services:\n  db:\n    image: postgres:16\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web_db_data\n", ''),
            new CommandResult(0, '', ''),
        ];

        $this->restore = createRestoreForDeploymentTest(
            $this->user,
            $this->source,
            $this->target,
            [
                [
                    'project' => 'web',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
            ],
            [
                ['compose_project' => 'web', 'service' => 'db', 'engine' => 'postgres', 'database' => 'web', 'user' => 'web', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/web.sql'],
            ]
        );

        $this->deployment = Deployment::factory()->create([
            'restore_id' => $this->restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'error' => 'database volume web_db_data already contains tables; deployment is not retryable',
            'completed_at' => now(),
        ]);

        [$rootTree, $recording] = recordingRootTree($this->executor);
        app()->instance(ServerExecutor::class, $recording);
    });

    it('openResetRetainedDatabaseModal fills the volume list in the modal', function (): void {
        $component = Livewire::test('pages::servers.deployments.show', ['server' => $this->source, 'deployment' => $this->deployment])
            ->call('openResetRetainedDatabaseModal', $this->restore->id);

        $component->assertSet('showResetRetainedDatabaseModal', true);
        $component->assertSet('resetVolumeNames', ['web_db_data']);
        $component->assertSet('resettingRestoreId', $this->restore->id);
    });

    it('clears the not retryable marker and re-dispatches retry when resetRetainedDatabase succeeds', function (): void {
        Queue::fake();

        $failedDeployment = Deployment::query()
            ->where('restore_id', $this->restore->id)
            ->where('project', 'web')
            ->firstOrFail();

        $this->executor->responses = array_merge($this->executor->responses, [
            new CommandResult(0, '', ''),            // docker ps -a (no containers)
            new CommandResult(0, 'web_db_data', ''), // docker volume rm
        ]);

        $component = Livewire::test('pages::servers.deployments.show', ['server' => $this->source, 'deployment' => $this->deployment])
            ->set('resetVolumeNames', ['web_db_data'])
            ->set('resetVolumeName', 'web_db_data')
            ->call('resetRetainedDatabase', $this->restore->id);

        $failedDeployment->refresh();
        expect($failedDeployment->error)->toBeNull();

        $component->assertDispatched('toast-show', function (string $name, array $params): bool {
            return ($params['dataset']['variant'] ?? '') === 'success'
                && ($params['slots']['text'] ?? '') === 'Deployment retry queued';
        });
    });

    it('requires typing the volume name exactly before reset proceeds', function (): void {
        $component = Livewire::test('pages::servers.deployments.show', ['server' => $this->source, 'deployment' => $this->deployment])
            ->call('openResetRetainedDatabaseModal', $this->restore->id)
            ->assertSet('showResetRetainedDatabaseModal', true)
            ->assertSet('resetVolumeNames', ['web_db_data']);

        $webComposeYaml = "services:\n  db:\n    image: postgres:16\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web_db_data\n";
        $this->executor->responses = [
            new CommandResult(0, $webComposeYaml, ''), // restored compose
            new CommandResult(0, '', ''),              // restored .env
            new CommandResult(0, '', ''),              // docker ps -a: no containers
            new CommandResult(0, 'web_db_data', ''),   // docker volume rm
        ];

        $component
            ->set('resetVolumeName', 'wrong_name')
            ->call('resetRetainedDatabase', $this->restore->id);

        $rmCalls = collect($this->executor->executed)->filter(fn ($call) => str_starts_with($call['command'], 'docker volume rm'));
        expect($rmCalls)->toBeEmpty();
    });
});

describe('deployment page: reset volume selection for multiple projects', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->create();

        $this->source = Server::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Source Server',
            'connection_status' => ServerConnectionStatus::CONNECTED,
        ]);

        $this->target = Server::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Target Server',
            'connection_status' => ServerConnectionStatus::CONNECTED,
        ]);

        $this->actingAs($this->user);

        $this->executor = new DeploymentRecordingExecutor;
        $this->executor->responses = [
            new CommandResult(0, "services:\n  db:\n    image: postgres:16\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web_db_data\n", ''),
            new CommandResult(0, '', ''),
            new CommandResult(0, "services:\n  app:\n    image: nginx:alpine\n", ''),
            new CommandResult(0, '', ''),
        ];

        $this->restore = createRestoreForDeploymentTest(
            $this->user,
            $this->source,
            $this->target,
            [
                [
                    'project' => 'web',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml', '/opt/api/.env'],
                    'status' => 'ok',
                ],
            ],
            [
                ['compose_project' => 'web', 'service' => 'db', 'engine' => 'postgres', 'database' => 'web', 'user' => 'web', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/web.sql'],
            ]
        );

        Deployment::factory()->create([
            'restore_id' => $this->restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'error' => 'database volume web_db_data already contains tables; deployment is not retryable',
            'completed_at' => now(),
        ]);
        Deployment::factory()->create([
            'restore_id' => $this->restore->id,
            'project' => 'api',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::VOLUMES,
            'error' => 'volume mount failed',
            'completed_at' => now(),
        ]);

        [$rootTree, $recording] = recordingRootTree($this->executor);
        app()->instance(ServerExecutor::class, $recording);
    });

    it('openResetRetainedDatabaseModal fills resetVolumeNames with only the failed project volume when multiple projects exist', function (): void {
        Livewire::test('pages::servers.deployments.show', ['server' => $this->source, 'deployment' => Deployment::where('restore_id', $this->restore->id)->where('project', 'web')->firstOrFail()])
            ->call('openResetRetainedDatabaseModal', $this->restore->id)
            ->assertSet('showResetRetainedDatabaseModal', true)
            ->assertSet('resetVolumeNames', ['web_db_data']);
    });
});

describe('deployment page: stale bind-backed volume reset', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->create();

        $this->source = Server::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Source Server',
            'connection_status' => ServerConnectionStatus::CONNECTED,
        ]);

        $this->target = Server::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Target Server',
            'connection_status' => ServerConnectionStatus::CONNECTED,
        ]);

        $this->actingAs($this->user);

        $this->executor = new DeploymentRecordingExecutor;
        $this->executor->responses = [
            new CommandResult(0, "services:\n  db:\n    image: postgres:16\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web_db_data\n", ''),
            new CommandResult(0, '', ''),
        ];

        $this->restore = createRestoreForDeploymentTest(
            $this->user,
            $this->source,
            $this->target,
            [
                [
                    'project' => 'web',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
            ],
            []
        );

        $this->deployment = Deployment::factory()->create([
            'restore_id' => $this->restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::VOLUMES,
            'error' => 'failed to populate volume: /var/lib/docker/volumes/model-cache/_data: no such file or directory',
            'log_tail' => 'failed to populate volume: /var/lib/docker/volumes/model-cache/_data: no such file or directory',
            'completed_at' => now(),
        ]);

        [$rootTree, $recording] = recordingRootTree($this->executor);
        app()->instance(ServerExecutor::class, $recording);
    });

    it('removes a stale-bind volume and requeues', function (): void {
        Queue::fake();

        $failedDeployment = Deployment::query()
            ->where('restore_id', $this->restore->id)
            ->where('project', 'web')
            ->firstOrFail();

        $this->executor->responses = array_merge($this->executor->responses, [
            new CommandResult(0, '', ''),            // docker ps -a (no containers)
            new CommandResult(0, 'model-cache', ''), // docker volume rm
        ]);

        $component = Livewire::test('pages::servers.deployments.show', ['server' => $this->source, 'deployment' => $this->deployment])
            ->set('resetVolumeNames', ['model-cache'])
            ->set('resetVolumeName', 'model-cache')
            ->call('resetRetainedDatabase', $this->restore->id);

        $failedDeployment->refresh();
        expect($failedDeployment->error)->toBeNull();

        $rmCalls = collect($this->executor->executed)->filter(fn ($call) => str_starts_with($call['command'], 'docker volume rm'));
        expect($rmCalls)->toHaveCount(1);

        $component->assertDispatched('toast-show', function (string $name, array $params): bool {
            return ($params['dataset']['variant'] ?? '') === 'success'
                && ($params['slots']['text'] ?? '') === 'Deployment retry queued';
        });
    });
});

test('migration and restore cards render Manage deployment and no action buttons for a FAILED deployment', function (): void {
    $user = User::factory()->create();

    $source = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Source Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $target = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Target Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $source->update(['preferred_backup_destination_id' => $destination->id]);

    $backup = Backup::factory()->create([
        'server_id' => $source->id,
        'repository_id' => backup_repository_for($source, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'database volume web_db_data already contains tables; deployment is not retryable',
        'completed_at' => now(),
    ]);

    $this->actingAs($user);

    $migrate = Livewire::test('pages::servers.migrate', ['server' => $source]);
    $migrate->assertSee('data-test="manage-deployment"', escape: false)
        ->assertDontSee('data-test="retry-deployment"', escape: false)
        ->assertDontSee('data-test="reset-retained-database"', escape: false);

    $restorePage = Livewire::test('pages::restores.create')->set('serverId', $source->id);
    $restorePage->assertSee('data-test="manage-deployment"', escape: false)
        ->assertDontSee('data-test="retry-deployment"', escape: false)
        ->assertDontSee('data-test="reset-retained-database"', escape: false);
});

test('a succeeded deployment renders the restore link, the server link, and the no-actions line', function (): void {
    $user = User::factory()->create();

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Deploy Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'completed_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('servers.deployments.show', [$server, $deployment]))
        ->assertOk()
        ->assertSee(route('restores.create', ['restore' => $restore->id]))
        ->assertSee('Restore #'.$restore->id)
        ->assertSee(route('servers.show', $server))
        ->assertSee($server->name)
        ->assertSee('data-test="deployment-no-actions"', escape: false)
        ->assertSee('No actions — this deployment succeeded');
});

test('a failed deployment renders the action buttons and no no-actions line', function (): void {
    $user = User::factory()->create();

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Deploy Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Volume mount failed: permission denied',
        'completed_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('servers.deployments.show', [$server, $deployment]))
        ->assertOk()
        ->assertSee('data-test="retry-deployment"', escape: false)
        ->assertDontSee('data-test="deployment-no-actions"', escape: false);
});
