@props(['initials' => '', 'name' => null, 'size' => 'md'])
<span aria-hidden="true" {{ $attributes->class(['c-avatar', 'c-avatar-sm' => $size === 'sm']) }}>{{ $initials }}</span>
