import type { SVGProps } from 'react';

/**
 * The handful of glyphs the shared surfaces need.
 *
 * These are inline paths rather than an icon package. The workspace needs about
 * a dozen symbols, and an icon set would add a multi-megabyte dependency for
 * them; the project already draws its own icons in PHP (`src/icons.php`), so
 * this follows the same practice on the React side.
 */
const PATHS = {
  check: 'M20 6 9 17l-5-5',
  alert: 'M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z',
  info: 'M12 16v-4m0-4h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
  close: 'M18 6 6 18M6 6l12 12',
  search: 'M21 21l-4.3-4.3M17 11a6 6 0 1 1-12 0 6 6 0 0 1 12 0Z',
  lock: 'M7 11V7a5 5 0 0 1 10 0v4M5 11h14v10H5z',
  folder: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z',
  file: 'M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8Zm0 0v5h5',
  terminal: 'm4 17 6-6-6-6M12 19h8',
  plus: 'M12 5v14M5 12h14',
  refresh: 'M21 12a9 9 0 1 1-3-6.7L21 8M21 3v5h-5',
  inbox: 'M3 12h5l2 3h4l2-3h5M5 5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z',
  chevron: 'm9 6 6 6-6 6',
  // The explorer's own five. Each is a single path with subpaths, the same
  // shape the rest of this list uses, so the icon set stays one file and one
  // stroke weight instead of growing an icon dependency.
  upload: 'M12 16V4m0 0L7 9m5-5 5 5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2',
  download: 'M12 4v12m0 0 5-5m-5 5-5-5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2',
  trash: 'M4 7h16M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M10 11v6M14 11v6',
  pencil: 'M4 20h4L20 8a2.83 2.83 0 0 0-4-4L4 16Zm10-14 4 4',
  more: 'M12 6h.01M12 12h.01M12 18h.01',
  move: 'M5 12h14m0 0-5-5m5 5-5 5',
  copy: 'M8 8h12v12H8zM4 16V4h12',
  eye: 'M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z',
  eyeOff: 'M3 3l18 18M10.6 6.2A9.9 9.9 0 0 1 12 6c6.4 0 10 7 10 7a17 17 0 0 1-3 3.9M6.1 8.6A17 17 0 0 0 2 13s3.6 7 10 7a9.7 9.7 0 0 0 3.4-.6',
} as const;

export type GlyphName = keyof typeof PATHS;

export interface GlyphProps extends Omit<SVGProps<SVGSVGElement>, 'name'> {
  readonly name: GlyphName;
  /** Square size in pixels. 16 for inline, 20 for controls, 24 for empty states. */
  readonly size?: number;
  /** Set when the icon is the only label. Decorative icons stay hidden. */
  readonly title?: string;
}

export function Glyph({ name, size = 20, title, ...rest }: GlyphProps) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.8}
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden={title === undefined ? true : undefined}
      role={title === undefined ? undefined : 'img'}
      focusable="false"
      {...rest}
    >
      {title !== undefined && <title>{title}</title>}
      <path d={PATHS[name]} />
    </svg>
  );
}
