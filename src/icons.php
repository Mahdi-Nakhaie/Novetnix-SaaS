<?php
declare(strict_types=1);

// The panel's icon set. It lives on its own because the workspace views draw
// icons in pages they render without the rest of the view layer, and pulling
// that file in for one helper would drag its page builders along with it.
function panel_icon(string $name,int $size=20): string {
    $paths=[
        'grid'=>'<rect x="3.5" y="3.5" width="7" height="7" rx="2"/><rect x="13.5" y="3.5" width="7" height="7" rx="2"/><rect x="3.5" y="13.5" width="7" height="7" rx="2"/><rect x="13.5" y="13.5" width="7" height="7" rx="2"/>',
        'route'=>'<circle cx="6" cy="6" r="2.4"/><circle cx="18" cy="18" r="2.4"/><path d="M8.4 6H14a4 4 0 0 1 0 8H9.5a3.5 3.5 0 0 0 0 7H15"/>',
        'folder'=>'<path d="M3 7.5A2.5 2.5 0 0 1 5.5 5h3.2l2 2.2h7.8A2.5 2.5 0 0 1 21 9.7v7.8A2.5 2.5 0 0 1 18.5 20h-13A2.5 2.5 0 0 1 3 17.5z"/>',
        'flag'=>'<path d="M5.5 21V4"/><path d="M5.5 5.2h10.8l-1.9 3.9 1.9 3.9H5.5"/>',
        'users'=>'<circle cx="9" cy="8" r="3"/><path d="M3.2 19.6c.5-3.2 2.9-4.9 5.8-4.9s5.3 1.7 5.8 4.9"/><path d="M16 5.6a3 3 0 0 1 0 5.6"/><path d="M17.4 15.2c2.1.6 3.3 2.1 3.6 4.4"/>',
        'mail'=>'<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M4.2 7.4 12 13l7.8-5.6"/>',
        'spark'=>'<path d="M12 3.2l1.9 5.1 5.1 1.9-5.1 1.9L12 17.2l-1.9-5.1L5 10.2l5.1-1.9z"/><path d="M18.4 16.2l.7 1.9 1.9.7-1.9.7-.7 1.9-.7-1.9-1.9-.7 1.9-.7z"/>',
        'card'=>'<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18"/><path d="M7 15h3"/>',
        'lifebuoy'=>'<circle cx="12" cy="12" r="8.4"/><circle cx="12" cy="12" r="3.4"/><path d="M6.1 6.1l3.5 3.5M17.9 6.1l-3.5 3.5M6.1 17.9l3.5-3.5M17.9 17.9l-3.5-3.5"/>',
        'award'=>'<circle cx="12" cy="9" r="5"/><path d="M8.6 13.4 7 21l5-2.6L17 21l-1.6-7.6"/>',
        'calendar'=>'<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4M16 3v4"/><path d="M8 14h2M14 14h2M8 17.5h2"/>',
        'user'=>'<circle cx="12" cy="8" r="3.6"/><path d="M4.6 20c.8-3.5 3.7-5.3 7.4-5.3s6.6 1.8 7.4 5.3"/>',
        'gear'=>'<circle cx="12" cy="12" r="3"/><path d="M12 3v2.4M12 18.6V21M3 12h2.4M18.6 12H21M5.6 5.6l1.7 1.7M16.7 16.7l1.7 1.7M18.4 5.6l-1.7 1.7M7.3 16.7l-1.7 1.7"/>',
        'pencil'=>'<path d="M4 20.2l.9-4.2L15.8 5.1a2.2 2.2 0 0 1 3.1 3.1L8.2 19.1z"/><path d="M13.9 7l3.1 3.1"/>',
        'terminal'=>'<rect x="3" y="4" width="18" height="16" rx="3"/><path d="M7.2 9.4 10 12l-2.8 2.6M13 15h4"/>',
        'window'=>'<rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 9h18"/><path d="M6.6 6.5h.01M9.4 6.5h.01"/>',
        'badge'=>'<path d="M12 3.2l2.3 1.7 2.9-.2 1 2.7 2.3 1.7-1 2.7 1 2.7-2.3 1.7-1 2.7-2.9-.2L12 20.8l-2.3-1.7-2.9.2-1-2.7L3.5 15l1-2.7-1-2.7 2.3-1.7 1-2.7 2.9.2z"/><path d="M9.2 12.1l2 2 3.6-3.8"/>',
        'external'=>'<path d="M14 4h6v6"/><path d="M20 4l-7.5 7.5"/><path d="M18 14.5V18a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h3.5"/>',
        'logout'=>'<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3"/><path d="M10 8l-4 4 4 4M6 12h9"/>',
        'chevron'=>'<path d="M14.5 6 8.5 12l6 6"/>',
        'search'=>'<circle cx="10.8" cy="10.8" r="6.3"/><path d="M15.4 15.4 20 20"/>',
        'trash'=>'<path d="M4 7h16"/><path d="M9.5 7V5.2A1.2 1.2 0 0 1 10.7 4h2.6a1.2 1.2 0 0 1 1.2 1.2V7"/><path d="M6.4 7l.8 11.2A2 2 0 0 0 9.2 20h5.6a2 2 0 0 0 2-1.8L17.6 7"/><path d="M10.4 11v5M13.6 11v5"/>',
        'lock'=>'<rect x="4.5" y="10" width="15" height="10.5" rx="2.6"/><path d="M8 10V7.5a4 4 0 0 1 8 0V10"/><path d="M12 14.2v2.4"/>',
        'chain'=>'<path d="M10.6 13.4a3.6 3.6 0 0 0 5.1 0l2.4-2.4a3.6 3.6 0 0 0-5.1-5.1l-1.1 1.1"/><path d="M13.4 10.6a3.6 3.6 0 0 0-5.1 0l-2.4 2.4a3.6 3.6 0 0 0 5.1 5.1l1.1-1.1"/>',
        'tag'=>'<path d="M4 5.5A1.5 1.5 0 0 1 5.5 4h5.2c.5 0 1 .2 1.4.6l7.3 7.3a1.8 1.8 0 0 1 0 2.5l-5 5a1.8 1.8 0 0 1-2.5 0l-7.3-7.3A2 2 0 0 1 4 10.7z"/><circle cx="8.4" cy="8.4" r="1.3"/>',
        'note'=>'<path d="M6 3.5h8.6L19 7.9V19a1.5 1.5 0 0 1-1.5 1.5H6A1.5 1.5 0 0 1 4.5 19V5A1.5 1.5 0 0 1 6 3.5Z"/><path d="M14.4 4v4.2h4.2"/><path d="M8 12h8M8 15.5h5.5"/>',
        'check'=>'<rect x="3.5" y="4" width="17" height="16" rx="3"/><path d="M7.6 12.2l2.9 2.9 5.9-6.2"/>',
        'plus'=>'<path d="M12 5v14M5 12h14"/>',
        'clock'=>'<circle cx="12" cy="12" r="8.4"/><path d="M12 7.5V12l3.2 2"/>',
        'close'=>'<path d="M6.8 6.8l10.4 10.4M17.2 6.8 6.8 17.2"/>',
        // A bare tick, for a box that already draws its own outline. The shape
        // carries the state; the colour only reinforces it.
        'tick'=>'<path d="M5 12.6 9.7 17.3 19 7.4"/>',
        'file'=>'<path d="M7 3.5h6.6L18 7.9V19a1.5 1.5 0 0 1-1.5 1.5H7A1.5 1.5 0 0 1 5.5 19V5A1.5 1.5 0 0 1 7 3.5Z"/><path d="M13.3 4v4.2h4.4"/>',
        'version'=>'<path d="M12 3.2 20 7.6v8.8L12 20.8 4 16.4V7.6z"/><path d="M4 7.6 12 12l8-4.4M12 12v8.8"/>',
        'measures'=>'<path d="M4 9.2h16M4 14.8h16M8 6.4v5.6M15 6.4v5.6M11 12.4v5.6M19 12.4v5.6"/>',
    ];
    $body=$paths[$name] ?? $paths['grid'];
    return '<svg viewBox="0 0 24 24" width="'.$size.'" height="'.$size.'" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.$body.'</svg>';
}
