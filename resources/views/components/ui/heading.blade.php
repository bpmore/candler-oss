@props(['level' => null, 'size' => null])
@php($tag = in_array((string) $level, ['1','2','3','4','5','6'], true) ? 'h'.$level : 'div')
<{{ $tag }} {{ $attributes->class(['font-semibold', 'text-2xl' => $size === 'xl', 'text-lg' => $size === 'lg']) }}>{{ $slot }}</{{ $tag }}>
