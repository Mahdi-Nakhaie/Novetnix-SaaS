import { createTheme, type Theme } from '@mui/material/styles';

/**
 * The bridge between the project's existing token layer and MUI.
 *
 * `public/assets/design-system.css` already defines every brand value as an
 * `--nv-*` custom property, and the panel stylesheet is built on it. Rather than
 * copying the hex values into TypeScript — where they would drift the moment the
 * token file changed — the theme reads them from the document at mount time and
 * falls back to the documented brand value if a token is ever missing.
 *
 * This is the base only: typography families, direction, and the semantic roles
 * MUI needs to paint a component. The full scale (type ramp, elevation, the
 * component variants) belongs to the Design System task, which will extend this
 * file rather than replace the token layer.
 */

const FALLBACK = {
  purple: '#6A0DAD',
  purpleStrong: '#4E087F',
  purpleHover: '#7E1CC4',
  slate: '#708090',
  gold: '#B8860B',
  goldStrong: '#8A6100',
  success: '#1F8A53',
  warning: '#B7791F',
  danger: '#B42318',
  info: '#2B6CB0',
  surface: '#FFFFFF',
  background: '#F5F5F5',
  text: '#28123E',
  textSecondary: '#3F4B57',
  textMuted: '#708090',
  border: '#E2E6EA',
  fontFa: "'Vazirmatn','Inter',system-ui,sans-serif",
  fontCode: "'JetBrains Mono',ui-monospace,SFMono-Regular,Consolas,monospace",
  lhBody: '1.85',
  radius: 10,
  space: 4,
} as const;

function readToken(name: string, fallback: string): string {
  if (typeof document === 'undefined') return fallback;
  const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return value === '' ? fallback : value;
}

function readPx(name: string, fallback: number): number {
  const raw = readToken(name, '');
  const parsed = Number.parseFloat(raw);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback;
}

/**
 * Persian needs a taller line box than Latin at the same size, which is why the
 * body height comes from the token file rather than from MUI's default.
 */
export function createWorkspaceTheme(): Theme {
  const purple = readToken('--nv-purple', FALLBACK.purple);
  const fontFa = readToken('--nv-font-fa', FALLBACK.fontFa);
  const lineHeight = Number.parseFloat(readToken('--nv-lh-body', FALLBACK.lhBody));

  return createTheme({
    // RTL is a property of the product, not of a component: setting it here makes
    // every logical property MUI emits resolve against a right-to-left box.
    direction: 'rtl',
    // The project's spacing ramp is a 4px grid (--nv-s1 … --nv-s20), so MUI's
    // multiplier is 4 and `p: 4` means 16px — the same value as --nv-s4.
    spacing: readPx('--nv-s1', FALLBACK.space),
    shape: { borderRadius: readPx('--nv-r-md', FALLBACK.radius) },
    palette: {
      mode: 'light',
      primary: {
        main: purple,
        dark: readToken('--nv-purple-strong', FALLBACK.purpleStrong),
        light: readToken('--nv-purple-hover', FALLBACK.purpleHover),
        contrastText: '#FFFFFF',
      },
      secondary: {
        main: readToken('--nv-gold', FALLBACK.gold),
        dark: readToken('--nv-gold-strong', FALLBACK.goldStrong),
        contrastText: '#FFFFFF',
      },
      success: { main: readToken('--nv-success', FALLBACK.success) },
      warning: { main: readToken('--nv-warning', FALLBACK.warning) },
      error: { main: readToken('--nv-danger', FALLBACK.danger) },
      info: { main: readToken('--nv-info', FALLBACK.info) },
      background: {
        default: readToken('--nv-bg', FALLBACK.background),
        paper: readToken('--nv-surface-1', FALLBACK.surface),
      },
      text: {
        primary: readToken('--nv-text', FALLBACK.text),
        secondary: readToken('--nv-text-2', FALLBACK.textSecondary),
        disabled: readToken('--nv-text-muted', FALLBACK.textMuted),
      },
      divider: readToken('--nv-border', FALLBACK.border),
    },
    typography: {
      fontFamily: fontFa,
      // Latin text and numerals keep Inter, which is the family the site already
      // pairs with Vazirmatn for mixed content.
      body1: { fontFamily: fontFa, lineHeight },
      body2: { fontFamily: fontFa, lineHeight },
      button: { fontFamily: fontFa, fontWeight: 700, textTransform: 'none' },
      h1: { fontFamily: fontFa, lineHeight: 1.5 },
      h2: { fontFamily: fontFa, lineHeight: 1.5 },
      h3: { fontFamily: fontFa, lineHeight: 1.55 },
      h4: { fontFamily: fontFa, lineHeight: 1.55 },
      h5: { fontFamily: fontFa, lineHeight: 1.6 },
      h6: { fontFamily: fontFa, lineHeight: 1.6 },
      caption: { fontFamily: fontFa, lineHeight: 1.6 },
    },
  });
}

/** Code samples and file paths keep the monospace family and left-to-right flow. */
export const codeTextStyle = {
  fontFamily: readToken('--nv-font-code', FALLBACK.fontCode),
  direction: 'ltr',
  unicodeBidi: 'isolate',
} as const;
