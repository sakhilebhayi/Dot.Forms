@props(['id' => null, 'maxWidth' => null])

@php($id = $id ?? md5($attributes->wire('model')))

<x-modal :id="$id" :maxWidth="$maxWidth" :labelledby="$id.'-title'" {{ $attributes }}>
    <div class="cb-modal__head">
        <h2 id="{{ $id }}-title" class="cb-modal__title">{{ $title }}</h2>
    </div>

    <div class="cb-modal__body">
        {{ $content }}
    </div>

    <div class="cb-modal__foot">
        {{ $footer }}
    </div>
</x-modal>
