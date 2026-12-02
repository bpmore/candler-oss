@props(['position' => 'bottom', 'align' => 'start'])
<div
    class="c-dropdown"
    data-align="{{ $align }}"
    data-position="{{ $position }}"
    x-data="candlerDropdown"
    x-on:click="toggleFromTrigger($event)"
    x-on:click.outside="close()"
    x-on:keydown.escape.stop="if (open) close(true)"
    x-on:focusout="if (!$el.contains($event.relatedTarget)) close()"
>{{ $slot }}</div>
