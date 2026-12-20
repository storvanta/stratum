<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Design system')] class extends Component {};
?>

@php
    abort_unless(config('design-system.showcase_enabled') || app()->isLocal(), 404);

    $tokens = [
        'surface' => 'bg-surface',
        'surface-secondary' => 'bg-surface-secondary',
        'surface-elevated' => 'bg-surface-elevated',
        'surface-sunken' => 'bg-surface-sunken',
        'text-primary' => 'bg-text-primary',
        'text-secondary' => 'bg-text-secondary',
        'text-muted' => 'bg-text-muted',
        'border' => 'bg-border',
        'border-strong' => 'bg-border-strong',
        'interactive' => 'bg-interactive',
        'success' => 'bg-success',
        'success-accent' => 'bg-success-accent',
        'warning' => 'bg-warning',
        'warning-accent' => 'bg-warning-accent',
        'danger' => 'bg-danger',
        'danger-accent' => 'bg-danger-accent',
        'information' => 'bg-information',
        'tier-explicit' => 'bg-tier-explicit',
        'tier-confident' => 'bg-tier-confident',
        'tier-likely' => 'bg-tier-likely',
        'tier-unknown' => 'bg-tier-unknown',
        'nature-persistent' => 'bg-nature-persistent',
        'nature-regeneratable' => 'bg-nature-regeneratable',
        'nature-derived' => 'bg-nature-derived',
        'nature-not-backable' => 'bg-nature-not-backable',
        'nature-unresolved' => 'bg-nature-unresolved',
        'recovery-low' => 'bg-recovery-low',
        'recovery-medium' => 'bg-recovery-medium',
        'recovery-good' => 'bg-recovery-good',
        'recovery-excellent' => 'bg-recovery-excellent',
        'check-backup-completed' => 'bg-check-backup-completed',
        'check-integrity-checked' => 'bg-check-integrity-checked',
        'check-restore-verified' => 'bg-check-restore-verified',
    ];

    $light = [
        'surface' => '#F4F7FB',
        'surface-secondary' => '#FFFFFF',
        'surface-elevated' => '#FFFFFF',
        'surface-sunken' => '#EEF2F7',
        'text-primary' => '#1E293B',
        'text-secondary' => '#475569',
        'text-muted' => '#64748B',
        'border' => '#DCE4EE',
        'border-strong' => '#CBD5E1',
        'interactive' => '#2563EB',
        'success' => '#10796B',
        'success-accent' => '#36C7B7',
        'warning' => '#B45309',
        'warning-accent' => '#F59E0B',
        'danger' => '#DC2626',
        'danger-accent' => '#EF4444',
        'information' => '#2563EB',
        'tier-explicit' => '#10796B',
        'tier-confident' => '#2563EB',
        'tier-likely' => '#B45309',
        'tier-unknown' => '#DC2626',
        'nature-persistent' => '#166534',
        'nature-regeneratable' => '#B45309',
        'nature-derived' => '#475569',
        'nature-not-backable' => '#6D28D9',
        'nature-unresolved' => '#DC2626',
        'recovery-low' => '#DC2626',
        'recovery-medium' => '#B45309',
        'recovery-good' => '#2563EB',
        'recovery-excellent' => '#10796B',
        'check-backup-completed' => '#2563EB',
        'check-integrity-checked' => '#10796B',
        'check-restore-verified' => '#166534',
    ];
@endphp

