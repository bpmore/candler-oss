@props(['variant' => null, 'color' => null])
<p {{ $attributes->class(['c-error' => $color === 'red', 'c-muted' => $variant === 'subtle']) }}>{{ $slot }}</p>
