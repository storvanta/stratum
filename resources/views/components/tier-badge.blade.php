@props(['tier'])
<span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $tier->tokenClass() }} bg-transparent">
    <flux:icon :name="$tier->icon()" variant="mini" class="size-3.5 shrink-0" aria-hidden="true" />
    {{ $tier->label() }}
</span>
