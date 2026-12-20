    @if ($this->hostFact?->is_proxmox_guest && count($this->flaggedItems) > 0)
        <div class="mt-10">
            <div class="mb-3 flex flex-col items-start gap-2 sm:flex-row sm:items-center sm:justify-between">
                <flux:heading level="2">{{ __('Disk layout advisories') }}</flux:heading>
                <flux:badge color="amber" size="lg">{{-- blade-formatter-disable --}}{{ __('⚠') }} {{ count($this->flaggedItems) }} {{ Str::plural('item', count($this->flaggedItems)) }} on the {{ __('vzdump') }} disk{{-- blade-formatter-enable --}}</flux:badge>
            </div>

            @foreach ($this->flaggedItems as $flaggedItem)
                @php
                    $advisory = $this->diskLayoutAdvisories->firstWhere('storage_item_id', $flaggedItem->id);
                    $item = $flaggedItem;
                    $poolNames = $this->hostFact?->proxmox_storage_pools ?? [];
                    $lifecycleSteps = [\App\Enums\DiskLayoutAdvisoryStatus::DETECTED, \App\Enums\DiskLayoutAdvisoryStatus::SCRIPT_GENERATED, \App\Enums\DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN, \App\Enums\DiskLayoutAdvisoryStatus::RESTORE_VERIFIED];
                    $currentStepIndex = $advisory !== null ? array_search($advisory->status, $lifecycleSteps, true) : false;
                @endphp

                <flux:card class="mb-4 overflow-hidden">
                    <div class="p-4">
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                            <div class="min-w-0">
                                <flux:heading level="3" class="break-words">{{ $item->name }}</flux:heading>
                                <flux:text class="break-all">{{ $item->mount_path }}</flux:text>
                            </div>
                            @if ($advisory !== null)
                                <flux:badge :color="$advisory->status->badgeColor()" size="lg" class="shrink-0">
                                    {{ $advisory->status->label() }}
                                </flux:badge>
                            @endif
                        </div>

                        @unless ($advisory === null || $advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::STALE)
                            <div class="-mx-4 overflow-x-auto px-4 focus-visible:ring-2 focus-visible:ring-blue-500" data-test="advisory-stepper-scroll" tabindex="0" role="region" aria-label="{{ __('Advisory lifecycle') }}">
                                <div class="mt-4 flex min-w-max items-center gap-2 text-sm text-zinc-500">
                                    @foreach ($lifecycleSteps as $stepIndex => $step)
                                        @php $isDone = $currentStepIndex !== false && $currentStepIndex >= $stepIndex; @endphp
                                        <span :class="$isDone ? 'text-zinc-900 dark:text-white' : ''">
                                            @if ($isDone)
                                                <flux:icon.check-circle variant="mini" class="text-recovery-teal" />
                                            @else
                                                <flux:icon.circle variant="mini" class="text-zinc-300" />
                                            @endif
                                            {{ $step->label() }}
                                        </span>
                                        @if (!$loop->last)
                                            <flux:icon.arrow-right variant="mini" class="text-zinc-300" />
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                        @endunless

                        @if ($advisory !== null && $advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::STALE)
                            <flux:callout variant="warning" class="mt-4" icon="exclamation-triangle">
                                <flux:callout.heading>{{ __('This advisory has gone stale.') }}</flux:callout.heading>
                                <flux:callout.text>
                                    {{ __('The underlying classification or host facts may have changed. Re-check before re-running any scripts.') }}
                                </flux:callout.text>
                            </flux:callout>
                        @endif

                        @if ($advisory !== null && $advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::DETECTED)
                            <div class="mt-4 space-y-3">
                                <p class="text-sm text-zinc-600 dark:text-zinc-400">
                                    {{ __('This path is DERIVED/REGENERATABLE and shares a disk with the vzdump system disk. Generating a migration script will move it onto a dedicated disk excluded from backup.') }}
                                </p>

                                <div class="flex flex-wrap items-center gap-2">
                                    @if (count($poolNames) > 0)
                                        <flux:select wire:model="selectedPool.{{ $advisory->id }}" dusk="storage-pool-{{ $advisory->id }}" class="w-64">
                                            @foreach ($poolNames as $pool)
                                                <flux:select.option value="{{ $pool }}">{{ $pool }}
                                                </flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:button wire:click="generateScript({{ $advisory->id }})" variant="primary" data-test="generate-script-{{ $advisory->id }}">
                                            {{ __('Generate migration script') }}
                                        </flux:button>
                                    @else
                                        <flux:input wire:model.live="selectedPool.{{ $advisory->id }}" placeholder="{{ __('Enter the zfs or lvm pool name on which we can create new volume here') }}" class="w-64" data-test="storage-pool-input-{{ $advisory->id }}" />
                                        <flux:button wire:click="generateScript({{ $advisory->id }})" variant="primary" :disabled="($selectedPool[$advisory->id] ?? '') === ''" data-test="generate-script-{{ $advisory->id }}">
                                            {{ __('Generate migration script') }}
                                        </flux:button>
                                    @endif
                                </div>
                            </div>
                        @endif

                        @if ($advisory !== null && $advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::SCRIPT_GENERATED)
                            <div class="mt-4 space-y-4">
                                <div class="flex flex-wrap items-center gap-2">
                                    @if (count($poolNames) > 0)
                                        <flux:select wire:model="selectedPool.{{ $advisory->id }}" dusk="storage-pool-{{ $advisory->id }}" class="w-64">
                                            @foreach ($poolNames as $pool)
                                                <flux:select.option value="{{ $pool }}">{{ $pool }}
                                                </flux:select.option>
                                            @endforeach
                                        </flux:select>
                                    @else
                                        <flux:input wire:model.live="selectedPool.{{ $advisory->id }}" placeholder="{{ __('Enter the zfs or lvm pool name on which we can create new volume here') }}" class="w-64" data-test="storage-pool-input-{{ $advisory->id }}" />
                                    @endif
                                    <flux:button wire:click="regenerateScript({{ $advisory->id }})" variant="outline" size="sm" :disabled="($selectedPool[$advisory->id] ?? '') === ''" data-test="regenerate-script-{{ $advisory->id }}">
                                        {{ __('Regenerate script') }}
                                    </flux:button>
                                </div>

                                {{-- Step 1: Host Script Card --}}
                                <flux:card class="p-4">
                                    <div class="mb-2 flex items-center justify-between">
                                        <flux:heading level="4" class="mb-0">
                                            {{ __('Host script — run on the Proxmox host (PVE)') }}
                                        </flux:heading>
                                        @if ($advisory->host_confirmed_at)
                                            <flux:badge color="emerald" size="sm">
                                                {{ __('Host step confirmed') }}
                                            </flux:badge>
                                        @endif
                                    </div>

                                    {{-- Host script preview --}}
                                    <div x-data="{
                                        copied: false,
                                        copy() {
                                            try {
                                                if (window.isSecureContext && typeof navigator.clipboard?.writeText === 'function') {
                                                    navigator.clipboard.writeText(this.$refs.hostScript.innerText);
                                                    this.copied = true;
                                                    setTimeout(() => this.copied = false, 2000);
                                                } else {
                                                    const ta = document.createElement('textarea');
                                                    ta.value = this.$refs.hostScript.innerText;
                                                    document.body.appendChild(ta);
                                                    ta.select();
                                                    document.execCommand('copy');
                                                    document.body.removeChild(ta);
                                                    this.copied = true;
                                                    setTimeout(() => this.copied = false, 2000);
                                                }
                                            } catch (e) { this.copied = false; }
                                        }
                                    }" class="rounded-lg bg-zinc-900/10 p-4 dark:bg-zinc-900 mb-3">
                                        <pre x-ref="hostScript" class="max-h-72 overflow-y-auto overflow-x-auto whitespace-pre font-mono text-xs leading-relaxed text-zinc-800 dark:text-zinc-100">{{ $advisory->host_script_content ?? $advisory->script_content }}</pre>
                                    </div>

                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                        <flux:text class="text-xs text-zinc-500">{{-- blade-formatter-disable --}}{{ __('Generated') }}: {{ $advisory->generated_at?->diffForHumans() }}{{-- blade-formatter-enable --}}</flux:text>
                                        <div class="flex flex-wrap gap-2">
                                            <flux:button x-on:click="copy" variant="outline" size="sm" data-test="copy-host-script-{{ $advisory->id }}">
                                                <flux:icon.clipboard variant="mini" />
                                                <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy') }}'"></span>
                                            </flux:button>
                                            @if (!$advisory->host_confirmed_at)
                                                <flux:button wire:click="confirmHostRun({{ $advisory->id }})" variant="primary" size="sm" data-test="confirm-host-{{ $advisory->id }}">
                                                    {{ __('Host step done — continue to guest step') }}
                                                </flux:button>
                                            @endif
                                        </div>
                                    </div>
                                </flux:card>

                                {{-- Step 2: Guest Script Card --}}
                                <flux:card class="p-4" :class="$advisory->host_confirmed_at ? '' : 'opacity-50'">
                                    <div class="mb-2 flex items-center justify-between">
                                        <flux:heading level="4" class="mb-0">
                                            {{ __('Guest script — run inside the VM/LXC') }}
                                        </flux:heading>
                                    </div>

                                    @if (!$advisory->host_confirmed_at)
                                        <flux:callout variant="warning" class="mb-3" icon="exclamation-triangle">
                                            <flux:callout.heading>{{ __('Guest script locked') }}
                                            </flux:callout.heading>
                                            <flux:callout.text>
                                                {{ __('The guest script must not run before the host step — its mkfs target disk will not exist until the hypervisor script creates and attaches it. Confirm the host step first.') }}
                                            </flux:callout.text>
                                        </flux:callout>
                                    @endif

                                    {{-- Guest script preview --}}
                                    <div x-data="{
                                        copied: false,
                                        copy() {
                                            try {
                                                if (window.isSecureContext && typeof navigator.clipboard?.writeText === 'function') {
                                                    navigator.clipboard.writeText(this.$refs.guestScript.innerText);
                                                    this.copied = true;
                                                    setTimeout(() => this.copied = false, 2000);
                                                } else {
                                                    const ta = document.createElement('textarea');
                                                    ta.value = this.$refs.guestScript.innerText;
                                                    document.body.appendChild(ta);
                                                    ta.select();
                                                    document.execCommand('copy');
                                                    document.body.removeChild(ta);
                                                    this.copied = true;
                                                    setTimeout(() => this.copied = false, 2000);
                                                }
                                            } catch (e) { this.copied = false; }
                                        }
                                    }" class="rounded-lg bg-zinc-900/10 p-4 dark:bg-zinc-900 mb-3" :class="$advisory->host_confirmed_at ? '' : 'pointer-events-none'">
                                        <pre x-ref="guestScript" class="max-h-72 overflow-y-auto overflow-x-auto whitespace-pre font-mono text-xs leading-relaxed text-zinc-800 dark:text-zinc-100">{{ $advisory->guest_script_content }}</pre>
                                    </div>

                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                        <flux:text class="text-xs text-zinc-500">{{-- blade-formatter-disable --}}{{ __('Generated') }}: {{ $advisory->generated_at?->diffForHumans() }}{{-- blade-formatter-enable --}}</flux:text>
                                        <div class="flex flex-wrap gap-2">
                                            <flux:button x-on:click="copy" variant="outline" size="sm" data-test="copy-guest-script-{{ $advisory->id }}" :disabled="! $advisory->host_confirmed_at">
                                                <flux:icon.clipboard variant="mini" />
                                                <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy') }}'"></span>
                                            </flux:button>
                                            @if ($advisory->host_confirmed_at)
                                                <flux:modal.trigger name="confirm-run-{{ $advisory->id }}">
                                                    <flux:button variant="primary" data-test="confirm-run-trigger-{{ $advisory->id }}">
                                                        <flux:icon.check variant="mini" />
                                                        {{ __('I\'ve run this') }}
                                                    </flux:button>
                                                </flux:modal.trigger>
                                            @endif
                                        </div>
                                    </div>
                                </flux:card>
                            </div>
                        @endif

                        @if ($advisory !== null && $advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN)
                            <div class="mt-4">
                                <flux:callout variant="success" icon="check-circle">
                                    <flux:callout.heading>{{ __('Marked as run') }}</flux:callout.heading>
                                    <flux:callout.text>
                                        {{ __('You confirmed running this migrations on') }}
                                        {{ \App\Support\LocalTime::format($advisory->confirmed_run_at) }}.
                                        {{ __('Actual restore-safety verification happens during Phase 8.') }}
                                    </flux:callout.text>
                                </flux:callout>

                                @if ($advisory->host_script_content || $advisory->guest_script_content)
                                    <div class="mt-4 space-y-4">
                                        <flux:card class="p-4">
                                            <flux:heading level="4" class="mb-2">
                                                {{ __('Host script — run on the Proxmox host (PVE)') }}</flux:heading>
                                            <pre class="max-h-72 overflow-y-auto overflow-x-auto whitespace-pre rounded-lg bg-zinc-900/10 p-4 font-mono text-xs leading-relaxed text-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">{{ $advisory->host_script_content }}</pre>
                                        </flux:card>
                                        <flux:card class="p-4">
                                            <flux:heading level="4" class="mb-2">
                                                {{ __('Guest script — run inside the VM/LXC') }}</flux:heading>
                                            <pre class="max-h-72 overflow-y-auto overflow-x-auto whitespace-pre rounded-lg bg-zinc-900/10 p-4 font-mono text-xs leading-relaxed text-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">{{ $advisory->guest_script_content }}</pre>
                                        </flux:card>
                                    </div>
                                @elseif ($advisory->script_content)
                                    <pre class="mt-3 max-h-96 overflow-y-auto overflow-x-auto whitespace-pre rounded-lg bg-zinc-900/10 p-4 font-mono text-xs leading-relaxed text-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">{{ $advisory->script_content }}</pre>
                                @endif
                            </div>
                        @endif
                    </div>
                </flux:card>
            @endforeach

            @foreach ($this->diskLayoutAdvisories as $advisory)
                @if ($advisory !== null && $advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::SCRIPT_GENERATED)
                    <flux:modal name="confirm-run-{{ $advisory->id }}" class="max-w-lg">
                        <form wire:submit="confirmRun({{ $advisory->id }})" class="space-y-6">
                            <div>
                                <flux:heading size="lg">{{ __('Run the migration scripts?') }}</flux:heading>
                                <flux:subheading>
                                    {{ __('Confirm you have manually run both the hypervisor script and the guest script for') }}
                                    {{ $advisory->storageItem->name }}.
                                    {{ __('This is an honest-system checkbox, not verification — Phase 8 will verify restore-safety.') }}
                                </flux:subheading>
                            </div>
                            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                                <flux:modal.close>
                                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>
                                <flux:button variant="primary" type="submit" data-test="confirm-run-{{ $advisory->id }}">
                                    {{ __('I\'ve run this') }}
                                </flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endif
            @endforeach
        </div>
    @endif
