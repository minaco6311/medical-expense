@props(['name'])
<svg {{ $attributes->class('ui-icon') }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    @switch($name)
        @case('arrow-left')
            <path d="M19 12H5m6-6-6 6 6 6"/>
            @break
        @case('plus')
            <path d="M12 5v14M5 12h14"/>
            @break
        @case('trash')
            <path d="M4 7h16M10 11v6m4-6v6M6 7l1 13h10l1-13M9 7V4h6v3"/>
            @break
        @case('refresh')
            <path d="M20 11a8 8 0 0 0-14.6-4.5M4 4v4h4m-4 5a8 8 0 0 0 14.6 4.5M20 20v-4h-4"/>
            @break
        @case('check')
            <path d="m5 12.5 4.5 4.5L19 7.5"/>
            @break
        @case('undo')
            <path d="M9 14 4 9l5-5M4 9h10a6 6 0 0 1 0 12h-3"/>
            @break
        @case('x')
            <path d="M6 6l12 12M18 6 6 18"/>
            @break
        @case('chevron-right')
            <path d="m9 5 7 7-7 7"/>
            @break
        @case('camera')
            <path d="M3 6.5h4l1.5-2h7l1.5 2h4v13H3z"/><circle cx="12" cy="13" r="3.4"/>
            @break
        @case('pen')
            <path d="M4 20h4l12-12a2.8 2.8 0 0 0-4-4L4 16zM14.4 5.6l4 4M3 8h6M3 4h7"/>
            @break
        @case('train')
            <rect x="4" y="3" width="16" height="15" rx="5"/><path d="M8 3v6h8V3M8 18l-3 3m11-3 3 3m-4-7h1m-8 0h1"/>
            @break
        @case('home')
            <path d="m3 10 9-7 9 7M5 9v11h14V9M10 20v-6h4v6"/>
            @break
        @case('list')
            <path d="M9 5h11M9 12h11M9 19h11M4 5h.01M4 12h.01M4 19h.01"/>
            @break
        @case('add')
            <circle cx="12" cy="12" r="9"/><path d="M8.5 12h7M12 8.5v7"/>
            @break
        @case('chart')
            <rect x="4" y="12" width="4" height="8" rx="1"/><rect x="10" y="4" width="4" height="16" rx="1"/><rect x="16" y="8" width="4" height="12" rx="1"/>
            @break
        @case('settings')
            <path d="M10 3h4l.7 2.2 1.9 1.1 2.3-.5 2 3.4-1.6 1.7v2.2l1.6 1.7-2 3.4-2.3-.5-1.9 1.1L14 21h-4l-.7-2.2-1.9-1.1-2.3.5-2-3.4 1.6-1.7v-2.2L3.1 9.2l2-3.4 2.3.5 1.9-1.1L10 3z"/><circle cx="12" cy="12" r="3"/>
            @break
    @endswitch
</svg>
