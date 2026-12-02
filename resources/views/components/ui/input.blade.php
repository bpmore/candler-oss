@props(['label' => null, 'name' => null, 'id' => null, 'type' => 'text', 'viewable' => false])
@php
    $model = $attributes->whereStartsWith('wire:model')->first();
    $field = $name ?? $model;
    $id ??= 'input-'.str()->uuid();
    $error = $field ? $errors->first($field) : null;
@endphp
<div data-candler-field @if ($viewable && $type === 'password') x-data="{ visible: false }" @endif>
    @if ($label)<label for="{{ $id }}" data-candler-label>{{ $label }}</label>@endif
    <div class="c-input-row">
        <input
            id="{{ $id }}"
            @if ($name) name="{{ $name }}" @endif
            type="{{ $type }}"
            @if ($viewable && $type === 'password') x-bind:type="visible ? 'text' : 'password'" @endif
            @if ($error) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif
            data-candler-control
            {{ $attributes->class(['c-control']) }}
        >
        @if ($viewable && $type === 'password')
            <button type="button" class="c-button" x-on:click="visible = !visible" x-text="visible ? @js(__('Hide password')) : @js(__('Show password'))">{{ __('Show password') }}</button>
        @endif
    </div>
    @if ($error)<p id="{{ $id }}-error" class="c-error">{{ $error }}</p>@endif
</div>
