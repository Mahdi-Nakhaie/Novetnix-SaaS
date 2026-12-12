import type { ThemeMode } from './theme-mode';

/**
 * The design tokens the workspace's React surfaces are built from.
 *
 * Noventix already has one token layer — the `--nv-*` custom properties in
 * `public/assets/design-system.css` — and the panel, the admin console and the
 * public site all read it. This module does not replace it and does not hold a
 * second copy of it: it reads the same custom properties off a probe element at
 * theme-creation time, so a colour changes in that one file and every React
 * surface follows on the next render.
 *
 * The type ramp is the one exception, and it is deliberate. The shared ramp tops
 * out at a 14px body, which the panel already found too small for Persian and
 * raised for itself (`--pn-text-body`). A code editor is read for hours at a
 * time, so the workspace's ramp starts at a 16px body and is defined here, once,
 * rather than as scattered `fontSize` literals in components.
 */

export interface DesignTokens {
  readonly color: {
    readonly brand: {
      readonly purple: string;
      readonly purpleStrong: string;
      readonly purpleHover: string;
      readonly purpleSoft: string;
      readonly purpleLine: string;
      readonly slate: string;
      readonly slateSoft: string;
      readonly slateLine: string;
      readonly gold: string;
      readonly goldStrong: string;
      readonly goldSoft: string;
      readonly goldLine: string;
    };
    readonly role: {
      readonly background: string;
      readonly surface1: string;
      readonly surface2: string;
      readonly surface3: string;
      readonly border: string;
      readonly borderStrong: string;
      readonly text: string;
      readonly textSecondary: string;
      readonly textMuted: string;
    };
    readonly status: {
      readonly success: string;
      readonly successSoft: string;
      readonly successLine: string;
      readonly warning: string;
      readonly warningSoft: string;
      readonly warningLine: string;
      readonly danger: string;
      readonly dangerSoft: string;
      readonly dangerLine: string;
      readonly info: string;
      readonly infoSoft: string;
      readonly infoLine: string;
    };
  };
  readonly font: {
    readonly persian: string;
    readonly latin: string;
    readonly code: string;
  };
  readonly type: {
    readonly display: TypeStep;
    readonly h1: TypeStep;
    readonly h2: TypeStep;
    readonly h3: TypeStep;
    readonly h4: TypeStep;
    readonly h5: TypeStep;
    readonly h6: TypeStep;
    readonly bodyLarge: TypeStep;
    readonly body: TypeStep;
    readonly bodySmall: TypeStep;
    readonly label: TypeStep;
    readonly caption: TypeStep;
    readonly button: TypeStep;
    readonly code: TypeStep;
  };
  readonly space: typeof SPACE_SCALE;
  readonly radius: {
    readonly xs: number;
    readonly sm: number;
    readonly md: number;
    readonly lg: number;
    readonly xl: number;
    readonly pill: number;
  };
  readonly elevation: {
    readonly none: string;
    readonly sm: string;
    readonly md: string;
    readonly lg: string;
  };
  readonly motion: {
    readonly instant: string;
    readonly fast: string;
    readonly normal: string;
    readonly medium: string;
    readonly ease: string;
    readonly easeIn: string;
    readonly easeOut: string;
  };
}

export interface TypeStep {
  readonly size: string;
  readonly weight: number;
  readonly lineHeight: number;
  readonly letterSpacing?: string;
}

/**
 * The 4pt grid, in the same order and with the same names as `--nv-s*`, so a
 * value read from CSS and a value read here are interchangeable.
 */
export const SPACE_SCALE = {
  s0: 0,
  s1: 4,
  s2: 8,
  s3: 12,
  s4: 16,
  s5: 20,
  s6: 24,
  s8: 32,
  s10: 40,
  s12: 48,
  s16: 64,
  s20: 80,
} as const;

/**
 * The workspace type ramp. Persian loses its joins and ascenders at small
 * sizes, so the smallest body step is 15px and the reading size is 16px.
 */
const TYPE_RAMP: DesignTokens['type'] = {
  display: { size: '2.5rem', weight: 700, lineHeight: 1.25, letterSpacing: '-0.02em' },
  h1: { size: '2rem', weight: 700, lineHeight: 1.3, letterSpacing: '-0.015em' },
  h2: { size: '1.625rem', weight: 700, lineHeight: 1.35 },
  h3: { size: '1.375rem', weight: 700, lineHeight: 1.4 },
  h4: { size: '1.25rem', weight: 700, lineHeight: 1.45 },
  h5: { size: '1.1875rem', weight: 700, lineHeight: 1.5 },
  h6: { size: '1.125rem', weight: 700, lineHeight: 1.55 },
  // A lead paragraph sits below the smallest heading: an h6 that renders smaller
  // than body copy is a heading nobody can see the edge of.
  bodyLarge: { size: '1.0625rem', weight: 400, lineHeight: 1.85 },
  body: { size: '1rem', weight: 400, lineHeight: 1.85 },
  bodySmall: { size: '0.9375rem', weight: 400, lineHeight: 1.8 },
  label: { size: '0.875rem', weight: 600, lineHeight: 1.6 },
  caption: { size: '0.8125rem', weight: 400, lineHeight: 1.65 },
  button: { size: '0.9375rem', weight: 700, lineHeight: 1.6 },
  code: { size: '0.875rem', weight: 400, lineHeight: 1.7 },
};

