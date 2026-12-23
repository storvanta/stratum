<?php

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('opening lists the 5 most recent alerts in recency order', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $messages = [];
    for ($i = 0; $i < 7; $i++) {
        $messages[] = 'Recent alert '.$i;
        Alert::factory()->create([
            'server_id' => $server->id,
            'message' => 'Recent alert '.$i,
            'created_at' => now()->subMinutes($i),
        ]);
    }

    $this->actingAs($user);

    $expectedOrder = [];
    for ($i = 0; $i < 5; $i++) {
        $expectedOrder[] = 'Recent alert '.$i;
    }

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSeeInOrder($expectedOrder);
});

test('opening sets alerts_seen_at and the badge clears', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create(['server_id' => $server->id, 'created_at' => now()]);

    $this->actingAs($user);

    expect($user->fresh()->alerts_seen_at)->toBeNull();

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertDontSee('role="status"', false);

    expect($user->fresh()->alerts_seen_at)->not->toBeNull();
});

test('a server_unreachable alert falls back to the server page url', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::SERVER_UNREACHABLE,
        'created_at' => now(),
        'message' => 'Linked alert',
    ]);

    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSee(route('servers.show', $server), false);
});

test('the view-all link targets alerts.index', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSee(route('alerts.index'), false);
});

test('a deployment_failed alert in the dropdown links to restores.create with its context restore_id', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::DEPLOYMENT_FAILED,
        'context' => ['restore_id' => 42],
        'created_at' => now(),
        'message' => 'Deployment failed',
    ]);

    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSee(route('restores.create', ['restore' => 42]), false);
});

test('the empty state renders with no alerts', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSee('No new alerts');
});

test('a linked alert row renders a trailing chevron icon', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Linked alert',
        'created_at' => now(),
    ]);

    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSeeHtml('shrink-0 opacity-60')
        ->assertSeeHtml('text-text-primary');
});

test('a closed indicator still renders the panel content', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    expect($user->fresh()->alerts_seen_at)->toBeNull();

    Livewire::test('alerts.bell-indicator')
        ->assertSee('No new alerts');

    expect($user->fresh()->alerts_seen_at)->toBeNull();
});
