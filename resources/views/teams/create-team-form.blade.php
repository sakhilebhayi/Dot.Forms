<x-form-section submit="createTeam">
    <x-slot name="title">
        {{ __('Company details') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Create a new company to keep a separate book of forms with other people.') }}
    </x-slot>

    <x-slot name="form">
        <dl class="cb-facts">
            <div>
                <dt>{{ __('Owner') }}</dt>
                <dd class="cb-roll__who">
                    <x-monogram :name="$this->user->name" large />
                    <span>
                        <span class="cb-roll__name">{{ $this->user->name }}</span><br>
                        <span class="cb-roll__sub">{{ $this->user->email }}</span>
                    </span>
                </dd>
            </div>
        </dl>

        <div class="cb-field">
            <x-label for="name" value="{{ __('Company name') }}" />
            <x-input id="name" type="text" wire:model="state.name" autofocus />
            <x-input-error for="name" />
        </div>
    </x-slot>

    <x-slot name="actions">
        <x-button>
            {{ __('Create company') }}
        </x-button>
    </x-slot>
</x-form-section>
