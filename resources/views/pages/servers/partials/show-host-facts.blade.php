            <flux:heading level="2" class="mb-3">{{ __('Host facts') }}</flux:heading>

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('OS') }}</flux:text>
                    <flux:heading level="3" class="mt-1">{{ $this->hostFact->os ?? __('Unknown') }}
                    </flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Kernel') }}</flux:text>
                    <flux:heading level="3" class="mt-1 truncate">{{ $this->hostFact->kernel ?? __('Unknown') }}
                    </flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Docker version') }}
                    </flux:text>
                    <flux:heading level="3" class="mt-1">{{ $this->hostFact->docker_version ?? __('Unknown') }}
                    </flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Last probed') }}
                    </flux:text>
                    <flux:heading level="3" class="mt-1">
                        {{ $this->hostFact->probed_at?->diffForHumans() ?? __('Never') }}</flux:heading>
                </flux:card>
            </div>

            <x-table-scroll class="mt-6" :label="__('Disk layout')">
                <flux:table class="min-w-[48rem] lg:min-w-full">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Disk layout') }}</flux:table.column>
                        <flux:table.column>{{ __('Mount') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Used') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Avail') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Use %') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($this->diskLayoutReadings['rows'] as $row)
                            <flux:table.row>
                                <flux:table.cell>{{ $row['filesystem'] ?? '' }}</flux:table.cell>
                                <flux:table.cell>{{ $row['mounted_on'] ?? '' }} @if ($row['is_shared'] ?? false)
                                        <flux:badge data-test="shared-mount-badge" size="sm" class="ml-2 align-middle" title="Host-managed — back up at the source host" color="slate">{{ ($row['shared_source_host'] ?? null) !== null ? 'Shared · ' . $row['shared_source_host'] : 'Shared' }}</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">{{ $row['size'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['used'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['avail'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['use_percent'] ?? '' }}</flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="6">{{ __('No disk layout facts recorded.') }}
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </x-table-scroll>
            <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400" data-test="disk-layout-measured-at">
                @if ($this->diskLayoutReadings['measured_at'] !== null)
                    {{ __('Usage measured :age', ['age' => $this->diskLayoutReadings['measured_at']->diffForHumans()]) }}
                @else
                    {{ __('Usage from the last scan, :age', ['age' => $this->hostFact->probed_at?->diffForHumans() ?? __('unknown')]) }}
                @endif
            </flux:text>
