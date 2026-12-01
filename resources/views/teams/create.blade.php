<x-app-layout title="New company">
    <div class="cb-page--narrow">
        <header class="cb-pagehead">
            <div>
                <h1 class="cb-h1">New company</h1>
                <p class="cb-sub">A company holds its own book of forms and its own people.</p>
            </div>
        </header>

        <div class="cb-leaves">
            @livewire('teams.create-team-form')
        </div>
    </div>
</x-app-layout>
