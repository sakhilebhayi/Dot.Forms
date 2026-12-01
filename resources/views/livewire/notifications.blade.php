<div>
    <div class="cb-pagehead">
        <div>
            <h1 class="cb-h1">Notifications</h1>
            <p class="cb-sub">{{ $unread }} unread. New copies of your forms, newest first.</p>
        </div>
        @if ($unread > 0)
            <button type="button" class="cb-btn" wire:click="markAllRead">Mark all as read</button>
        @endif
    </div>

    @if ($notifications->isEmpty())
        <p class="cb-dim">Nothing yet. When a copy of a form you look after arrives, it appears here.</p>
    @else
        <div class="cb-register" role="list">
            @foreach ($notifications as $note)
                @php $data = $note->data; @endphp
                <div class="cb-bookrow" role="listitem" style="grid-template-columns:110px minmax(0,1fr) 140px 120px;" wire:key="n-{{ $note->id }}">
                    <span class="cb-mono">{{ $data['serial'] ?? '' }}</span>
                    <span>
                        @if (! $note->read_at)<b>New copy</b>@else New copy @endif
                        of <a href="{{ $data['url'] ?? '#' }}">{{ $data['form_title'] ?? 'a form' }}</a>
                    </span>
                    <span class="cb-dim">{{ $note->created_at?->diffForHumans() }}</span>
                    <span style="text-align:right;">
                        @if (! $note->read_at)
                            <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="markRead('{{ $note->id }}')" aria-label="Mark {{ $data['serial'] ?? 'this' }} as read">Mark read</button>
                        @else
                            <span class="cb-dim">read</span>
                        @endif
                    </span>
                </div>
            @endforeach
        </div>
        <div style="margin-top:16px;">{{ $notifications->links() }}</div>
    @endif

    @if ($muted->isNotEmpty())
        <section class="cb-sec">
            <div class="cb-sec__head"><h2>Forms whose emails you stopped</h2></div>
            @foreach ($muted as $form)
                <div class="cb-bookrow" style="grid-template-columns:minmax(0,1fr) 180px;" wire:key="m-{{ $form->id }}">
                    <span>{{ $form->title }}</span>
                    <span style="text-align:right;"><button type="button" class="cb-btn cb-btn--sm" wire:click="unmute({{ $form->id }})">Email me again</button></span>
                </div>
            @endforeach
        </section>
    @endif
</div>
