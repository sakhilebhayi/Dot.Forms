<div>
    @if (Gate::check('addTeamMember', $team))
        {{-- Add Team Member --}}
        <x-form-section submit="addTeamMember">
            <x-slot name="title">
                {{ __('Add a person') }}
            </x-slot>

            <x-slot name="description">
                {{ __('Invite someone to work in this company\'s book. They get an email and join when they accept.') }}
            </x-slot>

            <x-slot name="form">
                <div class="cb-field">
                    <x-label for="member-email" value="{{ __('Their email address') }}" />
                    <x-input id="member-email" type="email" autocomplete="off" wire:model="addTeamMemberForm.email" />
                    <x-input-error for="email" />
                </div>

                @if (count($this->roles) > 0)
                    <fieldset class="cb-roles">
                        <legend>{{ __('What they may do') }}</legend>
                        <x-input-error for="role" />

                        @foreach ($this->roles as $role)
                            <label class="cb-roleopt">
                                <input type="radio" name="new-member-role" value="{{ $role->key }}" wire:model.live="addTeamMemberForm.role">
                                <b>{{ $role->name }}</b>
                                <span>{{ $role->description }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                @endif
            </x-slot>

            <x-slot name="actions">
                <x-action-message on="saved">
                    {{ __('Invitation sent.') }}
                </x-action-message>

                <x-button>
                    {{ __('Send invitation') }}
                </x-button>
            </x-slot>
        </x-form-section>
    @endif

    @if ($team->teamInvitations->isNotEmpty() && Gate::check('addTeamMember', $team))
        <x-action-section>
            <x-slot name="title">
                {{ __('Waiting to join') }}
            </x-slot>

            <x-slot name="description">
                {{ __('These people have been emailed an invitation. They join the company when they accept it.') }}
            </x-slot>

            <x-slot name="content">
                <ul class="cb-roll">
                    @foreach ($team->teamInvitations as $invitation)
                        <li>
                            <div class="cb-roll__who">
                                <x-monogram :name="$invitation->email" />
                                <span class="cb-roll__name">{{ $invitation->email }}</span>
                            </div>

                            @if (Gate::check('removeTeamMember', $team))
                                <div class="cb-roll__acts">
                                    <button type="button" class="cb-btn cb-btn--quiet cb-btn--stop" wire:click="cancelTeamInvitation({{ $invitation->id }})" aria-label="{{ __('Cancel the invitation to :email', ['email' => $invitation->email]) }}">
                                        {{ __('Cancel invitation') }}
                                    </button>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-slot>
        </x-action-section>
    @endif

    @if ($team->users->isNotEmpty())
        <x-action-section>
            <x-slot name="title">
                {{ __('People in this company') }}
            </x-slot>

            <x-slot name="description">
                {{ __('Everyone who can open this company\'s book, and their role.') }}
            </x-slot>

            <x-slot name="content">
                <ul class="cb-roll">
                    @foreach ($team->users->sortBy('name') as $user)
                        <li>
                            <div class="cb-roll__who">
                                <x-monogram :name="$user->name" />
                                <span>
                                    <span class="cb-roll__name">{{ $user->name }}</span><br>
                                    <span class="cb-roll__sub">{{ $user->email }}</span>
                                </span>
                            </div>

                            <div class="cb-roll__acts">
                                @if (Gate::check('updateTeamMember', $team) && Laravel\Jetstream\Jetstream::hasRoles())
                                    <button type="button" class="cb-btn cb-btn--quiet" wire:click="manageRole('{{ $user->id }}')" aria-label="{{ __('Change the role of :name, now :role', ['name' => $user->name, 'role' => Laravel\Jetstream\Jetstream::findRole($user->membership->role)->name]) }}">
                                        {{ Laravel\Jetstream\Jetstream::findRole($user->membership->role)->name }}
                                    </button>
                                @elseif (Laravel\Jetstream\Jetstream::hasRoles())
                                    <span class="cb-stamp cb-stamp--muted">{{ strtoupper(Laravel\Jetstream\Jetstream::findRole($user->membership->role)->name) }}</span>
                                @endif

                                @if ($this->user->id === $user->id)
                                    <button type="button" class="cb-btn cb-btn--quiet cb-btn--stop" wire:click="$toggle('confirmingLeavingTeam')">
                                        {{ __('Leave company') }}
                                    </button>
                                @elseif (Gate::check('removeTeamMember', $team))
                                    <button type="button" class="cb-btn cb-btn--quiet cb-btn--stop" wire:click="confirmTeamMemberRemoval('{{ $user->id }}')" aria-label="{{ __('Remove :name from the company', ['name' => $user->name]) }}">
                                        {{ __('Remove') }}
                                    </button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </x-slot>
        </x-action-section>
    @endif

    {{-- Role Management Modal --}}
    <x-dialog-modal wire:model.live="currentlyManagingRole">
        <x-slot name="title">
            {{ __('Change role') }}
        </x-slot>

        <x-slot name="content">
            <fieldset class="cb-roles">
                <legend>{{ __('What this person may do') }}</legend>

                @foreach ($this->roles as $role)
                    <label class="cb-roleopt">
                        <input type="radio" name="member-role" value="{{ $role->key }}" wire:model.live="currentRole">
                        <b>{{ $role->name }}</b>
                        <span>{{ $role->description }}</span>
                    </label>
                @endforeach
            </fieldset>
        </x-slot>

        <x-slot name="footer">
            <x-secondary-button wire:click="stopManagingRole" wire:loading.attr="disabled">
                {{ __('Cancel') }}
            </x-secondary-button>

            <x-button wire:click="updateRole" wire:loading.attr="disabled">
                {{ __('Save role') }}
            </x-button>
        </x-slot>
    </x-dialog-modal>

    {{-- Leave Team Confirmation Modal --}}
    <x-confirmation-modal wire:model.live="confirmingLeavingTeam">
        <x-slot name="title">
            {{ __('Leave this company') }}
        </x-slot>

        <x-slot name="content">
            {{ __('Are you sure you would like to leave this company? You will no longer see its book.') }}
        </x-slot>

        <x-slot name="footer">
            <x-secondary-button wire:click="$toggle('confirmingLeavingTeam')" wire:loading.attr="disabled">
                {{ __('Stay') }}
            </x-secondary-button>

            <x-danger-button wire:click="leaveTeam" wire:loading.attr="disabled">
                {{ __('Leave company') }}
            </x-danger-button>
        </x-slot>
    </x-confirmation-modal>

    {{-- Remove Team Member Confirmation Modal --}}
    <x-confirmation-modal wire:model.live="confirmingTeamMemberRemoval">
        <x-slot name="title">
            {{ __('Remove this person') }}
        </x-slot>

        <x-slot name="content">
            {{ __('Are you sure you would like to remove this person from the company?') }}
        </x-slot>

        <x-slot name="footer">
            <x-secondary-button wire:click="$toggle('confirmingTeamMemberRemoval')" wire:loading.attr="disabled">
                {{ __('Keep them') }}
            </x-secondary-button>

            <x-danger-button wire:click="removeTeamMember" wire:loading.attr="disabled">
                {{ __('Remove from company') }}
            </x-danger-button>
        </x-slot>
    </x-confirmation-modal>
</div>
