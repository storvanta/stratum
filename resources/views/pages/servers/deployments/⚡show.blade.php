<?php

use App\Enums\DeploymentStatus;
use App\Livewire\Concerns\ProvidesRestoreArtifacts;
use App\Models\Deployment;
use App\Models\Server;
use App\Jobs\RunDeploymentJob;
use App\Services\Deploy\RetainedDatabaseResetter;
use App\Services\Deploy\StaleInFlightDeploymentReaper;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Deployment')] class extends Component
{
    use ProvidesRestoreArtifacts;

    public Server $server;

    public Deployment $deployment;

    public bool $showResetRetainedDatabaseModal = false;

    public ?int $resettingRestoreId = null;

    /** @var list<string> */
    public array $resetVolumeNames = [];

    public string $resetVolumeName = '';

    public function mount(Server $server, Deployment $deployment): void
    {
        $deployment->loadMissing('restore');

        if ($deployment->restore === null || $deployment->restore->server_id !== $server->id) {
            abort(404);
        }

        $this->authorize('view', $server);

        $this->server = $server;
        $this->deployment = $deployment;
    }


    /**
     * Retry a failed deployment for a completed restore.
     */
    public function retryDeployment(?int $restoreId = null): void
    {
        $restore = $this->authorizeDownload($restoreId ?? $this->deployment->restore_id);

        // Reap stale PENDING/RUNNING deployment rows before the refusal guard,
        // so a stuck row no longer wedges retry.
        app(StaleInFlightDeploymentReaper::class)->reap($restore);

        // Check if any project deployment or sentinel is PENDING or RUNNING
        $inFlightDeployment = $restore
            ->deployments()
            ->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING])
            ->exists();

        if ($inFlightDeployment) {
            Flux::toast(variant: 'danger', text: __('Deployment already running'));

            return;
        }

        // Capture original state of FAILED deployments for potential rollback
        $failedDeployments = $restore
            ->deployments()
            ->where('status', DeploymentStatus::FAILED)
            ->get()
            ->mapWithKeys(
                fn ($d) => [
                    $d->id => [
                        'status' => $d->status,
                        'phase' => $d->phase,
                        'started_at' => $d->started_at,
                        'error' => $d->error,
                        'log_tail' => $d->log_tail,
                        'completed_at' => $d->completed_at,
                    ],
                ],
            )
            ->toArray();

        // Reset FAILED deployments to PENDING
        $restore
            ->deployments()
            ->where('status', DeploymentStatus::FAILED)
            ->whereNull('started_at')
            ->update([
                'status' => DeploymentStatus::PENDING,
                'phase' => null,
                'error' => null,
                'log_tail' => null,
                'completed_at' => null,
            ]);

        $restore
            ->deployments()
            ->where('status', DeploymentStatus::FAILED)
            ->whereNotNull('started_at')
            ->update([
                'status' => DeploymentStatus::PENDING,
                'error' => null,
                'log_tail' => null,
                'completed_at' => null,
            ]);

        // Dispatch the job, rolling back on broker rejection
        try {
            RunDeploymentJob::dispatch($restore->id);
        } catch (Throwable $e) {
            foreach ($failedDeployments as $id => $original) {
                $restore->deployments()->where('id', $id)->update($original);
            }

            Flux::toast(variant: 'danger', text: __('Deployment retry failed: :message', ['message' => $e->getMessage()]));

            return;
        }

        Flux::toast(variant: 'success', text: __('Deployment retry queued'));
    }

    public function openResetRetainedDatabaseModal(int $restoreId): void
    {
        $restore = $this->authorizeDownload($restoreId);

        $this->resettingRestoreId = $restore->id;
        $resetter = app(RetainedDatabaseResetter::class);
        $failedProjectSlugs = $resetter->failedProjectsWithRetainedDatabase($restore);
        $this->resetVolumeNames = $resetter->volumeNames($restore, $failedProjectSlugs);
        $this->resetVolumeName = '';
        $this->showResetRetainedDatabaseModal = true;
    }

    public function closeResetRetainedDatabaseModal(): void
    {
        $this->showResetRetainedDatabaseModal = false;
        $this->resettingRestoreId = null;
        $this->resetVolumeNames = [];
        $this->resetVolumeName = '';
    }

    public function resetRetainedDatabase(int $restoreId): void
    {
        $restore = $this->authorizeDownload($restoreId);

        $expected = $this->resetVolumeNames[0] ?? null;
        if ($expected !== null) {
            $typed = $this->resetVolumeName;
            if ($typed !== $expected) {
                Flux::toast(variant: 'danger', text: __('Type the volume name to confirm before resetting.'));

                return;
            }
        }

        $resetter = app(RetainedDatabaseResetter::class);
        $failedProjectSlugs = $resetter->failedProjectsWithRetainedDatabase($restore);

        $result = $resetter->resetRetainedDatabase($restore, $failedProjectSlugs);

        if (($result['refused'] ?? false) === true) {
            Flux::toast(variant: 'danger', text: (string) ($result['message'] ?? __('Cannot reset retained database')));

            return;
        }

        if (($result['removed'] ?? 0) > 0) {
            $restore
                ->deployments()
                ->where('status', DeploymentStatus::FAILED)
                ->where(function ($query) {
                    $query->where('error', 'like', '%not retryable%')
                        ->orWhere('error', 'like', '%failed to populate volume%')
                        ->orWhere('log_tail', 'like', '%failed to populate volume%');
                })
                ->update(['error' => null]);

            $this->closeResetRetainedDatabaseModal();
            $this->retryDeployment($restore->id);

            return;
        }

        Flux::toast(variant: 'info', text: __('No retained database volumes were removed'));
    }


    #[Computed]
    public function friendlyLabel(): string
    {
        $labels = $this->composeProjectLabelsFor($this->deployment->restore);

        return $labels[$this->deployment->project] ?? 'unknown-compose-project';
    }
};
?>

