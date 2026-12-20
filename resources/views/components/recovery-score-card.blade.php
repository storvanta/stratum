@props(['score', 'plan' => null, 'latestReport' => null, 'server' => null, 'details' => [], 'openDetails' => []])

@php
    $components = [['label' => __('Backup completed'), 'column' => 'backup_completed_score'], ['label' => __('DB dump integrity'), 'column' => 'db_dump_integrity_score'], ['label' => __('Persistent volumes backed up'), 'column' => 'persistent_volumes_score'], ['label' => __('Derived data correctly excluded'), 'column' => 'derived_excluded_score'], ['label' => __('Restore-safety procedure verified'), 'column' => 'restore_safety_score'], ['label' => __('Verified restore test passed'), 'column' => 'verified_restore_score']];

    $rtoSeconds = $score->verificationRun?->rto_seconds;
    $rtoFormatted = null;
    if ($rtoSeconds !== null) {
        $minutes = (int) floor($rtoSeconds / 60);
        $seconds = $rtoSeconds % 60;
        $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
    }

    $unknownBytes = $plan?->unknown_size_bytes;
    $unknownHuman = null;
    if ($unknownBytes !== null) {
        $unknownHuman = \App\Support\ByteSize::from($unknownBytes)->toHuman();
    }

    $band = match (true) {
        $score->total >= 90 => ['label' => __('Excellent'), 'class' => 'text-recovery-excellent', 'icon' => 'shield-check'],
        $score->total >= 70 => ['label' => __('Good'), 'class' => 'text-recovery-good', 'icon' => 'check-circle'],
        $score->total >= 40 => ['label' => __('Medium'), 'class' => 'text-recovery-medium', 'icon' => 'exclamation-circle'],
        default => ['label' => __('Low'), 'class' => 'text-recovery-low', 'icon' => 'exclamation-triangle'],
    };
@endphp

<div class="rounded-xl bg-surface-elevated ring-1 ring-border p-6 shadow-sm">
    <div class="mb-6 text-center">
        <div class="text-numeric-data-display font-numeric-data-display leading-numeric-data-display tracking-numeric-data-display {{ $band['class'] }}">
            {{ $score->total }}<span class="text-2xl font-normal text-text-muted">/100</span>
        </div>
        <div class="mt-1 flex items-center justify-center gap-1 text-sm font-medium {{ $band['class'] }}">
            <flux:icon :name="$band['icon']" variant="mini" class="size-4 shrink-0" aria-hidden="true" />
            {{ __('Recovery Score') }}: {{ $band['label'] }}
        </div>
    </div>

    <div class="space-y-3">
        @foreach ($components as $component)
            @php
                $value = $score->{$component['column']};
                $state = match (true) {
                    $value === null => 'na',
                    $value > 0 => 'pass',
                    default => 'fail',
                };
            @endphp
            <div class="flex items-center justify-between gap-3">
                <span class="text-sm text-text-primary">{{ $component['label'] }}</span>
                <div class="flex items-center gap-2">
                    @if ($state === 'pass')
                        <span class="inline-flex items-center gap-1 text-sm font-medium text-recovery-teal">
                            <flux:icon.check-circle variant="mini" />
                            {{ __('Pass') }}
                        </span>
                    @elseif ($state === 'fail')
                        <span class="inline-flex items-center gap-1 text-sm font-medium text-danger">
                            <flux:icon.x-circle variant="mini" />
                            {{ __('Fail') }}
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 text-sm font-medium text-text-muted">
                            {{ __('N/A') }}
                        </span>
                    @endif
                </div>
            </div>
            @if ($state === 'fail')
                @php
                    $detailLines = $details[$component['column']] ?? [];
                @endphp
                @if (is_array($detailLines) && count($detailLines) > 0)
                    <details class="mt-1 ml-2" @if (in_array($component['column'], $openDetails, true)) open @endif>
                        <summary wire:click.prevent="toggleScoreDetail('{{ $component['column'] }}')">{{ __('Details') }}</summary>
                        <ul class="mt-1 list-disc pl-5 text-sm text-text-secondary">
                            @foreach ($detailLines as $line)
                                <li>{{ $line }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            @endif
        @endforeach
    </div>

    @if ($score->staleness_capped)
        <div class="mt-4 rounded-lg bg-warning/10 p-3 text-sm text-warning">
            {{ __('Capped at 50 — restore not verified within 2× the scheduled test interval') }}
        </div>
    @endif

    @if ($score->unknown_data_penalty > 0)
        <div class="mt-3 rounded-lg bg-surface-sunken p-3 text-sm text-text-secondary">
            @if ($unknownHuman !== null)
                {{ $unknownHuman . ' unknown data, −' . $score->unknown_data_penalty }}
            @else
                {{ '−' . $score->unknown_data_penalty }}
            @endif
        </div>
    @endif

    @if ($rtoFormatted !== null)
        <div class="mt-4 flex items-center justify-center gap-2 text-sm text-text-muted">
            <flux:icon.clock variant="mini" />
            <span>{{ __('RTO :rto', ['rto' => $rtoFormatted]) }}</span>
        </div>
    @endif

    @if ($score->calculated_at !== null)
        <div class="mt-4 text-center text-xs text-text-muted">
            {{ __('Calculated :time', ['time' => $score->calculated_at->diffForHumans()]) }}
        </div>
    @endif

    {{-- Report Actions --}}
    @if ($server !== null)
        <div class="mt-6 pt-4 border-t border-border">
            @if ($latestReport !== null)
                <div class="mb-3">
                    <flux:link :href="route('servers.report', [$server, $latestReport])" data-test="latest-report-link" class="text-sm">
                        <flux:icon.document-text variant="mini" class="me-1" />
                        {{ __('Latest report: :time', ['time' => $latestReport->created_at->diffForHumans()]) }}
                    </flux:link>
                </div>
            @endif
            <flux:button wire:click="generateReport" loading="generateReport" variant="primary" data-test="generate-report" icon="document-arrow-down" class="w-full">
                {{ __('Generate report') }}
            </flux:button>
        </div>
    @endif
</div>
