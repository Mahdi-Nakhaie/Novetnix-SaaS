import type { ReactNode } from 'react';
import Box from '@mui/material/Box';
import Chip from '@mui/material/Chip';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { alpha, useTheme } from '@mui/material/styles';
import { Glyph } from './Glyph';

/**
 * The pieces of chrome every workspace panel shares.
 *
 * A panel header, a section heading, a row of actions and a status dot appear in
 * the explorer, the dock, the settings dialog and the library. These components
 * hold no feature logic — they do not know what an editor is — they only make
 * those four things look and behave the same wherever they are used.
 */

export interface PanelHeaderProps {
  readonly title: string;
  readonly description?: ReactNode;
  /** Controls at the reading end of the row, before the actions. */
  readonly meta?: ReactNode;
  readonly actions?: ReactNode;
  /** Renders as an h2 inside a dock, h1 on a page. */
  readonly headingLevel?: 'h1' | 'h2';
  readonly divider?: boolean;
}

export function PanelHeader({ title, description, meta, actions, headingLevel = 'h2', divider = true }: PanelHeaderProps) {
  const theme = useTheme();
  return (
    <Box
      component="header"
      sx={{
        display: 'flex',
        alignItems: 'flex-start',
        gap: 1.5,
        flexWrap: 'wrap',
        paddingBlockEnd: divider ? 1.25 : 0,
        borderBlockEnd: divider ? `1px solid ${theme.palette.divider}` : 'none',
        marginBlockEnd: 1.25,
      }}
    >
      <Stack spacing={0.25} sx={{ flex: '1 1 260px', minWidth: 0 }}>
        <Typography variant="h5" component={headingLevel} sx={{ fontWeight: 700, margin: 0 }}>
          {title}
        </Typography>
        {description !== undefined && (
          <Typography variant="body2" color="text.secondary">
            {description}
          </Typography>
        )}
      </Stack>
      {meta !== undefined && <Box sx={{ display: 'flex', alignItems: 'center', gap: 0.75 }}>{meta}</Box>}
      {actions !== undefined && (
        <Box sx={{ display: 'flex', alignItems: 'center', gap: 0.75, flexWrap: 'wrap' }}>{actions}</Box>
      )}
    </Box>
  );
}

export interface SectionHeaderProps {
  /** A short label above the title: the panel's own category. */
  readonly eyebrow?: string;
  readonly title: string;
  readonly description?: ReactNode;
  readonly action?: ReactNode;
}

export function SectionHeader({ eyebrow, title, description, action }: SectionHeaderProps) {
  return (
    <Box
      component="header"
      sx={{ display: 'flex', alignItems: 'flex-end', gap: 1.5, flexWrap: 'wrap', marginBlockEnd: 1.5 }}
    >
      <Stack spacing={0.25} sx={{ flex: '1 1 240px', minWidth: 0 }}>
        {eyebrow !== undefined && (
          <Typography
            variant="overline"
            component="span"
            sx={{ color: 'text.secondary', fontSize: '0.75rem', lineHeight: 1.6 }}
          >
            {eyebrow}
          </Typography>
        )}
        <Typography variant="h4" component="h3" sx={{ fontWeight: 700, margin: 0 }}>
          {title}
        </Typography>
        {description !== undefined && (
          <Typography variant="body2" color="text.secondary">
            {description}
          </Typography>
        )}
      </Stack>
      {action !== undefined && <Box sx={{ display: 'flex', gap: 0.75, flexWrap: 'wrap' }}>{action}</Box>}
    </Box>
  );
}

export interface ActionToolbarProps {
  readonly children: ReactNode;
  readonly label: string;
  /** `start` keeps the actions together; `between` pushes the last group away. */
  readonly align?: 'start' | 'between';
}

/**
 * A row of controls above a panel's content.
 *
 * It scrolls sideways instead of wrapping: a toolbar that grows to three rows
 * pushes the content it acts on off a phone screen.
 */
export function ActionToolbar({ children, label, align = 'start' }: ActionToolbarProps) {
  return (
    <Box
      role="toolbar"
      aria-label={label}
      sx={{
        display: 'flex',
        alignItems: 'center',
        gap: 0.75,
        flexWrap: { xs: 'nowrap', md: 'wrap' },
        overflowX: { xs: 'auto', md: 'visible' },
        justifyContent: align === 'between' ? 'space-between' : 'flex-start',
        marginBlockEnd: 1.25,
        '&::-webkit-scrollbar': { display: 'none' },
        scrollbarWidth: 'none',
      }}
    >
      {children}
    </Box>
  );
}

export type StatusTone = 'idle' | 'busy' | 'ok' | 'warn' | 'error';

export interface StatusIndicatorProps {
  readonly tone: StatusTone;
  readonly label: string;
  /** What the state means in one clause; shown as a tooltip and to screen readers. */
  readonly detail?: string;
  readonly live?: boolean;
}

/**
 * A state as a dot and a word.
 *
 * The dot is never the only signal and the colour is never the only encoding: the
 * label is always written out, which is what makes the state readable to someone
 * who cannot tell purple from amber.
 */
export function StatusIndicator({ tone, label, detail, live = false }: StatusIndicatorProps) {
  const theme = useTheme();
  const color = {
    idle: theme.palette.text.secondary,
    busy: theme.palette.info.main,
    ok: theme.palette.success.main,
    warn: theme.palette.warning.main,
    error: theme.palette.error.main,
  }[tone];

  return (
    <Box
      component="span"
      title={detail}
      role={live ? 'status' : undefined}
      aria-live={live ? 'polite' : undefined}
      sx={{
        display: 'inline-flex',
        alignItems: 'center',
        gap: 0.625,
        paddingInline: 1,
        minHeight: 26,
        borderRadius: 1,
        backgroundColor: alpha(color, theme.palette.mode === 'dark' ? 0.18 : 0.08),
        color: 'text.primary',
        fontSize: '0.8125rem',
        lineHeight: 1.6,
        fontWeight: 600,
        whiteSpace: 'nowrap',
      }}
    >
      <Box
        component="span"
        aria-hidden="true"
        sx={{
          width: 7,
          height: 7,
          borderRadius: '50%',
          backgroundColor: color,
          flex: 'none',
          ...(tone === 'busy' ? { animation: 'nv-pulse 1.4s ease-in-out infinite' } : {}),
          '@keyframes nv-pulse': { '0%,100%': { opacity: 1 }, '50%': { opacity: 0.35 } },
          '@media (prefers-reduced-motion: reduce)': { animation: 'none' },
        }}
      />
      {label}
    </Box>
  );
}

export interface MetaChipProps {
  readonly label: string;
  readonly tone?: 'neutral' | 'primary' | 'success' | 'warning' | 'error';
  readonly icon?: boolean;
}

/** A compact fact beside a title: the plan, a count, a restriction. */
export function MetaChip({ label, tone = 'neutral', icon = false }: MetaChipProps) {
  return (
    <Chip
      size="small"
      label={label}
      variant="outlined"
      color={tone === 'neutral' ? 'default' : tone}
      icon={icon ? <Glyph name="info" size={14} /> : undefined}
    />
  );
}
