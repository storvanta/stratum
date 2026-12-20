@props([
    'code' => null,
    'label' => null,
    'ariaLabel' => 'Copy code',
    'maxHeight' => 'max-h-72',
])

<div>
    @if ($label)
        <flux:heading level="4">{{ $label }}</flux:heading>
    @endif

    <div class="flex justify-end">
        <flux:button variant="ghost" size="xs" class="shrink-0" x-data="{ copied: false }" x-on:click.stop="
            try {
                if (window.isSecureContext && typeof navigator.clipboard?.writeText === 'function') {
                    navigator.clipboard.writeText(@js($code));
                } else {
                    const ta = document.createElement('textarea');
                    ta.value = @js($code);
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    document.body.removeChild(ta);
                }
                copied = true;
                setTimeout(() => copied = false, 2000);
            } catch (e) { copied = false; }
        " aria-label="{{ $ariaLabel }}">
            <flux:icon.clipboard-document variant="mini" x-show="!copied" class="size-4" />
            <flux:icon.clipboard-document-check variant="mini" x-show="copied" class="size-4 text-green-600" />
        </flux:button>
    </div>

    <pre {{ $attributes->merge(['class' => $maxHeight . ' overflow-y-auto overflow-x-auto whitespace-pre rounded-lg bg-surface-sunken ring-1 ring-border p-4 text-code leading-code font-mono text-text-primary']) }}>{{ $code }}</pre>
</div>
