<x-form-section submit="updateTeamName">
    <x-slot name="title">
        {{ __('Company name') }}
    </x-slot>

    <x-slot name="description">
        {{ __('What the company is called on its book, its forms and its emails.') }}
    </x-slot>

    <x-slot name="form">
        <dl class="cb-facts">
            <div>
                <dt>{{ __('Owner') }}</dt>
                <dd class="cb-roll__who">
                    <x-monogram :name="$team->owner->name" large />
                    <span>
                        <span class="cb-roll__name">{{ $team->owner->name }}</span><br>
                        <span class="cb-roll__sub">{{ $team->owner->email }}</span>
                    </span>
                </dd>
            </div>
        </dl>

        <div class="cb-field">
            <x-label for="name" value="{{ __('Company name') }}" />

            <x-input id="name"
                        type="text"
                        wire:model="state.name"
                        :disabled="! Gate::check('update', $team)" />

            <x-input-error for="name" />
        </div>
    </x-slot>

    @if (Gate::check('update', $team))
        <x-slot name="actions">
            <x-action-message on="saved">
                {{ __('Saved.') }}
            </x-action-message>

            <x-button>
                {{ __('Save name') }}
            </x-button>
        </x-slot>
    @endif
</x-form-section>
