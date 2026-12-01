<x-layouts.document :title="'Emails for '.$form->title">
    <div class="cb-doc cb-doc--carbon" style="--cbd-width: 560px;">
        <div class="cb-doc__head">
            <h1>{{ $form->title }}</h1>
            <span class="cb-serial">FRM-{{ str_pad((string) $form->id, 3, '0', STR_PAD_LEFT) }}</span>
        </div>
        @if ($done)
            <div class="cb-doc__done" role="status">
                <span class="cb-stamp cb-stamp--ok cb-stamp--landed">STOPPED</span>
                <p>You will no longer get an email when a copy of this form arrives. New copies still appear in Dot.Forms, and you can switch the emails back on from your notifications there.</p>
            </div>
        @else
            <p class="cb-doc__desc">Stop getting an email each time a copy of this form arrives? New copies will still appear in Dot.Forms.</p>
            <form method="POST" action="{{ request()->fullUrl() }}">
                @csrf
                <div class="cb-doc__foot">
                    <button type="submit" class="cb-btn cb-btn--primary">Stop these emails</button>
                </div>
            </form>
        @endif
    </div>
</x-layouts.document>
