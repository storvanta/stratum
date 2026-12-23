{{-- Reset retained database confirmation modal (shared) --}}
<flux:modal name="reset-retained-database" wire:model="showResetRetainedDatabaseModal" @close="closeResetRetainedDatabaseModal" class="max-w-lg">
    <div class="space-y-6">
        <div>
            <flux:heading size="lg">{{ __('Reset retained database?') }}</flux:heading>
            <flux:subheading class="text-red-600 dark:text-red-400">
                {{ __('This removes the retained database volume(s). Removal destroys whatever the volume holds.') }}
            </flux:subheading>
        </div>

        @if (!empty($this->resetVolumeNames))
            <flux:text size="sm" class="text-red-600 dark:text-red-400">
                {{ __('This deletes the named database volume and its imported data.') }}
            </flux:text>

            <div class="space-y-2">
                <flux:text size="sm" class="font-medium">{{ __('Database volumes to be removed:') }}</flux:text>
                <ul class="list-disc pl-5 text-sm">
                    @foreach ($this->resetVolumeNames as $volumeName)
                        <li class="font-mono break-all">{{ $volumeName }}</li>
                    @endforeach
                </ul>
            </div>

            <flux:field>
                <flux:label>{{ __('Type :name to confirm', ['name' => $this->resetVolumeNames[0]]) }}</flux:label>
                <flux:input wire:model.live="resetVolumeName" placeholder="{{ $this->resetVolumeNames[0] }}" data-test="reset-volume-name-confirmation" />
            </flux:field>
        @endif

        <flux:text size="sm" class="text-text-muted">
            {{ __('Warning: removal destroys whatever the volume holds.') }}
        </flux:text>

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:button variant="filled" wire:click="closeResetRetainedDatabaseModal">{{ __('Cancel') }}</flux:button>
            @if (!empty($this->resetVolumeNames))
                @if ($this->resettingRestoreId !== null)
                    <flux:button variant="danger" wire:click="resetRetainedDatabase({{ $this->resettingRestoreId }})" data-test="confirm-reset-retained-database" :disabled="$this->resetVolumeName !== ($this->resetVolumeNames[0] ?? null)">
                        {{ __('Reset retained database') }}
                    </flux:button>
                @endif
            @elseif ($this->resettingRestoreId !== null)
                <flux:text size="sm" class="text-red-600 dark:text-red-400">
                    {{ __('Cannot determine the database volumes for this restore — the deployment log has the details') }}
                </flux:text>
            @endif
        </div>
    </div>
</flux:modal>