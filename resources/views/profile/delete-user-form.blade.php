<x-action-section>
    <x-slot name="title">
        {{ __('Delete account') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Close your account and remove what it holds.') }}
    </x-slot>

    <x-slot name="content">
        <p class="cb-help">
            {{ __('Once your account is deleted, all of its resources and data are permanently deleted. Before deleting it, download any copies you wish to keep.') }}
        </p>

        <div>
            <x-danger-button wire:click="confirmUserDeletion" wire:loading.attr="disabled">
                {{ __('Delete account') }}
            </x-danger-button>
        </div>

        <x-dialog-modal wire:model.live="confirmingUserDeletion">
            <x-slot name="title">
                {{ __('Delete account') }}
            </x-slot>

            <x-slot name="content">
                <p><span class="cb-stamp">{{ __('CANNOT BE UNDONE') }}</span></p>
                <p>{{ __('Are you sure you want to delete your account? Enter your password to confirm.') }}</p>

                <div class="cb-field" x-data="{}" x-on:confirming-delete-user.window="setTimeout(() => $refs.password.focus(), 250)">
                    <x-label for="delete-account-password" value="{{ __('Password') }}" />
                    <x-input id="delete-account-password" type="password"
                                autocomplete="current-password"
                                x-ref="password"
                                wire:model="password"
                                wire:keydown.enter="deleteUser" />

                    <x-input-error for="password" />
                </div>
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="$toggle('confirmingUserDeletion')" wire:loading.attr="disabled">
                    {{ __('Keep my account') }}
                </x-secondary-button>

                <x-danger-button wire:click="deleteUser" wire:loading.attr="disabled">
                    {{ __('Delete my account for good') }}
                </x-danger-button>
            </x-slot>
        </x-dialog-modal>
    </x-slot>
</x-action-section>
