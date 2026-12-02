@props(['value', 'icon' => null])
<label class="inline-flex items-center gap-2">
    <input type="radio" name="appearance" value="{{ $value }}" x-data x-model="$store.appearance.mode" {{ $attributes }}>
    {{ $slot }}
</label>
