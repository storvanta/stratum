<?php

/**
 * Shared stat-card component for the metrics dashboard.
 *
 * Props:
 *   - title (string): Card heading
 *   - description (string|null): Optional sub-heading description
 *   - value (string|null): Main metric value (e.g., "83.3%")
 *   - subValue (string|null): Secondary value (e.g., "5 of 6 successful")
 *   - color (string|null): Color variant — 'emerald', 'blue', 'red', 'amber', 'zinc', or null for default zinc
 *   - rate (float|null): Rate percentage (0-100). When provided, applies emerald/blue/red threshold logic
 *                         (100% = emerald, >=80% = blue, <80% = red). Overrides `color` for the value text.
 *   - valueSize (string|null): Text size for value — 'lg' or '3xl' (default: '3xl')
 *   - variant (string|null): 'metric' | 'trend' (default: 'metric')
 *       - metric: value + subValue render inside min-h-24 flex container (text-center, 3xl + text-xs mt-1 below)
 *       - trend: slot in min-h-24 (grows with content), then mt-2 value with inline subValue span, then supplemental below
 *   - slot: The min-h-24 content area (sparkline for UNKNOWN card, empty/placeholder for others)
 *   - supplemental (slot): Additional content below the value (e.g., "Unknown bytes:" line)
 */

/** @var string $title */
/** @var string|null $description */
/** @var string|null $value */
/** @var string|null $subValue */
/** @var string|null $color */
/** @var float|null $rate */
/** @var string|null $valueSize */
/** @var string|null $variant */
$rate ??= null;
$color ??= null;
$valueSize ??= '3xl';
$variant ??= 'metric';
$subValue ??= null;
$description ??= null;
$value ??= null;
$title ??= '';

$rateColorClasses =
    $rate !== null
        ? match (true) {
            $rate === 100.0 => 'text-recovery-teal',
            $rate >= 80.0 => 'text-access-blue',
            default => 'text-danger',
        }
: null;

$colorClasses =
    $rateColorClasses ??
    ($color !== null
        ? match ($color) {
            'emerald' => 'text-recovery-teal',
            'blue' => 'text-access-blue',
            'red' => 'text-danger',
            'amber' => 'text-warning',
            'zinc' => 'text-text-secondary',
            default => 'text-text-secondary',
        }
        : 'text-text-secondary');

$valueSizeClasses = match ($valueSize) {
    'lg' => 'text-lg',
    default => 'text-numeric-data font-numeric-data leading-numeric-data tracking-numeric-data',
};

$isMetric = $variant === 'metric';
?>

<div class="overflow-hidden rounded-xl px-4 ring-1 ring-border p-4">
    <div class="mb-2">
        <flux:heading level="3" class="text-sm font-medium">{{ $title }}</flux:heading>
        @if ($description)
            <flux:text class="text-xs text-text-muted">{{ $description }}</flux:text>
        @endif
    </div>

    @if ($isMetric)
        <div class="min-h-24 flex items-end justify-center">
            @if ($value !== null)
                <div class="text-center">
                    <flux:text class="text-numeric-data font-numeric-data leading-numeric-data tracking-numeric-data font-mono tabular-nums {{ $colorClasses }}">
                        {{ $value }}
                    </flux:text>
                    @if ($subValue)
                        <flux:text class="text-xs text-text-muted mt-1">
                            {{ $subValue }}
                        </flux:text>
                    @endif
                </div>
            @else
                {{ $slot }}
            @endif
        </div>
    @else
        <div class="min-h-24">
            {{ $slot }}
        </div>

        @if ($value !== null)
            <flux:text class="mt-2 {{ $valueSizeClasses }} font-mono tabular-nums {{ $colorClasses }}">
                {{ $value }}
                @if ($subValue)
                    <span class="text-sm font-normal text-text-muted ml-2">{{ $subValue }}</span>
                @endif
            </flux:text>
        @endif

        @if (isset($supplemental))
            {{ $supplemental }}
        @endif
    @endif
</div>
