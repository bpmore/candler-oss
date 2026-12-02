<div x-ref="items" x-cloak x-show="open" x-on:click="if ($event.target.closest('a,button')) close()" {{ $attributes->class(['c-menu']) }}>{{ $slot }}</div>
