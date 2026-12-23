<?php

use App\Enums\DeploymentStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\ComposeStack;
use App\Services\StorageDiscovery\ApplicationNaming;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Deployments')] class extends Component {
    use WithPagination;

    #[Url(as: 'server', history: true)]
    public ?int $server = null;

    #[Url(as: 'status', history: true)]
    public ?string $status = null;

    // Aliases accepted from callers/tests.
    public ?int $serverId = null;

    public ?string $statusFilter = null;

    public function mount(): void
    {
        if ($this->server === null && $this->serverId !== null) {
            $this->server = $this->serverId;
        }
        if ($this->status === null && $this->statusFilter !== null) {
            $this->status = $this->statusFilter;
        }
    }

    public function updatedServer(): void
    {
        $this->serverId = $this->server;
        $this->resetPage();
    }

    public function updatedServerId(): void
    {
        if ($this->server === null) {
            $this->server = $this->serverId;
        }
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->statusFilter = $this->status;
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        if ($this->status === null) {
            $this->status = $this->statusFilter;
        }
        $this->resetPage();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Server>
     */
    #[Computed]
    public function servers(): \Illuminate\Support\Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->orderBy('name')
            ->get();
    }

    /**
     * @return LengthAwarePaginator<int, Deployment>
     */
    #[Computed]
    public function deployments(): LengthAwarePaginator
    {
        $query = Deployment::query()
            ->join('restores', 'restores.id', '=', 'deployments.restore_id')
            ->join('servers', 'servers.id', '=', 'restores.server_id')
            ->where('servers.user_id', Auth::id())
            ->select('deployments.*')
            ->with(['restore.server', 'restore.backup.server'])
            ->orderByDesc('deployments.created_at')
            ->orderByDesc('deployments.id');

        if ($this->server !== null) {
            $query->where('restores.server_id', $this->server);
        }

        if ($this->status !== null && $this->status !== '') {
            $query->where('deployments.status', $this->status);
        }

        return $query->paginate(25);
    }

    public function friendlyLabel(Deployment $deployment): string
    {
        $restore = $deployment->restore;
        $backup = $restore?->backup;
        $server = $backup?->server;

        if ($server === null) {
            return (string) ($deployment->project ?? '');
        }

        $server->loadMissing('applications');

        $labels = ApplicationNaming::projectLabels(
            $server->getKey(),
            ApplicationNaming::factsFor($server->applications),
        );

        $label = $labels[$deployment->project] ?? ($deployment->project ?? '');

        $stack = ComposeStack::query()
            ->where('server_id', $server->id)
            ->where('compose_project', $deployment->project)
            ->first();

        if ($stack !== null && is_string($stack->name_override) && $stack->name_override !== '') {
            $label = $stack->name_override;
        }

        return (string) $label;
    }
};
?>
<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Deployments') }}</flux:heading>
            <flux:subheading>{{ __('Deployments across your servers, newest first') }}</flux:subheading>
        </div>
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-4">
        <flux:select wire:model.live="server" data-test="deployments-server-filter">
            <flux:select.option value="">{{ __('All servers') }}</flux:select.option>
            @foreach ($this->servers as $serverOption)
                <flux:select.option :value="$serverOption->id">
                    {{ $serverOption->name }}
                </flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="status" data-test="deployments-status-filter">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            @foreach (\App\Enums\DeploymentStatus::cases() as $statusOption)
                <flux:select.option :value="$statusOption->value">
                    {{ $statusOption->label() }}
                </flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @if ($this->deployments->total() === 0)
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-border px-6 py-16 text-center" data-test="deployments-empty-state">
            <flux:icon.rocket-launch variant="solid" class="size-10 text-text-muted" />

            <flux:heading level="2" class="mt-4">{{ __('No deployments yet.') }}</flux:heading>
        </div>
    @else
        <x-table-scroll class="mt-6" :label="__('Deployments')">
            <flux:table class="min-w-[48rem] lg:min-w-full">
                <flux:table.columns>
                    <flux:table.column>{{ __('Server') }}</flux:table.column>
                    <flux:table.column>{{ __('Compose project') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column>{{ __('Phase') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Time') }}</flux:table.column>
                    <flux:table.column align="end" sticky class="bg-white dark:bg-midnight-navy"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->deployments as $deployment)
                        @php
                            $server = $deployment->restore?->server;
                            $isInFlight = in_array($deployment->status, [DeploymentStatus::PENDING, DeploymentStatus::RUNNING], true);
                            $label = $this->friendlyLabel($deployment);
                        @endphp
                        <flux:table.row :key="$deployment->id">
                            <flux:table.cell>
                                @if ($server !== null)
                                    {{ $server->name }}
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                {{ $label }}
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($isInFlight)
                                    <x-ops.in-flight variant="row" :label="$label" :badgeLabel="$deployment->status->label()" :badgeColor="$deployment->status->badgeColor()" />
                                @else
                                    <flux:badge :color="$deployment->status->badgeColor()">
                                        {{ $deployment->status->label() }}
                                    </flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                {{ $deployment->phase?->label() ?? '—' }}
                            </flux:table.cell>
                            <flux:table.cell align="end" class="whitespace-nowrap">
                                {{ $deployment->created_at?->diffForHumans() ?? '—' }}
                            </flux:table.cell>
                            <flux:table.cell align="end" sticky class="whitespace-nowrap bg-white dark:bg-midnight-navy">
                                <flux:link :href="route('servers.deployments.show', [$server, $deployment])" wire:navigate>
                                    {{ __('View') }}
                                    <flux:icon name="chevron-right" size="xs" class="shrink-0 opacity-60" aria-hidden="true" />
                                </flux:link>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </x-table-scroll>

        @if ($this->deployments->hasPages())
            <div class="mt-4">
                {{ $this->deployments->links() }}
            </div>
        @endif
    @endif
</section>