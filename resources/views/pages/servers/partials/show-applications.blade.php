            <flux:heading level="2" class="mb-3">{{ __('Applications') }}</flux:heading>

            @if ($this->applications->isNotEmpty())
                <x-table-scroll :label="__('Applications')" data-test="applications-table">
                    <flux:table class="min-w-[40rem] lg:min-w-full">
                        <flux:table.columns>
                            <flux:table.column>{{ __('Name') }}</flux:table.column>
                            <flux:table.column>{{ __('Container / image') }}</flux:table.column>
                            <flux:table.column class="w-48 bg-white dark:bg-midnight-navy" sticky>{{ __('Actions') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @php
                                // Group applications by (compose_project, compose_working_dir) using NUL separator
                                // Applications with null compose_project are "standalone" and render without a header
                                $stacked = $this->applications->filter(fn($app) => $app->compose_project !== null)->groupBy(fn($app) => \App\Models\ComposeStack::keyFor((string) $app->compose_project, $app->compose_working_dir));
                                $standalone = $this->applications->filter(fn($app) => $app->compose_project === null);
                                // Computed stack labels keyed by project\0working_dir
                                $stackLabels = $this->stackLabels;
                            @endphp

                            {{-- Render each compose stack with a header --}}
                            @foreach ($stacked as $key => $apps)
                                @php
                                    // Key is project\0working_dir
                                    $keyParts = explode("\0", $key, 2);
                                    $composeProject = $keyParts[0] ?? '';
                                    $composeWorkingDir = $keyParts[1] ?? '';
                                    $serviceCount = $apps->count();
                                    // Check if this stack is excluded by checking the first app in the stack
                                    $firstApp = $apps->first();
                                    $isStackExcluded = $firstApp && $this->exclusionSet->matchingStackExclusion($firstApp) !== null;
                                    // Get computed stack label, fall back to raw project if not found
                                    $computedLabel = $stackLabels[$key] ?? $composeProject;
                                    // Look up the stack metadata row once from the preloaded map
                                    $stackRecords = $this->stackRecords;
                                    $stack = $stackRecords[$key] ?? null;
                                    $hasOverride = $stack && $stack->name_override !== null;
                                    // Display label: override if set, otherwise computed
                                    $displayLabel = $hasOverride ? $stack->name_override : $computedLabel;
                                    // Check if we're editing this stack
                                    $stackKey = \App\Models\ComposeStack::keyFor($composeProject, $composeWorkingDir);
                                    $isEditingStack = $this->editingStackKey === $stackKey;
                                @endphp
                                <flux:table.row :key="'stack-header-'.crc32($key)" data-test="compose-stack-header" class="bg-zinc-50 dark:bg-zinc-800/50">
                                    <flux:table.cell colspan="3" class="px-3 py-2 font-medium">
                                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                                            <div class="flex items-center gap-2">
                                                <flux:icon.server-stack variant="mini" class="text-zinc-500 dark:text-zinc-400 shrink-0" />
                                                @if ($isEditingStack)
                                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-2 w-full sm:w-auto">
                                                        <div class="flex flex-col w-full sm:w-auto flex-1">
                                                            <flux:input wire:model.live="editingStackName" class="w-full" data-test="stack-name-input" />
                                                            @if ($this->editingStackNameHint !== null)
                                                                <flux:text class="mt-1 text-sm text-red-600 dark:text-red-400" data-test="stack-name-hint">{{ $this->editingStackNameHint }}</flux:text>
                                                            @endif
                                                        </div>
                                                        <flux:button wire:click="saveStackName" variant="primary" size="sm" class="w-full sm:w-auto" data-test="stack-save">
                                                            {{ __('Save') }}
                                                        </flux:button>
                                                        <flux:button wire:click="cancelEditingStack" variant="outline" size="sm" class="w-full sm:w-auto" data-test="stack-cancel">
                                                            {{ __('Cancel') }}
                                                        </flux:button>
                                                        @if ($hasOverride)
                                                            <flux:button wire:click="resetStackName(@js($composeProject), @js($composeWorkingDir))" variant="outline" size="sm" class="w-full sm:w-auto" data-test="stack-reset">
                                                                {{ __('Reset') }}
                                                            </flux:button>
                                                        @endif
                                                    </div>
                                                @else
                                                    <div class="flex items-center gap-2">
                                                        <span class="font-medium text-zinc-800 dark:text-white">{{ $displayLabel }}</span>
                                                        @if ($composeProject !== '' || $composeWorkingDir !== '')
                                                            <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 ml-2" title="{{ $composeProject }}{{ $composeWorkingDir !== '' ? ' (' . $composeWorkingDir . ')' : '' }}">{{ $composeProject }}{{ $composeWorkingDir !== '' ? ' (' . $composeWorkingDir . ')' : '' }}</flux:text>
                                                        @endif
                                                    </div>
                                                    @if ($hasOverride)
                                                        <flux:badge color="emerald" size="xs" class="shrink-0">{{ __('Custom') }}</flux:badge>
                                                    @endif
                                                @endif
                                                @if ($isStackExcluded)
                                                    <flux:badge color="amber" size="sm" class="shrink-0">
                                                        {{ __('Excluded from backups') }}
                                                    </flux:badge>
                                                @endif
                                            </div>
                                            <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:gap-2">
                                                <flux:badge color="indigo" size="sm" class="shrink-0">
                                                    {{ $serviceCount }} {{ Str::plural(__('service'), $serviceCount) }}
                                                </flux:badge>
                                                @if (!$isEditingStack)
                                                    {{-- Exclude/Include stack action --}}
                                                    @if ($isStackExcluded)
                                                        <flux:button wire:click="confirmIncludeStack(@js($composeProject), @js($composeWorkingDir))" variant="outline" size="sm" data-test="stack-include-backups" icon="archive-box">
                                                            {{ __('Include in backups') }}
                                                        </flux:button>
                                                    @else
                                                        <flux:button wire:click="confirmExcludeStack(@js($composeProject), @js($composeWorkingDir))" variant="outline" size="sm" data-test="stack-exclude-backups" icon="archive-box">
                                                            {{ __('Exclude from backups') }}
                                                        </flux:button>
                                                    @endif
                                                    {{-- Edit stack name action --}}
                                                    <flux:button wire:click="startEditingStack(@js($composeProject), @js($composeWorkingDir))" variant="outline" size="sm" data-test="stack-edit" icon="pencil" class="shrink-0" aria-label="{{ __('Rename stack') }}" title="{{ __('Rename stack') }}"></flux:button>
                                                @endif
                                            </div>
                                        </div>
                                    </flux:table.cell>
                                </flux:table.row>

                                @foreach ($apps as $application)
                                    <x-application-row :application="$application" :isStacked="true" :editingApplicationId="$this->editingApplicationId" :editingName="$this->editingName" :editingNameHint="$this->editingNameHint" :pendingIdentityProposals="$this->pendingIdentityProposals" :identityCandidateSelection="$this->identityCandidateSelection" :isExcluded="$this->exclusionSet->excludes($application)" />
                                @endforeach
                            @endforeach

                            {{-- Render standalone applications (no compose_project) without a header --}}
                            @foreach ($standalone as $application)
                                <x-application-row :application="$application" :isStacked="false" :editingApplicationId="$this->editingApplicationId" :editingName="$this->editingName" :editingNameHint="$this->editingNameHint" :pendingIdentityProposals="$this->pendingIdentityProposals" :identityCandidateSelection="$this->identityCandidateSelection" :isExcluded="$this->exclusionSet->excludes($application)" />
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </x-table-scroll>

                {{-- Consolidated identity label hint for applications without stable identity --}}
                @if ($this->applicationsWithoutIdentityKey->isNotEmpty())
                    <flux:text class="mt-3 text-sm text-zinc-500 dark:text-zinc-400" data-test="identity-label-hint">
                        {{ __('No stable identity label: :names. Add com.stratum.application to their compose service labels, then re-scan.', ['names' => $this->applicationsWithoutIdentityKey->take(5)->map(fn($app) => $app->displayName())->join(', ') . ($this->applicationsWithoutIdentityKey->count() > 5 ? ' and ' . ($this->applicationsWithoutIdentityKey->count() - 5) . ' more' : '')]) }}
                    </flux:text>
                @endif
            @endif

            @if ($this->mountlessApplications->isNotEmpty())
                <details class="mt-4" data-test="no-mounts-section">
                    <summary class="cursor-pointer text-sm font-medium text-zinc-700 dark:text-zinc-300">
                        {{ __('No mounts (:count)', ['count' => $this->mountlessApplications->count()]) }}
                    </summary>

                    <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                        {{ __("No mounts — nothing to back up; the app's compose definition rides every backup.") }}
                    </flux:text>

                    <div class="mt-3 space-y-2">
                        @foreach ($this->mountlessApplications as $application)
                            <div class="flex items-center gap-2" data-test="no-mount-app-{{ $application->id }}">
                                <span class="text-sm text-zinc-800 dark:text-zinc-200">{{ $application->displayName() }}</span>
                                <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ \App\Support\BadgeColors::classFor('zinc') }} bg-transparent">
                                    {{ __('No mounts') }}
                                </flux:badge>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif
