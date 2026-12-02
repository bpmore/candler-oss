@props(['variant' => null])
<fieldset class="flex flex-wrap gap-4" {{ $attributes->except(['x-model', 'x-data']) }}>
    <legend class="sr-only">{{ __('Color theme') }}</legend>
    {{ $slot }}
</fieldset>
