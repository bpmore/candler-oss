@props(['heading'])
<div {{ $attributes }}>
    <p class="c-nav-heading">{{ $heading }}</p>
    {{ $slot }}
</div>
