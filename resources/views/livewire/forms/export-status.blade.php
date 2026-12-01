<div @if ($waiting) wire:poll.3s @endif>
    @if ($exports->isNotEmpty())
        <ul class="cb-note" aria-label="Your exports" style="list-style:none;margin:0 0 16px;padding:12px 16px;">
            @foreach ($exports as $export)
                <li wire:key="export-{{ $export['id'] }}">
                    {{ $export['format'] }} export:
                    @if ($export['status'] === 'ready')
                        <a href="{{ $export['url'] }}">Download</a> ({{ number_format((int) $export['rows']) }} copies; the link works for a few minutes, the file for a day)
                    @elseif ($export['status'] === 'failed')
                        could not be built. Please try again.
                    @else
                        being prepared&hellip;
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
