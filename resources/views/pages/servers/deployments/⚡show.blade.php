<?php

use App\Enums\DeploymentStatus;
use App\Livewire\Concerns\ProvidesRestoreArtifacts;
use App\Models\Deployment;
use App\Models\Server;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Deployment')] class extends Component
{
    use ProvidesRestoreArtifacts;

    public Server $server;

    public Deployment $deployment;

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
    </flux:card>
</section>