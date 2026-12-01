<x-action-section>
    <x-slot name="title">
        {{ __('Delete company') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Close this company and everything in its book.') }}
    </x-slot>

    <x-slot name="content">
        <p class="cb-help">
            {{ __('Once a company is deleted, all of its forms, copies and files are permanently deleted. Before deleting it, download any copies you wish to keep.') }}
        </p>

        <div>
            <x-danger-button wire:click="$toggle('confirmingTeamDeletion')" wire:loading.attr="disabled">
                {{ __('Delete company') }}
            </x-danger-button>
        </div>

        <x-confirmation-modal wire:model.live="confirmingTeamDeletion">
            <x-slot name="title">
                {{ __('Delete company') }}
            </x-slot>

            <x-slot name="content">
                <p><span class="cb-stamp">{{ __('CANNOT BE UNDONE') }}</span></p>
                <p>{{ __('Are you sure you want to delete this company? All of its forms, copies and files will be permanently deleted.') }}</p>
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="$toggle('confirmingTeamDeletion')" wire:loading.attr="disabled">
                    {{ __('Keep the company') }}
                </x-secondary-button>

                <x-danger-button wire:click="deleteTeam" wire:loading.attr="disabled">
                    {{ __('Delete company for good') }}
                </x-danger-button>
            </x-slot>
        </x-confirmation-modal>
    </x-slot>
</x-action-section>
