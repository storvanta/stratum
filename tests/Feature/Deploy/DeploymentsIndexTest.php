<?php

use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
});

test('index lists the user deployments across servers newest-first with working deep-links', function (): void {
    $server1 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Server Alpha']);
    $server2 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Server Beta']);

    $restore1 = Restore::factory()->create(['server_id' => $server1->id, 'status' => RestoreStatus::COMPLETED]);
    $restore2 = Restore::factory()->create(['server_id' => $server2->id, 'status' => RestoreStatus::COMPLETED]);

    $older = Deployment::factory()->create([
        'restore_id' => $restore1->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'created_at' => now()->subMinutes(5),
    ]);
    $newer = Deployment::factory()->create([
        'restore_id' => $restore2->id,
        'project' => 'api',
        'status' => DeploymentStatus::FAILED,
        'created_at' => now(),
    ]);

    $this->actingAs($this->user);

    $component = Livewire::test('pages::deployments.index');

    $html = $component->html();

    expect(strpos($html, route('servers.deployments.show', [$server2, $newer])))->toBeLessThan(strpos($html, route('servers.deployments.show', [$server1, $older])));

    $component
        ->assertSee($server2->name)
        ->assertSee($server1->name)
        ->assertSee(route('servers.deployments.show', [$server2, $newer]), false)
        ->assertSee(route('servers.deployments.show', [$server1, $older]), false);
});

test('server filter narrows to one server', function (): void {
    $server1 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Server Alpha']);
    $server2 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Server Beta']);

    $restore1 = Restore::factory()->create(['server_id' => $server1->id, 'status' => RestoreStatus::COMPLETED]);
    $restore2 = Restore::factory()->create(['server_id' => $server2->id, 'status' => RestoreStatus::COMPLETED]);

    $d1 = Deployment::factory()->create(['restore_id' => $restore1->id, 'project' => 'web', 'status' => DeploymentStatus::SUCCEEDED]);
    $d2 = Deployment::factory()->create(['restore_id' => $restore2->id, 'project' => 'api', 'status' => DeploymentStatus::FAILED]);

    $this->actingAs($this->user);

    Livewire::test('pages::deployments.index', ['server' => $server1->id])
        ->assertSee(route('servers.deployments.show', [$server1, $d1]), false)
        ->assertDontSee(route('servers.deployments.show', [$server2, $d2]), false);
});

test('a foreign user deployments never appear', function (): void {
    $owner = User::factory()->create();
    $foreign = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id, 'name' => 'Owner Server']);
    $restore = Restore::factory()->create(['server_id' => $server->id, 'status' => RestoreStatus::COMPLETED]);
    Deployment::factory()->create(['restore_id' => $restore->id, 'project' => 'web', 'status' => DeploymentStatus::SUCCEEDED]);

    $this->actingAs($foreign);

    Livewire::test('pages::deployments.index')
        ->assertDontSee('Owner Server')
        ->assertSee('No deployments yet.');
});

test('sidebar item renders', function (): void {
    $this->actingAs($this->user);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee(route('deployments.index'), false)
        ->assertSee('Deployments');
});
