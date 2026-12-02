@props(['name', 'variant' => null])
@php
    $path = match ($name) {
        'plus' => 'M12 5v14M5 12h14',
        'chevron-down' => 'm6 9 6 6 6-6',
        'chevron-right' => 'm9 6 6 6-6 6',
        'chevrons-up-down' => 'm8 10 4-4 4 4m-8 4 4 4 4-4',
        'check' => 'm5 12 4 4L19 6',
        'bars-2' => 'M4 8h16M4 16h16',
        'x-mark' => 'm6 6 12 12M6 18 18 6',
        'lock-closed' => 'M7 11V8a5 5 0 0 1 10 0v3M5 11h14v10H5z',
        'qr-code' => 'M3 3h7v7H3zm11 0h7v7h-7zM3 14h7v7H3zm11 0h3v3h-3zm3 3h4v4h-4z',
        'document-duplicate' => 'M8 7h12v14H8zM4 17V3h12',
        'loading' => 'M12 3a9 9 0 1 1-9 9',
        'information-circle' => 'M12 10v7m0-10h.01M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18',
        'x-circle' => 'm9 9 6 6m-6 0 6-6m-3-6a9 9 0 1 0 0 18 9 9 0 1 0 0-18',
        default => null,
    };
@endphp
@if ($path)
    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" {{ $attributes->class(['c-icon', 'animate-spin' => $name === 'loading']) }}><path d="{{ $path }}" /></svg>
@endif
