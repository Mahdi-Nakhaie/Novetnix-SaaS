/**
 * WCAG contrast, computed instead of assumed.
 *
 * A palette can look right and still fail for someone reading it in sunlight on
 * a phone. The showcase prints the ratio beside each pair of colours it relies
 * on, and the test suite asserts the same numbers, so a token change that dims a
 * label is caught rather than shipped.
 *
 * Only the forms the token file actually uses are parsed: `#rgb` and `#rrggbb`.
 * Anything else returns `null` and callers skip the check rather than guess.
 */

export type Rgb = readonly [number, number, number];

export function parseHex(value: string): Rgb | null {
  const hex = value.trim().replace(/^#/, '');
  if (hex.length === 3) {
    const [r, g, b] = [...hex].map((char) => Number.parseInt(char + char, 16));
    if (r === undefined || g === undefined || b === undefined || Number.isNaN(r + g + b)) return null;
    return [r, g, b];
  }
  if (hex.length === 6) {
    const r = Number.parseInt(hex.slice(0, 2), 16);
    const g = Number.parseInt(hex.slice(2, 4), 16);
    const b = Number.parseInt(hex.slice(4, 6), 16);
    if ([r, g, b].some((channel) => Number.isNaN(channel))) return null;
    return [r, g, b];
  }
  return null;
}

function channelLuminance(channel: number): number {
  const value = channel / 255;
  return value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
}

export function relativeLuminance(color: Rgb): number {
  const [r, g, b] = color;
  return 0.2126 * channelLuminance(r) + 0.7152 * channelLuminance(g) + 0.0722 * channelLuminance(b);
}

/** The WCAG 2.1 contrast ratio between two hex colours, or `null` if unparseable. */
export function contrastRatio(foreground: string, background: string): number | null {
  const fg = parseHex(foreground);
  const bg = parseHex(background);
  if (fg === null || bg === null) return null;
  const lighter = Math.max(relativeLuminance(fg), relativeLuminance(bg));
  const darker = Math.min(relativeLuminance(fg), relativeLuminance(bg));
  return (lighter + 0.05) / (darker + 0.05);
}

export type ContrastLevel = 'AAA' | 'AA' | 'AA-Large' | 'fail';

/**
 * The level a pair reaches for body text. `large` is for 18.66px bold or 24px
 * regular, where WCAG asks for 3:1 instead of 4.5:1.
 */
export function contrastLevel(ratio: number | null, large = false): ContrastLevel {
  if (ratio === null) return 'fail';
  if (ratio >= 7) return 'AAA';
  if (ratio >= 4.5) return 'AA';
  if (large && ratio >= 3) return 'AA-Large';
  return 'fail';
}

/** Body text is readable at AA or better. */
export function isReadable(foreground: string, background: string): boolean {
  return contrastLevel(contrastRatio(foreground, background)) === 'AA' || contrastLevel(contrastRatio(foreground, background)) === 'AAA';
}
