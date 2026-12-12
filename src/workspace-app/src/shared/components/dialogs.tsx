import { useId, type ReactNode } from 'react';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogContentText from '@mui/material/DialogContentText';
import DialogTitle from '@mui/material/DialogTitle';
import Stack from '@mui/material/Stack';
import { useTheme } from '@mui/material/styles';
import useMediaQuery from '@mui/material/useMediaQuery';
import { ActionButton } from './ActionButton';

/**
 * The two dialog shapes the workspace uses.
 *
 * A dialog whose shape is decided once — title, one paragraph, a confirm and a
 * cancel — is a confirmation, and a dialog that wraps a form is a form. Both
 * live here so that focus, Escape, the order of the buttons and the behaviour on
 * a phone are the same everywhere, instead of being re-decided per screen.
 */

interface DialogFrameProps {
  readonly open: boolean;
  readonly onClose: () => void;
  readonly title: string;
  readonly description?: ReactNode;
  readonly children?: ReactNode;
  readonly actions: ReactNode;
  /** A message the server refused with, shown above the actions. */
  readonly error?: string | null;
  readonly maxWidth?: 'xs' | 'sm' | 'md';
}

/**
 * On a phone the dialog takes the whole screen. A trapped form in a small card
 * behind an on-screen keyboard is the interaction this avoids: the keys cover
 * half the card and the actions end up under them.
 */
function DialogFrame({ open, onClose, title, description, children, actions, error, maxWidth = 'xs' }: DialogFrameProps) {
  const theme = useTheme();
  const compact = useMediaQuery(theme.breakpoints.down('sm'));
  const titleId = useId();
  const descriptionId = useId();

  return (
    <Dialog
      open={open}
      onClose={onClose}
      // Escape closes unless a request is in flight; the caller passes a no-op
      // onClose while pending for the same reason.
      aria-labelledby={titleId}
      aria-describedby={description === undefined ? undefined : descriptionId}
      fullWidth
      maxWidth={maxWidth}
      fullScreen={compact}
    >
      <DialogTitle id={titleId}>{title}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          {description !== undefined && (
            <DialogContentText id={descriptionId} component="div">
              {description}
            </DialogContentText>
          )}
          {children}
          {error !== undefined && error !== null && error !== '' && (
            <Alert severity="error" role="alert">
              {error}
            </Alert>
          )}
        </Stack>
      </DialogContent>
      <DialogActions>{actions}</DialogActions>
    </Dialog>
  );
}

export interface ConfirmDialogProps {
  readonly open: boolean;
  readonly onClose: () => void;
  readonly title: string;
  readonly message: ReactNode;
  readonly confirmLabel: string;
  readonly cancelLabel?: string;
  /** `danger` is for anything that removes or replaces the reader's work. */
  readonly tone?: 'primary' | 'danger';
  readonly pending?: boolean;
  readonly onConfirm: () => void;
  readonly error?: string | null;
}

export function ConfirmDialog({
  open,
  onClose,
  title,
  message,
  confirmLabel,
  cancelLabel = 'انصراف',
  tone = 'primary',
  pending = false,
  onConfirm,
  error,
}: ConfirmDialogProps) {
  return (
    <DialogFrame
      open={open}
      onClose={() => {
        if (!pending) onClose();
      }}
      title={title}
      description={message}
      error={error}
      actions={
        <>
          <Button variant="text" color="inherit" onClick={onClose} disabled={pending}>
            {cancelLabel}
          </Button>
          <ActionButton tone={tone} onClick={onConfirm} pending={pending} autoFocus>
            {confirmLabel}
          </ActionButton>
        </>
      }
    />
  );
}

export interface FormDialogProps {
  readonly open: boolean;
  readonly onClose: () => void;
  readonly title: string;
  readonly description?: ReactNode;
  readonly children: ReactNode;
  readonly submitLabel: string;
  readonly cancelLabel?: string;
  readonly pending?: boolean;
  readonly onSubmit: () => void;
  readonly submitDisabled?: boolean;
  readonly error?: string | null;
  readonly maxWidth?: 'xs' | 'sm' | 'md';
}

export function FormDialog({
  open,
  onClose,
  title,
  description,
  children,
  submitLabel,
  cancelLabel = 'انصراف',
  pending = false,
  onSubmit,
  submitDisabled = false,
  error,
  maxWidth = 'sm',
}: FormDialogProps) {
  const formId = useId();
  return (
    <DialogFrame
      open={open}
      onClose={() => {
        if (!pending) onClose();
      }}
      title={title}
      description={description}
      error={error}
      maxWidth={maxWidth}
      actions={
        <>
          <Button variant="text" color="inherit" onClick={onClose} disabled={pending}>
            {cancelLabel}
          </Button>
          {/* Submitting through the form element keeps Enter-to-submit working
              on every field, including the ones rendered by a caller. */}
          <ActionButton type="submit" form={formId} pending={pending} disabled={submitDisabled}>
            {submitLabel}
          </ActionButton>
        </>
      }
    >
      <form
        id={formId}
        noValidate
        onSubmit={(event) => {
          event.preventDefault();
          if (!pending && !submitDisabled) onSubmit();
        }}
      >
        <Stack spacing={2}>{children}</Stack>
      </form>
    </DialogFrame>
  );
}
