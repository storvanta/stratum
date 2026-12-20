<?php

use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('a plan with a blocking item renders the blocking-ask callout with the count text', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('blocking-ask-callout', false)
        ->assertSee('Plan blocked by 1 unresolved or unknown items');
});

test('the blocking-ask callout names at least one blocking item mount path', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();

    expect($html)->toContain('blocking-ask-callout')
        ->and($html)->toContain('/data/custom');
});

test('a plan with no blocking items does not render the callout', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertDontSee('blocking-ask-callout', false);
});
