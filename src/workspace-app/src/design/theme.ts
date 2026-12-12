import { alpha, createTheme, type PaletteOptions, type Theme, type ThemeOptions } from '@mui/material/styles';
import { motionMs, readDesignTokens, type DesignTokens } from './tokens';
import type { ThemeMode } from './theme-mode';

/**
 * The Noventix workspace theme.
 *
 * One theme, built from the shared token layer (`design-system.css` via
 * `readDesignTokens`) in one of two modes. There is no second design system
 * here: every colour, radius, shadow, duration and type step comes from the
 * tokens, and the overrides below only decide *which* token a component uses.
 *
 * What the overrides are for: MUI's defaults are a general-purpose product
 * language — pill-shaped chips, 4px radii, a 10px-capped caption, material
 * shadows and `text-transform: uppercase` on buttons. None of that belongs in
 * an IDE shell, so each one is replaced at the source rather than patched at
 * every call site.
 */

declare module '@mui/material/styles' {
  interface Palette {
    /** The three surface steps above `background.paper`. */
    surface: { 1: string; 2: string; 3: string };
    /** Hairlines: `main` for ordinary dividers, `strong` for controls. */
    border: { main: string; strong: string };
    /** Soft fills for status panels, matching the shared `--nv-*-soft` tokens. */
    statusSoft: { success: string; warning: string; danger: string; info: string };
  }
  interface PaletteOptions {
    surface?: { 1?: string; 2?: string; 3?: string };
    border?: { main?: string; strong?: string };
    statusSoft?: { success?: string; warning?: string; danger?: string; info?: string };
  }
  interface TypographyVariants {
    display: React.CSSProperties;
    code: React.CSSProperties;
  }
  interface TypographyVariantsOptions {
    display?: React.CSSProperties;
    code?: React.CSSProperties;
  }
}

declare module '@mui/material/Typography' {
  interface TypographyPropsVariantOverrides {
    display: true;
    code: true;
  }
}

/**
 * A pointer below this width is a thumb, not a mouse, and a control needs 44px
 * to be reachable without aiming.
 */
const TOUCH = '@media (pointer: coarse)';

/** MUI's variant type is an open property bag, so the converted step is one too. */
type TypographyStyle = Record<string, string | number>;

function toTypography(step: DesignTokens['type']['body']): TypographyStyle {
  const style: TypographyStyle = {
    fontSize: step.size,
    fontWeight: step.weight,
    lineHeight: step.lineHeight,
  };
  if (step.letterSpacing !== undefined) style.letterSpacing = step.letterSpacing;
  return style;
}

function buildShadows(tokens: DesignTokens): string[] {
  // MUI indexes shadows 0-24. Only four depths exist in Noventix, so the scale
  // is a plateau, not a gradient: a component asking for depth 7 gets the same
  // mid shadow as one asking for 3.
  const shadows = Array.from({ length: 25 }, () => tokens.elevation.sm);
  shadows[0] = 'none';
  for (let i = 1; i <= 4; i += 1) shadows[i] = tokens.elevation.sm;
  for (let i = 5; i <= 12; i += 1) shadows[i] = tokens.elevation.md;
  for (let i = 13; i <= 24; i += 1) shadows[i] = tokens.elevation.lg;
  return shadows;
}

function focusRing(color: string, offset = 2): React.CSSProperties {
  return {
    outline: `2px solid ${color}`,
    outlineOffset: `${offset}px`,
  };
}

