<?php

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Server;
use App\Models\User;
use Livewire\Livewire;

test('deployment_failed alert url resolves to the deployment page when deployment_id is present', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::DEPLOYMENT_FAILED,
        'context' => ['restore_id' => 42, 'deployment_id' => 7],
    ]);

    expect($alert->url())->toBe(route('servers.deployments.show', ['server' => $server->id, 'deployment' => 7]));
});

test('deployment_failed alert without deployment_id falls back to restores.create', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::DEPLOYMENT_FAILED,
        'context' => ['restore_id' => 42],
    ]);

    expect($alert->url())->toBe(route('restores.create', ['restore' => 42]));
});

test('restore_completed alert url resolves to the restores.create deep-link', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::RESTORE_COMPLETED,
        'context' => ['run_id' => 7],
    ]);

    expect($alert->url())->toBe(route('restores.create', ['restore' => 7]));
});

test('new_apps alert url resolves to the classifications route', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::NEW_APPS,
    ]);

    expect($alert->url())->toBe(route('servers.classifications', $server));
});

test('an alert type without a specific mapping falls back to the server page url', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::SERVER_UNREACHABLE,
    ]);

    expect($alert->url())->toBe(route('servers.show', $server));
});

test('the alerts page renders the message as plain text with a separate See more link', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Linked alert message',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::alerts.index')
        ->assertSee('Linked alert message')
        ->assertSee('See more')
        ->assertSee($alert->url(), false)
        ->assertSee('aria-label="See more: Linked alert message"', false)
        ->assertDontSeeHtml('chevron-right')
        ->assertDontSeeHtml('shrink-0 opacity-60');
});
