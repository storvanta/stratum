<?php

use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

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