/**
 * Used when there is no document (Node, tests, SSR) and whenever a custom
 * property is missing. These are the values `design-system.css` ships with, so
 * the fallback agrees with the file rather than inventing a second palette.
 */
const FALLBACK = {
  light: {
    background: '#F5F5F5',
    surface1: '#FFFFFF',
    surface2: '#F1EEF5',
    surface3: '#E9E4F0',
    border: '#E4DFEA',
    borderStrong: '#D3CBDE',
    text: '#211B2A',
    textSecondary: '#62596D',
    textMuted: '#7A7285',
  },
  dark: {
    background: '#0B0A10',
    surface1: '#12101A',
    surface2: '#191623',
    surface3: '#211D2D',
    border: '#302A3D',
    borderStrong: '#3E374D',
    text: '#F5F2FA',
    textSecondary: '#AAA2B6',
    textMuted: '#8B839A',
  },
  brand: {
    purple: '#6A0DAD',
    purpleStrong: '#4E087F',
    purpleHover: '#7E1CC4',
    purpleSoft: '#F3EAF9',
    purpleLine: '#DCC6EC',
    purpleHoverDark: '#A65AE0',
    purpleSoftDark: '#241833',
    purpleLineDark: '#4A3263',
    slate: '#708090',
    slateSoft: '#EEF1F4',
    slateLine: '#D5DBE1',
    gold: '#B8860B',
    goldStrong: '#8A6100',
    goldSoft: '#FBF4E2',
    goldLine: '#EBD9AC',
  },
  status: {
    success: '#1F8A53',
    successSoft: '#E9F6EF',
    successLine: '#BFE3CF',
    warning: '#B7791F',
    warningSoft: '#FDF4E3',
    warningLine: '#EED9AF',
    danger: '#B42318',
    dangerSoft: '#FDECEA',
    dangerLine: '#F3C4BF',
    info: '#2B6CB0',
    infoSoft: '#E8F0FA',
    infoLine: '#C3D8EF',
  },
  font: {
    persian: "'Vazirmatn','Inter',system-ui,sans-serif",
    latin: "'Inter','Vazirmatn',system-ui,sans-serif",
    code: "'JetBrains Mono',ui-monospace,SFMono-Regular,Consolas,monospace",
  },
  radius: { xs: 4, sm: 6, md: 10, lg: 14, xl: 20, pill: 9999 },
  elevation: {
    none: 'none',
    sm: '0 2px 8px rgba(40,18,62,.07)',
    md: '0 8px 24px rgba(40,18,62,.10)',
    lg: '0 16px 48px rgba(40,18,62,.14)',
  },
  motion: {
    instant: '80ms',
    fast: '120ms',
    normal: '180ms',
    medium: '240ms',
    ease: 'cubic-bezier(.2,0,0,1)',
    easeIn: 'cubic-bezier(0,0,.2,1)',
    easeOut: 'cubic-bezier(.4,0,1,1)',
  },
} as const;

function readTokensFrom(element: Element | null): ((name: string, fallback: string) => string) {
  if (element === null || typeof getComputedStyle !== 'function') return (_name, fallback) => fallback;
  const style = getComputedStyle(element);
  return (name, fallback) => style.getPropertyValue(name).trim() || fallback;
}

function readPx(read: (name: string, fallback: string) => string, name: string, fallback: number): number {
  const parsed = Number.parseFloat(read(name, ''));
  return Number.isFinite(parsed) && parsed >= 0 ? parsed : fallback;
}

/**
 * Reads the token set for one mode.
 *
 * The dark values live under `[data-theme="dark"]` in the shared stylesheet, and
 * a custom property is resolved from the nearest declaration, so a probe element
 * carrying that attribute computes the dark values while everything else keeps
 * inheriting from the root. That is what makes the dark palette come from the
 * same file as the light one instead of a second list in TypeScript.
 */
export function readDesignTokens(mode: ThemeMode): DesignTokens {
  let read = readTokensFrom(null);
  if (typeof document !== 'undefined' && document.body !== null) {
    const probe = document.createElement('div');
    if (mode === 'dark') probe.setAttribute('data-theme', 'dark');
    // Hidden rather than detached: getComputedStyle returns nothing for an
    // element that is not in the tree.
    probe.setAttribute('aria-hidden', 'true');
    probe.style.cssText = 'position:absolute;width:0;height:0;overflow:hidden;pointer-events:none';
    document.body.appendChild(probe);
    try {
      read = readTokensFrom(probe);
      return buildTokens(read, mode);
    } finally {
      probe.remove();
    }
  }
  return buildTokens(read, mode);
}

