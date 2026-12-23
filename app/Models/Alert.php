<?php

namespace App\Models;

use App\Enums\AlertType;
use Database\Factories\AlertFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property AlertType $alert_type
 * @property int|null $storage_item_id
 * @property string $message
 * @property array<string, mixed>|null $context
 * @property string $dedup_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'alert_type',
    'storage_item_id',
    'message',
    'context',
    'dedup_key',
])]
class Alert extends Model
{
    /** @use HasFactory<AlertFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<StorageItem, $this> */
    public function storageItem(): BelongsTo
    {
        return $this->belongsTo(StorageItem::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'alert_type' => AlertType::class,
            'context' => 'array',
        ];
    }

    /**
     * Deep link to the page where this alert can be acted on.
     *
     * Derived from alert_type + context at render time (never stored): URLs go
     * stale. Every type either maps to a specific actionable page or falls back
     * to the owning server's page so no alert ever loses its link.
     */
    public function url(): string
    {
        $context = is_array($this->context) ? $this->context : [];
        $server = $this->server_id;

        $restoreId = $context['restore_id'] ?? $context['run_id'] ?? $context['id'] ?? $context['restore'] ?? null;

        if ($this->alert_type === AlertType::DEPLOYMENT_FAILED) {
            $deploymentId = $context['deployment_id'] ?? null;

            if ($deploymentId !== null) {
                $routeServer = $server;

                try {
                    $deployment = Deployment::query()->whereKey($deploymentId)->first();

                    if ($deployment !== null && $deployment->restore !== null) {
                        $routeServer = $deployment->restore->server_id;
                    }
                } catch (\Throwable) {
                    // Fall back to the alert's owning server when the deployment
                    // row cannot be resolved (older/missing data).
                }

                return route('servers.deployments.show', ['server' => $routeServer, 'deployment' => $deploymentId]);
            }

            if ($restoreId !== null) {
                return route('restores.create', ['restore' => $restoreId]);
            }
        }

        if (in_array($this->alert_type, [AlertType::RESTORE_FAILED, AlertType::RESTORE_COMPLETED], true) && $restoreId !== null) {
            return route('restores.create', ['restore' => $restoreId]);
        }

        if ($this->alert_type === AlertType::BACKUP_FAILED) {
            $backupId = $context['run_id'] ?? $context['backup_id'] ?? $context['id'] ?? $context['backup'] ?? null;

            if ($backupId !== null) {
                return route('backups.destinations', ['tab' => 'history', 'backup' => $backupId]);
            }
        }

        if ($this->alert_type === AlertType::VERIFICATION_FAILED) {
            $runId = $context['run_id'] ?? $context['verification_run_id'] ?? $context['id'] ?? $context['run'] ?? null;

            if ($runId !== null) {
                return route('servers.verification', ['server' => $server, 'run' => $runId]);
            }
        }

        if (in_array($this->alert_type, [AlertType::NEW_MOUNTS, AlertType::NEW_APPS], true)) {
            return route('servers.classifications', ['server' => $server]);
        }

        return route('servers.show', $server);
    }

    /**
     * Accessor so `$alert->url` resolves to the computed deep link instead of
     * being misread as an Eloquent relationship (the `url()` method is not a
     * relation).
     */
    public function getUrlAttribute(): string
    {
        return $this->url();
    }

    /**
     * Mirror of the alerts page's alertContextDetails() flagged-evidence idiom:
     * one line naming up to three flagged mounts/apps plus an overflow count.
     *
     * @param  string  $contextKey  'mounts' or 'apps'
     * @param  string  $label  e.g. __('Flagged mounts:')
     * @return string|null null when context is not an array, the key is absent,
     *                     or the value is not a non-empty array
     */
    public function flaggedListLine(string $contextKey, string $label): ?string
    {
        $context = $this->context;

        if (! is_array($context)) {
            return null;
        }

        $list = $context[$contextKey] ?? null;

        if (! is_array($list) || $list === []) {
            return null;
        }

        $shown = array_map(fn (mixed $entry): string => (string) $entry, array_slice($list, 0, 3));

        return $label.' '.implode(', ', $shown).(count($list) > 3 ? ' and '.(count($list) - 3).' more' : '');
    }
}
