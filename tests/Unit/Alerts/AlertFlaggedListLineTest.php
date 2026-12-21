<?php

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

it('caps the flagged list at three entries with an overflow suffix', function (): void {
    $alert = Alert::factory()->create([
        'server_id' => $this->server->id,
        'alert_type' => AlertType::NEW_MOUNTS,
        'context' => [
            'mounts' => ['/mnt/new_a', '/mnt/new_b', '/mnt/new_c', '/mnt/new_d'],
            'total' => 4,
        ],
    ]);

    expect($alert->flaggedListLine('mounts', 'Flagged mounts:'))
        ->toBe('Flagged mounts: /mnt/new_a, /mnt/new_b, /mnt/new_c and 1 more');
});

it('renders two entries with no overflow suffix', function (): void {
    $alert = Alert::factory()->create([
        'server_id' => $this->server->id,
        'alert_type' => AlertType::NEW_APPS,
        'context' => [
            'apps' => ['pairdrop', 'immich'],
            'total' => 2,
        ],
    ]);

    expect($alert->flaggedListLine('apps', 'Flagged apps:'))
        ->toBe('Flagged apps: pairdrop, immich');
});

it('returns null when context is not an array, the key is absent, or the list is empty', function (): void {
    $noContext = Alert::factory()->create([
        'server_id' => $this->server->id,
        'context' => null,
    ]);

    $absentKey = Alert::factory()->create([
        'server_id' => $this->server->id,
        'context' => ['used_pct' => 85.0],
    ]);

    $emptyList = Alert::factory()->create([
        'server_id' => $this->server->id,
        'context' => ['mounts' => []],
    ]);

    expect($noContext->flaggedListLine('mounts', 'Flagged mounts:'))->toBeNull();
    expect($absentKey->flaggedListLine('mounts', 'Flagged mounts:'))->toBeNull();
    expect($emptyList->flaggedListLine('mounts', 'Flagged mounts:'))->toBeNull();
});