export function createWorkspaceTheme(mode: ThemeMode = 'light'): Theme {
  const tokens = readDesignTokens(mode);
  const { color, font, type, radius, space } = tokens;
  const isDark = mode === 'dark';

  // Text on the inverse surface (tooltips, the snackbar) has to flip with the
  // mode: a dark pill on a dark page disappears.
  const inverseBg = isDark ? color.role.surface3 : '#28123E';
  const inverseText = isDark ? color.role.text : '#FFFFFF';

  // In a dark interface the brand purple is too dark to read against a near-black
  // surface (about 1.3:1), so the primary role is the lighter shade the shared
  // dark theme already defines for `--nv-primary`, with dark text on it. The same
  // reasoning lifts the four status hues: they are used as text and as icon
  // colour, and the light-mode values would fail contrast on a dark surface.
  const primaryMain = isDark ? color.brand.purpleHover : color.brand.purple;
  const primaryContrast = isDark ? '#14061F' : '#FFFFFF';
  const statusMain = {
    success: isDark ? '#4CC38A' : color.status.success,
    warning: isDark ? '#E3B341' : color.status.warning,
    danger: isDark ? '#F0837A' : color.status.danger,
    info: isDark ? '#79B8FF' : color.status.info,
  };
  const onStatus = isDark ? color.role.background : '#FFFFFF';

  const palette: PaletteOptions = {
    mode,
    primary: {
      main: primaryMain,
      dark: color.brand.purpleStrong,
      light: isDark ? '#B67AE8' : color.brand.purpleHover,
      contrastText: primaryContrast,
    },
    secondary: {
      main: isDark ? '#9AA9B8' : color.brand.slate,
      dark: isDark ? '#7C8896' : '#56616D',
      light: color.brand.slateSoft,
      contrastText: isDark ? color.role.background : '#FFFFFF',
    },
    success: { main: statusMain.success, light: color.status.successSoft, dark: color.status.successLine, contrastText: onStatus },
    warning: { main: statusMain.warning, light: color.status.warningSoft, dark: color.status.warningLine, contrastText: onStatus },
    error: { main: statusMain.danger, light: color.status.dangerSoft, dark: color.status.dangerLine, contrastText: onStatus },
    info: { main: statusMain.info, light: color.status.infoSoft, dark: color.status.infoLine, contrastText: onStatus },
    background: { default: color.role.background, paper: color.role.surface1 },
    text: {
      primary: color.role.text,
      secondary: color.role.textSecondary,
      disabled: color.role.textMuted,
    },
    divider: color.role.border,
    surface: { 1: color.role.surface1, 2: color.role.surface2, 3: color.role.surface3 },
    border: { main: color.role.border, strong: color.role.borderStrong },
    statusSoft: {
      success: color.status.successSoft,
      warning: color.status.warningSoft,
      danger: color.status.dangerSoft,
      info: color.status.infoSoft,
    },
    action: {
      active: color.role.textSecondary,
      hover: alpha(primaryMain, isDark ? 0.14 : 0.06),
      selected: alpha(primaryMain, isDark ? 0.22 : 0.1),
      disabled: color.role.textMuted,
      disabledBackground: alpha(color.role.textMuted, isDark ? 0.18 : 0.12),
      focus: alpha(primaryMain, 0.16),
    },
    grey: {
      50: color.role.surface2,
      100: color.role.surface3,
      200: color.role.border,
      300: color.role.borderStrong,
      400: color.role.textMuted,
      500: color.role.textSecondary,
      600: color.role.textSecondary,
      700: color.role.text,
      800: color.role.text,
      900: color.role.text,
    },
  };

  const options: ThemeOptions = {
    direction: 'rtl',
    // `p: 4` is 16px — the same value as `--nv-s4`.
    spacing: space.s1,
    shape: { borderRadius: radius.md },
    palette,
    breakpoints: {
      // The widths the legacy workspace already switches at, so a component's
      // responsive behaviour and the shell's agree.
      values: { xs: 0, sm: 480, md: 760, lg: 900, xl: 1180 },
    },
    shadows: buildShadows(tokens) as ThemeOptions['shadows'],
    transitions: {
      easing: {
        easeInOut: tokens.motion.ease,
        easeOut: tokens.motion.easeOut,
        easeIn: tokens.motion.easeIn,
        sharp: tokens.motion.ease,
      },
      duration: {
        shortest: motionMs(tokens.motion.instant),
        shorter: motionMs(tokens.motion.fast),
        short: motionMs(tokens.motion.normal),
        standard: motionMs(tokens.motion.medium),
        complex: motionMs(tokens.motion.medium),
        enteringScreen: motionMs(tokens.motion.medium),
        leavingScreen: motionMs(tokens.motion.fast),
      },
    },
    typography: {
      fontFamily: font.persian,
      htmlFontSize: 16,
      display: toTypography(type.display),
      h1: toTypography(type.h1),
      h2: toTypography(type.h2),
      h3: toTypography(type.h3),
      h4: toTypography(type.h4),
      h5: toTypography(type.h5),
      h6: toTypography(type.h6),
      // subtitle1/2 are the body-large and label steps; body1/body2 are the two
      // reading sizes. Naming follows MUI so `variant="body1"` keeps working,
      // while the size comes from the workspace ramp, not MUI's.
      subtitle1: { ...toTypography(type.bodyLarge), fontWeight: 500 },
      subtitle2: { ...toTypography(type.label), fontWeight: 600 },
      body1: toTypography(type.body),
      body2: toTypography(type.bodySmall),
      caption: toTypography(type.caption),
      overline: { ...toTypography(type.label), fontWeight: 700, letterSpacing: '0.08em', textTransform: 'uppercase' },
      button: toTypography(type.button),
      code: {
        ...toTypography(type.code),
        fontFamily: font.code,
        direction: 'ltr',
        textAlign: 'left',
        unicodeBidi: 'isolate',
      },
    },
    components: {
      // --- baseline -------------------------------------------------------
      MuiScopedCssBaseline: {
        styleOverrides: {
          root: {
            boxSizing: 'border-box',
            '& *, & *::before, & *::after': { boxSizing: 'inherit' },
            fontFamily: font.persian,
            // Persian copy is set tight by default; the reading line height
            // comes from the ramp.
            lineHeight: type.body.lineHeight,
          },
        },
      },
      MuiCssBaseline: {
        styleOverrides: {
          // Only reached if a page ever uses the global baseline; the app uses
          // the scoped one so the panel shell is never reset.
          ':root': { colorScheme: mode },
        },
      },
      // --- surfaces -------------------------------------------------------
      MuiPaper: {
        defaultProps: { elevation: 0 },
        styleOverrides: {
          root: { backgroundImage: 'none' },
          outlined: { borderColor: color.role.border },
        },
      },
      MuiCard: {
        defaultProps: { variant: 'outlined' },
        styleOverrides: {
          root: {
            borderRadius: radius.md,
            borderColor: color.role.border,
            boxShadow: 'none',
          },
        },
      },
      MuiCardContent: {
        styleOverrides: { root: { padding: space.s4, '&:last-child': { paddingBottom: space.s4 } } },
      },
      MuiCardHeader: {
        styleOverrides: {
          root: { padding: space.s4, paddingBottom: space.s2 },
          title: { fontSize: type.h5.size, fontWeight: 700, lineHeight: type.h5.lineHeight },
          subheader: { fontSize: type.bodySmall.size, color: color.role.textSecondary },
        },
      },
      MuiDivider: { styleOverrides: { root: { borderColor: color.role.border } } },
      // --- actions --------------------------------------------------------
      MuiButton: {
        defaultProps: { disableElevation: true, variant: 'contained' },
        styleOverrides: {
          root: {
            minHeight: 40,
            paddingInline: space.s5,
            borderRadius: radius.sm,
            fontWeight: 700,
            letterSpacing: 0,
            textTransform: 'none',
            boxShadow: 'none',
            transition: `background-color ${tokens.motion.fast} ${tokens.motion.ease}, border-color ${tokens.motion.fast} ${tokens.motion.ease}, color ${tokens.motion.fast} ${tokens.motion.ease}`,
            '&:focus-visible': focusRing(color.brand.purple),
            '&.Mui-disabled': { opacity: 1 },
            [TOUCH]: { minHeight: 44 },
          },
          sizeSmall: { minHeight: 34, paddingInline: space.s3, fontSize: type.label.size },
          sizeLarge: { minHeight: 46, paddingInline: space.s6, fontSize: type.body.size },
          contained: {
            boxShadow: 'none',
            '&:hover': { boxShadow: 'none' },
            '&:active': { boxShadow: 'none' },
          },
          outlined: {
            borderColor: color.role.borderStrong,
            color: color.role.text,
            '&:hover': { borderColor: color.brand.purple, backgroundColor: alpha(color.brand.purple, isDark ? 0.12 : 0.04) },
          },
          text: {
            color: isDark ? color.brand.purpleHover : color.brand.purple,
            '&:hover': { backgroundColor: alpha(color.brand.purple, isDark ? 0.12 : 0.06) },
          },
        },
        variants: [
          {
            props: { color: 'primary', variant: 'contained' },
            style: { '&:hover': { backgroundColor: isDark ? '#B67AE8' : color.brand.purpleHover } },
          },
          {
            props: { color: 'error', variant: 'contained' },
            style: { '&:hover': { backgroundColor: isDark ? '#F59A93' : '#9A1D14' } },
          },
        ],
      },
      MuiIconButton: {
        styleOverrides: {
          root: {
            width: 40,
            height: 40,
            borderRadius: radius.sm,
            color: color.role.textSecondary,
            '&:hover': { backgroundColor: alpha(color.brand.purple, isDark ? 0.14 : 0.06) },
            '&:focus-visible': focusRing(color.brand.purple),
            [TOUCH]: { width: 44, height: 44 },
          },
          sizeSmall: { width: 32, height: 32, '& .MuiSvgIcon-root': { fontSize: 18 } },
          sizeLarge: { width: 48, height: 48 },
        },
      },
      MuiButtonBase: {
        defaultProps: { disableRipple: true },
        styleOverrides: {
          root: { '&:focus-visible': focusRing(color.brand.purple) },
        },
      },
      // --- inputs ---------------------------------------------------------
      MuiInputLabel: {
        styleOverrides: {
          root: {
            fontSize: type.bodySmall.size,
            fontWeight: 600,
            color: color.role.textSecondary,
            '&.Mui-focused': { color: color.brand.purple },
          },
        },
      },
      MuiOutlinedInput: {
        styleOverrides: {
          root: {
            minHeight: 44,
            borderRadius: radius.sm,
            backgroundColor: color.role.surface1,
            fontFamily: font.persian,
            fontSize: type.body.size,
            '& .MuiOutlinedInput-notchedOutline': { borderColor: color.role.borderStrong },
            '&:hover .MuiOutlinedInput-notchedOutline': { borderColor: color.role.textMuted },
            '&.Mui-focused .MuiOutlinedInput-notchedOutline': {
              borderColor: color.brand.purple,
              borderWidth: 2,
            },
            '&.Mui-error .MuiOutlinedInput-notchedOutline': { borderColor: color.status.danger },
            '&.Mui-disabled': {
              backgroundColor: alpha(color.role.textMuted, isDark ? 0.12 : 0.06),
              '& .MuiOutlinedInput-notchedOutline': { borderColor: color.role.border },
            },
          },
          input: {
            paddingBlock: space.s2,
            '&::placeholder': { color: color.role.textMuted, opacity: 1 },
          },
          sizeSmall: { minHeight: 38, fontSize: type.bodySmall.size },
        },
      },
      MuiTextField: { defaultProps: { variant: 'outlined', size: 'medium' } },
      MuiFormHelperText: {
        styleOverrides: {
          root: {
            marginInline: 0,
            marginTop: space.s1,
            fontSize: type.caption.size,
            lineHeight: type.caption.lineHeight,
            color: color.role.textSecondary,
          },
        },
      },
      MuiFormLabel: {
        styleOverrides: { asterisk: { color: color.status.danger } },
      },
      MuiSelect: {
        styleOverrides: { select: { minHeight: '1.25em', display: 'flex', alignItems: 'center' } },
      },
      MuiAutocomplete: {
        styleOverrides: {
          paper: {
            borderRadius: radius.md,
            border: `1px solid ${color.role.border}`,
            boxShadow: tokens.elevation.md,
            marginTop: space.s1,
          },
          option: { fontSize: type.bodySmall.size, minHeight: 40 },
          noOptions: { fontSize: type.bodySmall.size },
        },
      },
      // --- navigation -----------------------------------------------------
      MuiTabs: {
        styleOverrides: {
          root: { minHeight: 44 },
          indicator: { height: 2, borderRadius: 2, backgroundColor: color.brand.purple },
        },
      },
      MuiTab: {
        styleOverrides: {
          root: {
            minHeight: 44,
            minWidth: 0,
            paddingInline: space.s3,
            fontSize: type.bodySmall.size,
            fontWeight: 600,
            textTransform: 'none',
            color: color.role.textSecondary,
            '&.Mui-selected': { color: isDark ? color.brand.purpleHover : color.brand.purple, fontWeight: 700 },
          },
        },
      },
      MuiBreadcrumbs: {
        styleOverrides: {
          root: { fontSize: type.caption.size, color: color.role.textSecondary },
          separator: { marginInline: space.s1, color: color.role.textMuted },
          li: { '& a': { color: color.role.textSecondary } },
        },
      },
      MuiMenu: {
        styleOverrides: {
          paper: {
            borderRadius: radius.md,
            border: `1px solid ${color.role.border}`,
            boxShadow: tokens.elevation.md,
            minWidth: 192,
            paddingBlock: space.s1,
          },
          list: { padding: 0 },
        },
      },
      MuiMenuItem: {
        styleOverrides: {
          root: {
            minHeight: 40,
            fontSize: type.bodySmall.size,
            gap: space.s2,
            paddingInline: space.s3,
            borderRadius: radius.xs,
            marginInline: space.s1,
            '&:hover': { backgroundColor: alpha(color.brand.purple, isDark ? 0.14 : 0.06) },
            '&.Mui-selected': {
              backgroundColor: alpha(color.brand.purple, isDark ? 0.22 : 0.1),
              fontWeight: 700,
              '&:hover': { backgroundColor: alpha(color.brand.purple, isDark ? 0.28 : 0.14) },
            },
          },
        },
      },
      MuiTooltip: {
        defaultProps: { arrow: false, enterDelay: 350, leaveDelay: 60 },
        styleOverrides: {
          tooltip: {
            backgroundColor: inverseBg,
            color: inverseText,
            fontSize: type.caption.size,
            lineHeight: 1.7,
            paddingBlock: space.s1,
            paddingInline: space.s2,
            borderRadius: radius.sm,
            maxWidth: 320,
            fontWeight: 500,
          },
        },
      },
      MuiPagination: {
        styleOverrides: {
          root: { '& .MuiPaginationItem-root': { borderRadius: radius.xs, fontSize: type.bodySmall.size } },
        },
      },
      MuiPaginationItem: {
        styleOverrides: {
          root: {
            minWidth: 32,
            height: 32,
            '&.Mui-selected': {
              backgroundColor: alpha(color.brand.purple, isDark ? 0.26 : 0.1),
              color: isDark ? color.brand.purpleHover : color.brand.purple,
              fontWeight: 700,
            },
          },
        },
      },
      // --- overlays -------------------------------------------------------
      MuiDialog: {
        styleOverrides: {
          paper: {
            borderRadius: radius.lg,
            border: `1px solid ${color.role.border}`,
            boxShadow: tokens.elevation.lg,
            backgroundImage: 'none',
            width: '100%',
            margin: space.s4,
          },
        },
      },
      MuiDialogTitle: {
        styleOverrides: {
          root: {
            fontSize: type.h4.size,
            fontWeight: 700,
            lineHeight: type.h4.lineHeight,
            padding: `${space.s5}px ${space.s6}px ${space.s2}px`,
          },
        },
      },
      MuiDialogContent: {
        styleOverrides: {
          root: { padding: `${space.s2}px ${space.s6}px`, fontSize: type.bodySmall.size, lineHeight: 1.9 },
        },
      },
      MuiDialogActions: {
        styleOverrides: {
          root: {
            padding: `${space.s4}px ${space.s6}px ${space.s5}px`,
            gap: space.s2,
            // The primary action sits at the reading end of the row, which in an
            // RTL layout is the left edge.
            '& > :not(style) ~ :not(style)': { marginInlineStart: 0 },
          },
        },
      },
      MuiBackdrop: {
        styleOverrides: {
          root: { backgroundColor: isDark ? 'rgba(3,2,6,0.72)' : 'rgba(26,12,38,0.42)' },
        },
      },
      MuiDrawer: {
        styleOverrides: {
          paper: {
            backgroundColor: color.role.surface1,
            backgroundImage: 'none',
            borderInlineStart: `1px solid ${color.role.border}`,
          },
        },
      },
      MuiPopover: {
        styleOverrides: {
          paper: {
            borderRadius: radius.md,
            border: `1px solid ${color.role.border}`,
            boxShadow: tokens.elevation.md,
          },
        },
      },
      // --- feedback -------------------------------------------------------
      // The four soft surfaces are chosen by severity, which is a prop, so they
      // are declared as prop-matched variants rather than class overrides.
      MuiAlert: {
        defaultProps: { variant: 'standard' },
        styleOverrides: {
          root: {
            borderRadius: radius.sm,
            fontSize: type.bodySmall.size,
            lineHeight: 1.85,
            paddingBlock: space.s2,
            paddingInline: space.s3,
            border: '1px solid transparent',
            alignItems: 'flex-start',
            color: color.role.text,
          },
          icon: { fontSize: 20, marginInlineEnd: space.s2, paddingTop: 2 },
        },
        variants: [
          { props: { severity: 'success' }, style: { backgroundColor: color.status.successSoft, borderColor: color.status.successLine } },
          { props: { severity: 'warning' }, style: { backgroundColor: color.status.warningSoft, borderColor: color.status.warningLine } },
          { props: { severity: 'error' }, style: { backgroundColor: color.status.dangerSoft, borderColor: color.status.dangerLine } },
          { props: { severity: 'info' }, style: { backgroundColor: color.status.infoSoft, borderColor: color.status.infoLine } },
        ],
      },
      MuiSnackbarContent: {
        styleOverrides: {
          root: {
            backgroundColor: inverseBg,
            color: inverseText,
            borderRadius: radius.sm,
            fontSize: type.bodySmall.size,
            boxShadow: tokens.elevation.md,
          },
        },
      },
      MuiLinearProgress: {
        styleOverrides: {
          root: {
            height: 4,
            borderRadius: radius.pill,
            backgroundColor: alpha(color.brand.purple, isDark ? 0.22 : 0.12),
          },
          bar: { borderRadius: radius.pill },
        },
      },
      MuiCircularProgress: { defaultProps: { thickness: 4 } },
      MuiSkeleton: {
        defaultProps: { animation: 'wave' },
        styleOverrides: {
          root: { borderRadius: radius.xs, backgroundColor: alpha(color.role.textMuted, isDark ? 0.2 : 0.12) },
          text: { borderRadius: radius.xs },
        },
      },
      // --- data display ---------------------------------------------------
      MuiChip: {
        styleOverrides: {
          root: {
            height: 28,
            borderRadius: radius.sm,
            fontSize: type.caption.size,
            fontWeight: 600,
            '& .MuiChip-icon': { fontSize: 16, marginInlineStart: space.s2 },
          },
          sizeSmall: { height: 24, fontSize: '0.78rem' },
          outlined: { borderColor: color.role.borderStrong },
          label: { paddingInline: space.s2 },
        },
      },
      MuiBadge: {
        styleOverrides: {
          badge: { fontSize: '0.72rem', fontWeight: 700, minWidth: 18, height: 18, paddingInline: 4 },
        },
      },
      MuiAvatar: {
        styleOverrides: {
          root: {
            width: 36,
            height: 36,
            borderRadius: radius.sm,
            backgroundColor: color.brand.purpleSoft,
            color: isDark ? color.role.text : color.brand.purpleStrong,
            fontSize: type.label.size,
            fontWeight: 700,
          },
        },
      },
      MuiListItemButton: {
        styleOverrides: {
          root: {
            borderRadius: radius.sm,
            minHeight: 40,
            '&.Mui-selected': { backgroundColor: alpha(color.brand.purple, isDark ? 0.22 : 0.1) },
          },
        },
      },
      MuiListItemText: {
        styleOverrides: {
          primary: { fontSize: type.bodySmall.size, fontWeight: 600 },
          secondary: { fontSize: type.caption.size, color: color.role.textSecondary },
        },
      },
      MuiLink: {
        defaultProps: { underline: 'hover' },
        styleOverrides: {
          root: {
            color: isDark ? color.brand.purpleHover : color.brand.purple,
            fontWeight: 600,
            '&:focus-visible': focusRing(color.brand.purple),
          },
        },
      },
      MuiTypography: {
        defaultProps: { variantMapping: { code: 'span' } },
      },
    },
  };

  return createTheme(options);
}