<section class="w-full">
    <div class="mb-4">
        <flux:heading level="1" class="mb-1">{{ __('Deployment') }}</flux:heading>
        <flux:subheading>{{ $server->name }}</flux:subheading>
        <div class="mt-2 flex flex-wrap items-center gap-3">
            <flux:link :href="route('restores.create', ['restore' => $deployment->restore_id])" wire:navigate>
                {{ __('Restore #:id', ['id' => $deployment->restore_id]) }} · {{ \App\Support\LocalTime::format($deployment->restore->created_at) }}
            </flux:link>
            <flux:link :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}</flux:link>
        </div>
    </div>

    @php
        $deployment = $this->deployment;
        $isInFlight = in_array($deployment->status, [DeploymentStatus::PENDING, DeploymentStatus::RUNNING], true);
        $label = $this->friendlyLabel;
    @endphp

    <flux:card class="space-y-4">
        <div class="flex items-center gap-2">
            @if ($isInFlight)
                <x-ops.in-flight variant="row" :label="$label" :badgeLabel="$deployment->status->label()" :badgeColor="$deployment->status->badgeColor()" class="ml-2" data-test="deployment-status-{{ $deployment->status->value }}" />
            @else
                <span class="font-medium text-sm">{{ $label }}</span>
                <flux:badge :color="$deployment->status->badgeColor()" class="ml-2" data-test="deployment-status-{{ $deployment->status->value }}">
                    {{ $deployment->status->label() }}
                </flux:badge>
            @endif
        </div>

        @if ($deployment->project !== null && $deployment->project !== '')
            <flux:text size="xs" class="text-text-muted" data-test="deployment-project">
                {{ $deployment->project }}
            </flux:text>
        @endif

        @if ($deployment->phase !== null)
            <flux:text size="xs" class="text-text-muted" data-test="deployment-phase">
                {{ $deployment->phase->label() }}
            </flux:text>
        @endif

        @if ($deployment->deploy_path)
            <flux:text size="sm" class="block whitespace-pre-wrap break-words font-mono text-recovery-teal" data-test="deploy-path">
                {{ $deployment->deploy_path }}
            </flux:text>
        @endif

        @if ($deployment->error)
            <flux:text size="xs" class="text-red-600 dark:text-red-400 whitespace-pre-wrap break-all min-w-0 max-h-24 overflow-y-auto" data-test="deployment-error">
                {{ $deployment->error }}
            </flux:text>
        @endif

        @if ($deployment->log_tail)
            <pre class="font-mono text-xs whitespace-pre-wrap break-all min-w-0 max-h-48 overflow-y-auto" data-test="deployment-log-tail">{{ $deployment->log_tail }}</pre>
        @endif

        @php
            $restore = $this->deployment->restore;
            $resetRetained = $deployment->status === DeploymentStatus::FAILED && ($deployment->error || $deployment->log_tail) && (\App\Services\Deploy\RetainedDatabaseResetter::isRetainedDatabaseError((string) ($deployment->error ?? '')) || \App\Services\Deploy\RetainedDatabaseResetter::isStaleBindVolumeError((string) ($deployment->error ?? '') . "\n" . (string) ($deployment->log_tail ?? '')));
        @endphp

        @if ($resetRetained)
            <flux:button variant="outline" size="sm" class="mt-2" wire:click="openResetRetainedDatabaseModal({{ $restore->id }})" data-test="reset-retained-database">
                {{ __('Reset retained database') }}
            </flux:button>
        @endif

        @if ($deployment->status === DeploymentStatus::FAILED)
            <flux:button variant="outline" size="sm" class="mt-2" wire:click="retryDeployment({{ $restore->id }})" data-test="retry-deployment">
                {{ __('Retry deployment') }}
            </flux:button>
        @endif

        @if ($deployment->status === DeploymentStatus::SUCCEEDED)
            <flux:text size="xs" class="text-text-muted" data-test="deployment-no-actions">
                {{ __('No actions — this deployment succeeded') }}
            </flux:text>
        @endif
    </flux:card>

    {{-- Reset retained database confirmation modal (shared) --}}
    @include('partials.reset-retained-database-modal')
</section>