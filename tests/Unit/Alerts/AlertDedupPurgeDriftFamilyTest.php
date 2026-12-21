<?php

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\AlertDismissal;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\AlertDedup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

describe('purgeDriftFamily', function (): void {
    it('purges NEW_MOUNTS alert and dismissal but leaves NEW_APPS untouched', function (): void {
        Alert::create([
            'server_id' => $this->server->id,
            'alert_type' => AlertType::NEW_MOUNTS,
            'storage_item_id' => null,
            'message' => '1 new app mount(s) are not in the backup plan — re-scan to classify and re-plan.',
            'context' => ['mounts' => ['/srv/newmount'], 'total' => 1],
            'dedup_key' => sprintf('new_mounts:%d', $this->server->id),
        ]);

        AlertDismissal::query()->create([
            'server_id' => $this->server->id,
            'dedup_key' => sprintf('new_mounts:%d', $this->server->id),
        ]);

        Alert::create([
            'server_id' => $this->server->id,
            'alert_type' => AlertType::NEW_APPS,
            'storage_item_id' => null,
            'message' => '1 new app(s) detected — re-scan to classify.',
            'context' => ['apps' => ['pairdrop'], 'total' => 1],
            'dedup_key' => sprintf('new_apps:%d', $this->server->id),
        ]);

        AlertDismissal::query()->create([
            'server_id' => $this->server->id,
            'dedup_key' => sprintf('new_apps:%d', $this->server->id),
        ]);

        app(AlertDedup::class)->purgeDriftFamily($this->server, AlertType::NEW_MOUNTS);

        expect(Alert::where('server_id', $this->server->id)->where('alert_type', AlertType::NEW_MOUNTS)->count())->toBe(0);
        expect(AlertDismissal::where('server_id', $this->server->id)->where('dedup_key', 'new_mounts:'.$this->server->id)->count())->toBe(0);
        expect(Alert::where('server_id', $this->server->id)->where('alert_type', AlertType::NEW_APPS)->count())->toBe(1);
        expect(AlertDismissal::where('server_id', $this->server->id)->where('dedup_key', 'new_apps:'.$this->server->id)->count())->toBe(1);
    });

    it('deletes both the alert row and the dismissal for its family', function (): void {
        Alert::create([
            'server_id' => $this->server->id,
            'alert_type' => AlertType::NEW_APPS,
            'storage_item_id' => null,
            'message' => '1 new app(s) detected — re-scan to classify.',
            'context' => ['apps' => ['pairdrop'], 'total' => 1],
            'dedup_key' => sprintf('new_apps:%d', $this->server->id),
        ]);

        AlertDismissal::query()->create([
            'server_id' => $this->server->id,
            'dedup_key' => sprintf('new_apps:%d', $this->server->id),
        ]);

        app(AlertDedup::class)->purgeDriftFamily($this->server, AlertType::NEW_APPS);

        expect(Alert::where('server_id', $this->server->id)->where('alert_type', AlertType::NEW_APPS)->count())->toBe(0);
        expect(AlertDismissal::where('server_id', $this->server->id)->where('dedup_key', 'new_apps:'.$this->server->id)->count())->toBe(0);
    });
});
