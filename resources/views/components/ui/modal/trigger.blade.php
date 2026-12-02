@props(['name'])
<div class="contents" x-data x-on:click="$dispatch('open-modal', { name: @js($name) })">{{ $slot }}</div>
