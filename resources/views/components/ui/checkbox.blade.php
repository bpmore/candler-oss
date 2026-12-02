@props(['label', 'checked' => false])
<label class="inline-flex items-center gap-2">
    <input type="checkbox" value="1" @checked($checked) {{ $attributes }}>
    <span>{{ $label }}</span>
</label>
