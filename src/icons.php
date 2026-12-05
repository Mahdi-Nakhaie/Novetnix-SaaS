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
        'send'=>'<path d="M21 3.5 10.6 13.9"/><path d="M21 3.5 14.6 20.4 10.6 13.9 4 9.5z"/><path d="M4 9.5 21 3.5"/>',
        'inbox'=>'<path d="M3.5 12.5h17v7a1.5 1.5 0 0 1-1.5 1.5H5a1.5 1.5 0 0 1-1.5-1.5z"/><path d="M3.5 12.5 6 4.5h12l2.5 8"/><path d="M9 12.5h6"/>',
        'close'=>'<path d="M6.8 6.8l10.4 10.4M17.2 6.8 6.8 17.2"/>',
        // A bare tick, for a box that already draws its own outline. The shape
        // carries the state; the colour only reinforces it.
        'tick'=>'<path d="M5 12.6 9.7 17.3 19 7.4"/>',
        'file'=>'<path d="M7 3.5h6.6L18 7.9V19a1.5 1.5 0 0 1-1.5 1.5H7A1.5 1.5 0 0 1 5.5 19V5A1.5 1.5 0 0 1 7 3.5Z"/><path d="M13.3 4v4.2h4.4"/>',
        'version'=>'<path d="M12 3.2 20 7.6v8.8L12 20.8 4 16.4V7.6z"/><path d="M4 7.6 12 12l8-4.4M12 12v8.8"/>',
        'measures'=>'<path d="M4 9.2h16M4 14.8h16M8 6.4v5.6M15 6.4v5.6M11 12.4v5.6M19 12.4v5.6"/>',
        // The workspace IDE. These name the tools the reader switches between,
        // so each shape has to be recognisable at 18-20px without its label.
        'files'=>'<path d="M8 3.5h5.4L18 8.1V17a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V5.5a2 2 0 0 1 2-2Z"/><path d="M13.2 4v4.3h4.4"/>',
        'alert'=>'<circle cx="12" cy="12" r="8.4"/><path d="M12 7.6v5.2"/><path d="M12 16.2h.01"/>',
        'database'=>'<ellipse cx="12" cy="6" rx="7.4" ry="2.8"/><path d="M4.6 6v12c0 1.5 3.3 2.8 7.4 2.8s7.4-1.3 7.4-2.8V6"/><path d="M4.6 12c0 1.5 3.3 2.8 7.4 2.8s7.4-1.3 7.4-2.8"/>',
        'sidebar'=>'<rect x="3" y="4" width="18" height="16" rx="2.6"/><path d="M9 4v16"/>',
        'panel'=>'<rect x="3" y="4" width="18" height="16" rx="2.6"/><path d="M3 14.5h18"/>',
        'play'=>'<path d="M8 5.2v13.6L19 12z"/>',
        'stop'=>'<rect x="6.4" y="6.4" width="11.2" height="11.2" rx="1.6"/>',
        'save'=>'<path d="M5 4h11.2L20 7.8V19a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1Z"/><path d="M8 4v5h7V4"/><path d="M8 20v-6h8v6"/>',
        'more'=>'<circle cx="5.5" cy="12" r="1.2"/><circle cx="12" cy="12" r="1.2"/><circle cx="18.5" cy="12" r="1.2"/>',
        'refresh'=>'<path d="M19.5 9.5A7.8 7.8 0 1 0 20 13"/><path d="M20 4.5v5h-5"/>',
        'collapse'=>'<path d="M6 5.5 12 11.5 18 5.5"/><path d="M6 12.5 12 18.5 18 12.5"/>',
        'download'=>'<path d="M12 4v11"/><path d="M7.4 10.8 12 15.4l4.6-4.6"/><path d="M5 19.5h14"/>',
        'copy'=>'<rect x="8" y="8" width="12" height="12" rx="2.4"/><path d="M16 8V6.4A2.4 2.4 0 0 0 13.6 4H6.4A2.4 2.4 0 0 0 4 6.4v7.2A2.4 2.4 0 0 0 6.4 16H8"/>',
        'chevron-down'=>'<path d="M6 9.5l6 6 6-6"/>',
        'chevron-right'=>'<path d="M9.5 6l6 6-6 6"/>',
        'split'=>'<rect x="3" y="4" width="18" height="16" rx="2.4"/><path d="M12 4v16"/>',
        'notebook'=>'<rect x="5" y="3.5" width="14" height="17" rx="2.2"/><path d="M8.6 8h6.8M8.6 12h6.8M8.6 16h4.2"/>',
        'settings'=>'<path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>',
        // Toolbar shapes. Every one of these sits alone in a button with no
        // label beside it, so the outline has to name the action by itself.
        'commit'=>'<circle cx="12" cy="12" r="3.4"/><path d="M12 3.2v5.4M12 15.4v5.4"/>',
        'snippets'=>'<path d="M9.4 5.4 4.6 12l4.8 6.6"/><path d="M14.6 5.4 19.4 12l-4.8 6.6"/>',
        'format'=>'<path d="M4 6h16M4 12h10M4 18h13"/><path d="M17.4 15.6 20 18l-2.6 2.4"/>',
        'diff'=>'<rect x="3.4" y="4" width="7.2" height="16" rx="2"/><rect x="13.4" y="4" width="7.2" height="16" rx="2"/><path d="M6 9h1.9M16 15h1.9"/>',
        'occurrences'=>'<rect x="3.6" y="5" width="16.8" height="4" rx="1.4"/><rect x="3.6" y="11" width="16.8" height="4" rx="1.4"/><path d="M3.6 19h11.6"/>',
        'minimap'=>'<path d="M4 5.5h8.5M4 9.5h12M4 13.5h6M4 17.5h10"/><path d="M19.5 5v14"/>',
        'search-files'=>'<circle cx="10.4" cy="10.4" r="5.9"/><path d="M14.7 14.7 20 20"/><path d="M6.4 3.4h8"/><path d="M3.4 6.4v-1a2 2 0 0 1 2-2"/>',
        // The notebook's run controls: play, then play and move on, then play
        // everything. The bar after each triangle is what tells them apart.
        'play-next'=>'<path d="M6 5.4v13.2L14.6 12z"/><path d="M18 5.4v13.2"/>',
        'play-all'=>'<path d="M4.6 5.6v12.8L11.4 12z"/><path d="M11.8 5.6v12.8L18.6 12z"/><path d="M21 5.6v12.8"/>',
        // Image processing and its two galleries: a picture frame, and a chart
        // with axes. Both stand alone in a tab or an empty state.
        'image'=>'<rect x="3.4" y="4.4" width="17.2" height="15.2" rx="2.6"/><circle cx="8.6" cy="9.4" r="1.6"/><path d="M4.4 17.2l4.6-4.4 3.2 3 2.6-2.4 4.8 4.2"/>',
        'chart'=>'<path d="M4 4v16h16"/><path d="M7.4 15.4l3.4-4.2 3 2.4 3.8-5.2"/>',
        // Gamification. Each of these names one card's subject, so the shape has
        // to be readable on its own at 20px.
        'bell'=>'<path d="M12 3.4v1.8"/><path d="M12 5.2a5.6 5.6 0 0 0-5.6 5.6v3.1l-1.7 2.4a1 1 0 0 1 .8 1.6h13a1 1 0 0 1 .8-1.6l-1.7-2.4V10.8a5.6 5.6 0 0 0-5.6-5.6"/><path d="M9.7 19.4a2.6 2.6 0 0 1 4.6 0"/>',
        'moon'=>'<path d="M19.4 14.6A8 8 0 1 0 9.4 4.6 6.4 6.4 0 0 0 19.4 14.6z"/>',
        'flame'=>'<path d="M12 20.8c3.5 0 5.9-2.6 5.9-5.9 0-3.3-2.4-5.1-3.3-7.3-.9-2.2-.4-3.9-2.6-4.5-1.4 2.3-.6 3.8-1.6 5.3-1.4 2.2-4.3 3.1-4.3 6.5 0 3.3 2.4 5.9 5.9 5.9z"/><path d="M12 17.4c1.4 0 2.3-1 2.3-2.3 0-1.3-1-1.9-1.4-2.9"/>',
        'book'=>'<path d="M4.6 4.8a1.8 1.8 0 0 1 1.8-1.8h12.8a1 1 0 0 1 1 1v15a1 1 0 0 1-1 1H6.4a1.8 1.8 0 0 0-1.8-1.8z"/><path d="M8.2 3v18M4.6 7.6h3.6"/>',
        'shield'=>'<path d="M12 3.4 4.9 6.2v5.4c0 4.2 3 7.2 7.1 9 4.1-1.8 7.1-4.8 7.1-9V6.2z"/><path d="M9 11.6l2.1 2.2 3.9-4.2"/>',
        'target'=>'<circle cx="12" cy="12" r="8.4"/><circle cx="12" cy="12" r="4.2"/><circle cx="12" cy="12" r="1.1" fill="currentColor" stroke="none"/>',
        'trophy'=>'<path d="M8.2 3.8h7.6v3.4a3.8 3.8 0 0 1-7.6 0z"/><path d="M7.4 4.6a2.4 2.4 0 0 0 0 4.4M16.6 4.6a2.4 2.4 0 0 1 0 4.4"/><path d="M12 10.8v3.4"/><path d="M8 14.2h8l-.6 3.4a1 1 0 0 1-1 1.2H9.6a1 1 0 0 1-1-1.2z"/>',
        'layers'=>'<path d="M12 3.6 3.8 8 12 12.4 20.2 8z"/><path d="M3.8 12.2 12 16.6 20.2 12.2"/><path d="M3.8 16.4 12 20.8 20.2 16.4"/>',
    ];
    $body=$paths[$name] ?? $paths['grid'];
    return '<svg viewBox="0 0 24 24" width="'.$size.'" height="'.$size.'" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.$body.'</svg>';
}
