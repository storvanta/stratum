@props(['icon' => 'clipboard', 'heading', 'body' => null, 'align' => 'left'])

<section data-test="empty-state" class="flex flex-col {{ $align === 'center' ? 'items-center text-center' : 'items-start' }} gap-2 p-6">
    <flux:icon :name="$icon" class="size-10 text-text-muted" aria-hidden="true" />
    <p class="text-h4 font-h4 leading-h4 tracking-h4 text-text-primary">{{ $heading }}</p>
    @if ($body)
        <p class="text-secondary font-secondary leading-secondary tracking-secondary text-text-secondary mt-1">{{ $body }}</p>
    @endif
    {{ $slot ?? '' }}
</section>