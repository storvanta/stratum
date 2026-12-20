@props(['nature'])
<span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $nature->tokenClass() }} bg-transparent">
    <flux:icon :name="$nature->icon()" variant="mini" class="size-3.5 shrink-0" aria-hidden="true" />
    {{ $nature->label() }}
</span>
