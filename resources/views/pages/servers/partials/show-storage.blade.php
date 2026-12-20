        <flux:heading level="2" class="mb-3">{{ __('Storage') }}</flux:heading>

        <x-table-scroll :label="__('Storage items')">
            <flux:table class="min-w-[48rem] lg:min-w-full">
                <flux:table.columns>
                    <flux:table.column>{{ __('Application') }}</flux:table.column>
                    <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                    <flux:table.column sticky class="bg-white dark:bg-midnight-navy">{{ __('Type') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->nonStaleItems as $item)
                        <flux:table.row :key="$item->id">
                            <flux:table.cell>{{ $item->application?->displayName() ?? '—' }}</flux:table.cell>
                            <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                            <flux:table.cell>{{ $this->volumeDisplayName($item) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                <x-storage-size :item="$item" />
                            </flux:table.cell>
                            <flux:table.cell sticky class="bg-white dark:bg-midnight-navy">
                                <x-storage-type :item="$item" />
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        @if ($this->staleItems->isEmpty())
                            <flux:table.row>
                                <flux:table.cell colspan="5">{{ __('No storage items discovered yet.') }}
                                </flux:table.cell>
                            </flux:table.row>
                        @endif
                    @endforelse

                    @if ($this->staleItems->isNotEmpty())
                        <x-stale-badge variant="heading" />
                        @foreach ($this->staleItems as $item)
                            @php
                                $canDismiss = $item->application ? in_array($item->application->id, $this->dismissibleApplicationIds, true) : false;
                                $classification = $item->classifications->sortByDesc('created_at')->first();
                            @endphp
                            <flux:table.row :key="$item->id" data-test="stale-item">
                                <flux:table.cell>{{ $item->application?->displayName() ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                                <flux:table.cell>{{ $this->volumeDisplayName($item) }}</flux:table.cell>
                                <flux:table.cell align="end">
                                    <x-storage-size :item="$item" />
                                </flux:table.cell>
                                <flux:table.cell sticky class="bg-white dark:bg-midnight-navy">
                                    <div class="flex flex-col gap-1">
                                        <x-storage-type :item="$item" />
                                        <x-stale-badge />
                                        @if ($classification)
                                            <div class="font-mono text-xs text-zinc-500 dark:text-zinc-400">{{-- blade-formatter-disable --}}{{ $classification->data_nature->label() }} / {{ $classification->tier->label() }}{{-- blade-formatter-enable --}}</div>
                                        @endif
                                        @if ($item->stale_since)
                                            <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">{{-- blade-formatter-disable --}}{{ __('Stale since') }} {{ \App\Support\LocalTime::format($item->stale_since, 'M j, Y') }}{{-- blade-formatter-enable --}}</flux:text>
                                        @endif
                                        @if ($canDismiss && $item->application)
                                            <x-row-action danger icon="trash" wire:click="confirmDismissApplication({{ $item->application->id }})" data-test="application-dismiss">
                                                {{ __('Dismiss') }}
                                            </x-row-action>
                                        @endif
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    @endif
                </flux:table.rows>
            </flux:table>
        </x-table-scroll>
