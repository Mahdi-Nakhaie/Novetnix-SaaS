import type { ReactNode } from 'react';
import Box from '@mui/material/Box';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { alpha, useTheme, type Theme } from '@mui/material/styles';
import { describeError } from '../describe-error';
import { ActionButton } from './ActionButton';
import { Glyph, type GlyphName } from './Glyph';

/**
 * The five states every panel can be in, in one place.
 *
 * Loading, empty, failed, locked and disabled are not edge cases in a workspace
 * — a file tree starts empty, a run can fail, half the editor is plan-gated —
 * so they get one visual language instead of five improvisations. Each state
 * says what happened and, where it exists, what the reader can do next; none of
 * them prints a status code, a stack or an internal name.
 */

type StateTone = 'neutral' | 'error' | 'info' | 'locked';

const TONE_COLOR: Record<StateTone, (palette: Theme['palette']) => string> = {
  neutral: (palette) => palette.text.secondary,
  error: (palette) => palette.error.main,
  info: (palette) => palette.info.main,
  locked: (palette) => palette.secondary.main,
};

export interface StatePanelProps {
  readonly tone?: StateTone;
  readonly icon: GlyphName;
  readonly title: string;
  readonly description?: ReactNode;
  readonly action?: ReactNode;
  /** A tighter layout for a state that sits inside a panel rather than owning one. */
  readonly compact?: boolean;
}

export function StatePanel({ tone = 'neutral', icon, title, description, action, compact = false }: StatePanelProps) {
  const theme = useTheme();
  const tint = TONE_COLOR[tone](theme.palette);
  return (
    <Stack
      spacing={compact ? 0.75 : 1.25}
      sx={{
        alignItems: 'center',
        textAlign: 'center',
        paddingBlock: compact ? 3 : 5,
        paddingInline: 3,
        color: 'text.primary',
      }}
    >
      <Box
        aria-hidden="true"
        sx={{
          display: 'grid',
          placeItems: 'center',
          width: compact ? 36 : 44,
          height: compact ? 36 : 44,
          borderRadius: '50%',
          color: tint,
          backgroundColor: alpha(tint, theme.palette.mode === 'dark' ? 0.18 : 0.1),
        }}
      >
        <Glyph name={icon} size={compact ? 18 : 22} />
      </Box>
      <Typography variant="h6" component="h3" sx={{ fontWeight: 700 }}>
        {title}
      </Typography>
      {description !== undefined && (
        <Typography variant="body2" color="text.secondary" sx={{ maxWidth: '52ch' }}>
          {description}
        </Typography>
      )}
      {action !== undefined && <Box sx={{ marginBlockStart: 0.5 }}>{action}</Box>}
    </Stack>
  );
}

export interface EmptyStateProps {
  readonly title: string;
  readonly description?: ReactNode;
  readonly action?: ReactNode;
  readonly icon?: GlyphName;
  readonly compact?: boolean;
}

export function EmptyState({ title, description, action, icon = 'inbox', compact = false }: EmptyStateProps) {
  return <StatePanel icon={icon} title={title} description={description} action={action} compact={compact} />;
}

export interface ErrorStateProps {
  /** The thrown value — usually an `ApiError`. Its server message is preserved. */
  readonly error: unknown;
  readonly title?: string;
  readonly onRetry?: () => void;
  readonly retryLabel?: string;
  readonly compact?: boolean;
}

export function ErrorState({ error, title = 'این بخش بارگذاری نشد', onRetry, retryLabel = 'تلاش دوباره', compact = false }: ErrorStateProps) {
  return (
    <StatePanel
      tone="error"
      icon="alert"
      title={title}
      description={describeError(error)}
      compact={compact}
      action={onRetry === undefined ? undefined : <ActionButton tone="neutral" size="small" onClick={onRetry}>{retryLabel}</ActionButton>}
    />
  );
}

export interface LoadingStateProps {
  /** What is being loaded; announced to assistive technology, not painted. */
  readonly label?: string;
  readonly rows?: number;
  readonly compact?: boolean;
}

/**
 * A skeleton rather than a spinner when the shape of the answer is known: the
 * page keeps its layout, and the content does not jump when it arrives.
 */
export function LoadingState({ label = 'در حال بارگذاری…', rows = 3, compact = false }: LoadingStateProps) {
  return (
    <Box role="status" aria-live="polite" aria-busy="true" sx={{ paddingBlock: compact ? 2 : 3, paddingInline: 1 }}>
      <Box component="span" sx={{ position: 'absolute', width: 1, height: 1, overflow: 'hidden', clip: 'rect(0 0 0 0)' }}>
        {label}
      </Box>
      <Stack spacing={1.25} aria-hidden="true">
        <Skeleton variant="text" width="42%" height={22} />
        {Array.from({ length: rows }, (_, index) => (
          <Skeleton key={index} variant="rounded" height={compact ? 28 : 44} />
        ))}
      </Stack>
    </Box>
  );
}

export interface LockedNoticeProps {
  readonly title: string;
  readonly description?: ReactNode;
  readonly reason?: string;
  /** Where the reader can change plans. Every gated surface links to the same page. */
  readonly upgradeHref?: string;
  readonly compact?: boolean;
}

/**
 * A capability the account's plan does not include.
 *
 * This is deliberately not an error: nothing failed, and the reader has not done
 * anything wrong. It says which capability, why, and where to change it — the
 * same message the server would answer with, so the interface never promises
 * something the backend would refuse.
 */
export function LockedNotice({
  title,
  description,
  reason = 'این بخش در پلن فعلی حساب شما فعال نیست.',
  upgradeHref = '/courses#plans',
  compact = false,
}: LockedNoticeProps) {
  return (
    <StatePanel
      tone="locked"
      icon="lock"
      title={title}
      description={description ?? reason}
      compact={compact}
      action={
        <ActionButton tone="primary" size="small" href={upgradeHref}>
          دیدن پلن‌ها و ارتقا
        </ActionButton>
      }
    />
  );
}

/**
 * The one-line version of "why is this control off", for a disabled button whose
 * surrounding panel is otherwise usable.
 */
export function DisabledHint({ children }: { children: ReactNode }) {
  return (
    <Typography component="p" variant="caption" color="text.secondary" sx={{ margin: 0 }}>
      {children}
    </Typography>
  );
}
