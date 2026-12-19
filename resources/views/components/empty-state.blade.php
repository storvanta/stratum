@props(['icon' => 'clipboard', 'heading'])

<section data-test="empty-state" class="flex flex-col items-start gap-2 p-6">
    <flux:icon :name="$icon" class="size-10 text-text-muted" aria-hidden="true" />
    <p class="text-h4 font-h4 leading-h4 tracking-h4 text-text-primary">{{ $heading }}</p>
    {{ $slot ?? '' }}
</section>
