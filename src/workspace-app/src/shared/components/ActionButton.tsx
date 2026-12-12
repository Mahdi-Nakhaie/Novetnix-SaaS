import { forwardRef } from 'react';
import Button, { type ButtonProps } from '@mui/material/Button';
import CircularProgress from '@mui/material/CircularProgress';

/**
 * The workspace's button.
 *
 * MUI already has every visual variant; what it lacks is one consistent way to
 * say what an action *means* and one guard against a second click while the
 * first is still in flight. Both live here so a screen never has to remember
 * which MUI combination stands for "destructive" or whether `disabled` is
 * enough during a request.
 */
export type ActionTone = 'primary' | 'secondary' | 'neutral' | 'quiet' | 'danger';

export interface ActionButtonProps extends Omit<ButtonProps, 'color' | 'variant'> {
  readonly tone?: ActionTone;
  /**
   * A request this button started is still running. The button keeps its width,
   * shows a spinner in place of its icon, and refuses a second click — a double
   * submit is a real hazard here because several workspace POSTs change state.
   */
  readonly pending?: boolean;
  /** What the button says while pending. Defaults to its own label. */
  readonly pendingLabel?: string;
}

const TONE_PROPS: Record<ActionTone, Pick<ButtonProps, 'color' | 'variant'>> = {
  primary: { color: 'primary', variant: 'contained' },
  secondary: { color: 'secondary', variant: 'contained' },
  neutral: { color: 'inherit', variant: 'outlined' },
  quiet: { color: 'inherit', variant: 'text' },
  danger: { color: 'error', variant: 'contained' },
};

export const ActionButton = forwardRef<HTMLButtonElement, ActionButtonProps>(function ActionButton(
  { tone = 'primary', pending = false, pendingLabel, children, disabled, startIcon, ...rest },
  ref,
) {
  return (
    <Button
      ref={ref}
      {...TONE_PROPS[tone]}
      disabled={disabled === true || pending}
      aria-busy={pending || undefined}
      loading={pending}
      // MUI pairs a spinner with the label so the button does not collapse; the
      // label below is the caller's wording for "still working".
      loadingPosition="start"
      loadingIndicator={<CircularProgress size={16} color="inherit" thickness={4} />}
      {...rest}
    >
      {pending && pendingLabel !== undefined ? pendingLabel : children}
      {/* The spinner occupies the start-icon slot while pending. */}
      {!pending && startIcon}
    </Button>
  );
});