<section class="w-full">

    <flux:heading level="1">Design system</flux:heading>
    <flux:subheading>The internal demonstration of the Storvanta design system - tokens, type, primitives, and the Stage B shared components.</flux:subheading>

    <div class="mt-8">
        <flux:heading level="2">Token palette</flux:heading>
        <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6">
            @foreach ($tokens as $name => $class)
                <div class="flex items-center gap-3">
                    <div class="{{ $class }} size-12 rounded-lg"></div>
                    <div class="min-w-0">
                        <div class="text-sm font-medium text-text-primary">{{ $name }}</div>
                        <div class="text-xs text-text-muted {{ $name === 'recovery-excellent' ? 'text-recovery-excellent' : '' }}">{{ $light[$name] ?? '' }}</div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    <div class="mt-8">
        <flux:heading level="2">Type scale</flux:heading>
        <div class="mt-4 space-y-2">
            <h1 class="text-h1 font-h1 leading-h1 tracking-h1">Heading 24/600</h1>
            <h2 class="text-h2 font-h2 leading-h2 tracking-h2">Heading 20/600</h2>
            <h3 class="text-h3 font-h3 leading-h3 tracking-h3">Heading 18/600</h3>
            <h4 class="text-h4 font-h4 leading-h4 tracking-h4">Heading 14/500</h4>
            <p class="text-body font-body leading-body tracking-body">Body text sample</p>
            <p class="text-secondary font-secondary leading-secondary tracking-secondary">Secondary text sample</p>
            <p class="text-label font-label leading-label tracking-label">Label text sample</p>
            <p class="text-button font-button leading-button tracking-button">Button text sample</p>
            <p class="text-numeric-data font-numeric-data leading-numeric-data tracking-numeric-data">123.45</p>
            <p class="text-numeric-data-display font-numeric-data-display leading-numeric-data-display tracking-numeric-data-display">82</p>
            <p class="text-technical-value font-technical-value leading-technical-value tracking-technical-value">/var/lib/data</p>
            <p class="text-code font-code leading-code tracking-code">composer test</p>
        </div>
    </div>

    <div class="mt-8">
        <flux:heading level="2">Flux primitives</flux:heading>

        <div class="mt-4 space-y-4">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm text-text-muted w-20">Buttons</span>
                <flux:button variant="primary" size="sm">Primary</flux:button>
                <flux:button variant="primary">Primary</flux:button>
                <flux:button variant="outline" size="sm">Outline</flux:button>
                <flux:button variant="outline">Outline</flux:button>
                <flux:button variant="filled" size="sm">Filled</flux:button>
                <flux:button variant="filled">Filled</flux:button>
                <flux:button variant="ghost" size="sm">Ghost</flux:button>
                <flux:button variant="ghost">Ghost</flux:button>
                <flux:button variant="danger" size="sm">Danger</flux:button>
                <flux:button variant="danger">Danger</flux:button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm text-text-muted w-20">Badges</span>
                <flux:badge>Default</flux:badge>
                <flux:badge color="emerald">Emerald</flux:badge>
                <flux:badge color="amber">Amber</flux:badge>
                <flux:badge color="blue">Blue</flux:badge>
                <flux:badge color="zinc">Zinc</flux:badge>
                <flux:badge color="red">Red</flux:badge>
            </div>

            <div class="space-y-2">
                <span class="text-sm text-text-muted">Callouts</span>
                <flux:callout variant="info" icon="information-circle">
                    <flux:callout.text>Info callout</flux:callout.text>
                </flux:callout>
                <flux:callout variant="success" icon="check-circle">
                    <flux:callout.text>Success callout</flux:callout.text>
                </flux:callout>
                <flux:callout variant="warning" icon="exclamation-triangle">
                    <flux:callout.text>Warning callout</flux:callout.text>
                </flux:callout>
                <flux:callout variant="danger" icon="x-circle">
                    <flux:callout.text>Danger callout</flux:callout.text>
                </flux:callout>
            </div>

            <div class="space-y-2">
                <span class="text-sm text-text-muted">Inputs</span>
                <flux:input label="Text" placeholder="Type here..." />
                <flux:select label="Select" placeholder="Choose...">
                    <flux:select.option value="a">Option A</flux:select.option>
                    <flux:select.option value="b">Option B</flux:select.option>
                </flux:select>
                <flux:checkbox label="Checkbox" />
                <flux:radio label="Radio" value="1" />
                <flux:switch label="Switch" />
            </div>
        </div>
    </div>

    <div class="mt-8">
        <flux:heading level="2">Status and domain badges</flux:heading>
        <div class="mt-4 space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <span class="text-sm text-text-muted w-32">Tier badges</span>
                <div class="flex flex-col items-center gap-1">
                    <x-tier-badge :tier="\App\Enums\Tier::EXPLICIT" />
                    <span class="text-xs text-text-muted">text-tier-explicit</span>
                </div>
                <div class="flex flex-col items-center gap-1">
                    <x-tier-badge :tier="\App\Enums\Tier::CONFIDENT" />
                    <span class="text-xs text-text-muted">text-tier-confident</span>
                </div>
                <div class="flex flex-col items-center gap-1">
                    <x-tier-badge :tier="\App\Enums\Tier::LIKELY" />
                    <span class="text-xs text-text-muted">text-tier-likely</span>
                </div>
                <div class="flex flex-col items-center gap-1">
                    <x-tier-badge :tier="\App\Enums\Tier::UNKNOWN" />
                    <span class="text-xs text-text-muted">text-tier-unknown</span>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <span class="text-sm text-text-muted w-32">Nature badges</span>
                <div class="flex flex-col items-center gap-1">
                    <x-nature-badge :nature="\App\Enums\DataNature::PERSISTENT" />
                    <span class="text-xs text-text-muted">text-nature-persistent</span>
                </div>
                <div class="flex flex-col items-center gap-1">
                    <x-nature-badge :nature="\App\Enums\DataNature::REGENERATABLE" />
                    <span class="text-xs text-text-muted">text-nature-regeneratable</span>
                </div>
                <div class="flex flex-col items-center gap-1">
                    <x-nature-badge :nature="\App\Enums\DataNature::DERIVED" />
                    <span class="text-xs text-text-muted">text-nature-derived</span>
                </div>
                <div class="flex flex-col items-center gap-1">
                    <x-nature-badge :nature="\App\Enums\DataNature::NOT_BACKABLE" />
                    <span class="text-xs text-text-muted">text-nature-not-backable</span>
                </div>
                <div class="flex flex-col items-center gap-1">
                    <x-nature-badge :nature="\App\Enums\DataNature::UNRESOLVED" />
                    <span class="text-xs text-text-muted">text-nature-unresolved</span>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <span class="text-sm text-text-muted w-32">Flux badge</span>
                <div class="flex flex-col items-center gap-1">
                    <flux:badge color="blue">Blue</flux:badge>
                    <span class="text-xs text-text-muted">flux color</span>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <span class="text-sm text-text-muted w-32">Stale badge</span>
                <div class="flex flex-col items-center gap-1">
                    <x-stale-badge />
                    <span class="text-xs text-text-muted">text-warning</span>
                </div>
            </div>
        </div>
    </div>

    <div class="mt-8">
        <flux:heading level="2">Shared components</flux:heading>
        <div class="mt-4 space-y-6">
            <div class="space-y-3">
                <span class="text-sm text-text-muted">Empty state</span>
                <x-empty-state heading="No data yet" />
                <x-empty-state heading="Nothing here" align="center" />
                <x-empty-state heading="No classifications" body="Run a scan to get started.">
                    <flux:button size="sm">Scan</flux:button>
                </x-empty-state>
            </div>

            @php
                $sampleScript = "#!/bin/sh\necho 'hello world'\n";
            @endphp
            <div class="space-y-3">
                <span class="text-sm text-text-muted">Code block</span>
                <x-code-block :code="$sampleScript" label="Sample script" />
            </div>

            <div class="space-y-3">
                <span class="text-sm text-text-muted">Copyable text</span>
                <x-copyable-text text="SHA256:abcd1234ef567890" />
            </div>

            @php
                $storageItem = new class {
                    public int $size_bytes = 1073741824;
                    public $size_unresolved_reason = null;
                    public string $host_path = '/var/lib/data';
                    public string $mount_path = '/data';
                    public bool $is_tmpfs = false;
                    public $mount_type = \App\Enums\MountType::VOLUME;
                    public $mount_scope = null;
                };
            @endphp
            <div class="space-y-3">
                <span class="text-sm text-text-muted">Storage size / type</span>
                <div class="flex items-center gap-4">
                    <x-storage-size :item="$storageItem" />
                    <x-storage-type :item="$storageItem" />
                </div>
            </div>

            <div class="space-y-3">
                <span class="text-sm text-text-muted">Row actions</span>
                <div class="flex items-center gap-2">
                    <x-row-action>View</x-row-action>
                    <x-row-action danger>Delete</x-row-action>
                    <x-row-action square icon="eye" aria-label="View" title="View"></x-row-action>
                </div>
            </div>

            <div class="space-y-3">
                <span class="text-sm text-text-muted">Table scroll</span>
                <x-table-scroll label="Example table">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>Name</flux:table.column>
                            <flux:table.column>Value</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            <flux:table.row>
                                <flux:table.cell>Alpha</flux:table.cell>
                                <flux:table.cell>1</flux:table.cell>
                            </flux:table.row>
                            <flux:table.row>
                                <flux:table.cell>Beta</flux:table.cell>
                                <flux:table.cell>2</flux:table.cell>
                            </flux:table.row>
                            <flux:table.row>
                                <flux:table.cell>Gamma</flux:table.cell>
                                <flux:table.cell>3</flux:table.cell>
                            </flux:table.row>
                        </flux:table.rows>
                    </flux:table>
                </x-table-scroll>
            </div>
        </div>
    </div>

    <div class="mt-8">
        <flux:heading level="2">Cards and metrics</flux:heading>
        <div class="mt-4 space-y-6">
            <div class="space-y-3">
                <span class="text-sm text-text-muted">Stat card (metric)</span>
                <x-stat-card title="Metric" value="82%" subValue="5 of 6" />
            </div>

            <div class="space-y-3">
                <span class="text-sm text-text-muted">Stat card (trend)</span>
                <x-stat-card title="Trend" variant="trend" value="82%" subValue="+5%">
                    <span class="text-sm text-text-muted">short slot</span>
                </x-stat-card>
            </div>

            @php
                $showcaseScore = new \App\Models\RecoveryScore([
                    'total' => 82,
                    'backup_completed_score' => 20,
                    'db_dump_integrity_score' => 20,
                    'persistent_volumes_score' => 20,
                    'derived_excluded_score' => 10,
                    'restore_safety_score' => 5,
                    'verified_restore_score' => 7,
                    'staleness_capped' => false,
                    'unknown_data_penalty' => 0,
                ]);
            @endphp
            <div class="space-y-3">
                <span class="text-sm text-text-muted">Recovery score card</span>
                <x-recovery-score-card :score="$showcaseScore" />
            </div>

            <div class="space-y-3">
                <span class="text-sm text-text-muted">Ops in-flight (row)</span>
                <x-ops.in-flight variant="row" label="Running backup" />
            </div>

            <div class="space-y-3">
                <span class="text-sm text-text-muted">Ops progress line</span>
                <x-ops.progress-line :percent="60" :bytes-done="600" :bytes-total="1000" />
            </div>
        </div>
    </div>

    {{-- showcase captured 2026-12-20 --}}
</section>
