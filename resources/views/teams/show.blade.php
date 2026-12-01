<x-app-layout title="Company settings">
    <div class="cb-page--narrow">
        <header class="cb-pagehead">
            <div>
                <h1 class="cb-h1">{{ $team->name }}</h1>
                <p class="cb-sub">The company's name, its people and what they may do.</p>
            </div>
        </header>

        <nav class="cb-subnav" aria-label="Company">
            <a href="{{ route('teams.show', $team) }}" aria-current="page">Settings</a>
            <a href="{{ route('teams.forms', $team) }}">The book</a>
        </nav>

        <div class="cb-leaves">
            @livewire('teams.update-team-name-form', ['team' => $team])

            @livewire('teams.team-member-manager', ['team' => $team])

            @if (Gate::check('delete', $team) && ! $team->personal_team)
                @livewire('teams.delete-team-form', ['team' => $team])
            @endif
        </div>
    </div>
</x-app-layout>
