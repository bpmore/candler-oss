@props(['name', 'show' => false, 'focusable' => false])
@php($model = $attributes->wire('model'))
<dialog
    wire:ignore.self
    aria-label="{{ ucfirst(str_replace('-', ' ', $name)) }}"
    x-data="{ name: @js($name), open: @if ($model->value()) $wire.entangle(@js($model->value())) @else @js((bool) $show) @endif }"
    x-effect="if (open && !$el.open) $el.showModal(); if (!open && $el.open) $el.close()"
    x-on:open-modal.window="if (($event.detail.name ?? $event.detail) === name) open = true"
    x-on:close-modal.window="if (($event.detail.name ?? $event.detail) === name) open = false"
    x-on:close="open = false"
    {{ $attributes->whereDoesntStartWith('wire:model')->class(['c-dialog']) }}
>
    <button type="button" class="c-dialog-close c-button c-button-quiet" aria-label="{{ __('Close dialog') }}" x-on:click="open = false"><x-ui.icon name="x-mark" /></button>
    {{ $slot }}
</dialog>