function buildTokens(read: (name: string, fallback: string) => string, mode: ThemeMode): DesignTokens {
  const role = mode === 'dark' ? FALLBACK.dark : FALLBACK.light;
  const soft = (name: string, fallback: string): string => read(name, fallback);

  return {
    color: {
      brand: {
        purple: read('--nv-purple', FALLBACK.brand.purple),
        purpleStrong: read('--nv-purple-strong', FALLBACK.brand.purpleStrong),
        purpleHover: read('--nv-purple-hover', mode === 'dark' ? FALLBACK.brand.purpleHoverDark : FALLBACK.brand.purpleHover),
        purpleSoft: soft('--nv-purple-soft', mode === 'dark' ? FALLBACK.brand.purpleSoftDark : FALLBACK.brand.purpleSoft),
        purpleLine: soft('--nv-purple-line', mode === 'dark' ? FALLBACK.brand.purpleLineDark : FALLBACK.brand.purpleLine),
        slate: read('--nv-slate', FALLBACK.brand.slate),
        slateSoft: soft('--nv-slate-soft', FALLBACK.brand.slateSoft),
        slateLine: soft('--nv-slate-line', FALLBACK.brand.slateLine),
        gold: read('--nv-gold', FALLBACK.brand.gold),
        goldStrong: read('--nv-gold-strong', FALLBACK.brand.goldStrong),
        goldSoft: soft('--nv-gold-soft', FALLBACK.brand.goldSoft),
        goldLine: soft('--nv-gold-line', FALLBACK.brand.goldLine),
      },
      role: {
        background: read('--nv-bg', role.background),
        surface1: read('--nv-surface-1', role.surface1),
        surface2: read('--nv-surface-2', role.surface2),
        surface3: read('--nv-surface-3', role.surface3),
        border: read('--nv-border', role.border),
        borderStrong: read('--nv-border-strong', role.borderStrong),
        text: read('--nv-text', role.text),
        textSecondary: read('--nv-text-2', role.textSecondary),
        textMuted: read('--nv-text-muted', role.textMuted),
      },
      status: {
        success: read('--nv-success', FALLBACK.status.success),
        successSoft: soft('--nv-success-soft', FALLBACK.status.successSoft),
        successLine: soft('--nv-success-line', FALLBACK.status.successLine),
        warning: read('--nv-warning', FALLBACK.status.warning),
        warningSoft: soft('--nv-warning-soft', FALLBACK.status.warningSoft),
        warningLine: soft('--nv-warning-line', FALLBACK.status.warningLine),
        danger: read('--nv-danger', FALLBACK.status.danger),
        dangerSoft: soft('--nv-danger-soft', FALLBACK.status.dangerSoft),
        dangerLine: soft('--nv-danger-line', FALLBACK.status.dangerLine),
        info: read('--nv-info', FALLBACK.status.info),
        infoSoft: soft('--nv-info-soft', FALLBACK.status.infoSoft),
        infoLine: soft('--nv-info-line', FALLBACK.status.infoLine),
      },
    },
    font: {
      persian: read('--nv-font-fa', FALLBACK.font.persian),
      latin: read('--nv-font-en', FALLBACK.font.latin),
      code: read('--nv-font-code', FALLBACK.font.code),
    },
    type: TYPE_RAMP,
    space: SPACE_SCALE,
    radius: {
      xs: readPx(read, '--nv-r-xs', FALLBACK.radius.xs),
      sm: readPx(read, '--nv-r-sm', FALLBACK.radius.sm),
      md: readPx(read, '--nv-r-md', FALLBACK.radius.md),
      lg: readPx(read, '--nv-r-lg', FALLBACK.radius.lg),
      xl: readPx(read, '--nv-r-xl', FALLBACK.radius.xl),
      pill: FALLBACK.radius.pill,
    },
    elevation: {
      none: FALLBACK.elevation.none,
      sm: read('--nv-shadow-sm', FALLBACK.elevation.sm),
      md: read('--nv-shadow-md', FALLBACK.elevation.md),
      lg: read('--nv-shadow-lg', FALLBACK.elevation.lg),
    },
    motion: {
      instant: read('--nv-t-instant', FALLBACK.motion.instant),
      fast: read('--nv-t-fast', FALLBACK.motion.fast),
      normal: read('--nv-t-normal', FALLBACK.motion.normal),
      medium: read('--nv-t-medium', FALLBACK.motion.medium),
      ease: read('--nv-ease', FALLBACK.motion.ease),
      easeIn: read('--nv-ease-in', FALLBACK.motion.easeIn),
      easeOut: read('--nv-ease-out', FALLBACK.motion.easeOut),
    },
  };
}

/** Motion in milliseconds, for MUI's `duration` values that are numbers. */
export function motionMs(value: string): number {
  const parsed = Number.parseFloat(value);
  return Number.isFinite(parsed) ? parsed : 180;
}
