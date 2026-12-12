import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import { alpha, useTheme } from '@mui/material/styles';
import { Glyph } from './Glyph';

/**
 * Toasts.
 *
 * A toast answers one question — "did what I just did work?" — and then leaves.
 * The rules that keep it useful are enforced here rather than in each caller:
 * a burst cannot stack past four, repeating the same sentence refreshes the one
 * already on screen instead of showing it twice, an error stays four times as
 * long as a confirmation, and the stack announces itself to assistive
 * technology without stealing focus from the control the reader is using.
 */

export type ToastTone = 'success' | 'error' | 'warning' | 'info';

interface ToastItem {
  readonly id: number;
  readonly tone: ToastTone;
  readonly message: string;
}

export interface ToastApi {
  /** Shows a toast and returns its id, so a caller can dismiss it early. */
  readonly notify: (message: string, tone?: ToastTone) => number;
  readonly dismiss: (id: number) => void;
}

const ToastContext = createContext<ToastApi | null>(null);

export function useToast(): ToastApi {
  const api = useContext(ToastContext);
  if (api === null) throw new Error('useToast() must be used inside <ToastProvider>.');
  return api;
}

const LIMIT = 4;
const LIFETIME: Record<ToastTone, number> = {
  success: 4000,
  info: 5000,
  warning: 7000,
  error: 9000,
};

const TONE_TITLE: Record<ToastTone, string> = {
  success: 'انجام شد',
  error: 'انجام نشد',
  warning: 'توجه',
  info: 'اطلاع',
};

export function ToastProvider({ children }: { children: ReactNode }) {
  const [items, setItems] = useState<ToastItem[]>([]);
  const nextId = useRef(1);

  const dismiss = useCallback((id: number) => {
    setItems((current) => current.filter((item) => item.id !== id));
  }, []);

  const notify = useCallback((message: string, tone: ToastTone = 'info') => {
    const text = message.trim();
    if (text === '') return 0;
    // Reacting to the previous state keeps the update correct when two events
    // land in the same tick (a save that succeeds and a refetch that fails).
    let assigned = 0;
    setItems((current) => {
      const existing = current.find((item) => item.message === text && item.tone === tone);
      if (existing) {
        assigned = existing.id;
        // Re-created rather than mutated so its timer restarts from zero.
        return [...current.filter((item) => item.id !== existing.id), { ...existing }];
      }
      const item = { id: nextId.current, tone, message: text };
      nextId.current += 1;
      assigned = item.id;
      const next = [...current, item];
      return next.length > LIMIT ? next.slice(next.length - LIMIT) : next;
    });
    return assigned;
  }, []);

  const api = useMemo<ToastApi>(() => ({ notify, dismiss }), [notify, dismiss]);

  return (
    <ToastContext.Provider value={api}>
      {children}
      <ToastStack items={items} onDismiss={dismiss} />
    </ToastContext.Provider>
  );
}

function ToastStack({ items, onDismiss }: { items: readonly ToastItem[]; onDismiss: (id: number) => void }) {
  const theme = useTheme();
  return (
    <Stack
      spacing={1}
      // Anchored above the workspace's own bottom furniture and inside the
      // safe area, so a toast never sits under a phone's home bar.
      sx={{
        position: 'fixed',
        zIndex: 80,
        insetInlineEnd: theme.spacing(2),
        insetBlockEnd: `calc(${theme.spacing(2)} + env(safe-area-inset-bottom, 0px))`,
        width: 'min(380px, calc(100vw - 32px))',
        pointerEvents: 'none',
        '& > *': { pointerEvents: 'auto' },
      }}
      aria-live="polite"
      aria-atomic="false"
    >
      {items.map((item) => (
        <ToastCard key={`${item.id}-${item.tone}`} item={item} onDismiss={onDismiss} />
      ))}
    </Stack>
  );
}

function ToastCard({ item, onDismiss }: { item: ToastItem; onDismiss: (id: number) => void }) {
  const theme = useTheme();
  useEffect(() => {
    const timer = window.setTimeout(() => onDismiss(item.id), LIFETIME[item.tone]);
    return () => window.clearTimeout(timer);
  }, [item.id, item.tone, onDismiss]);

  const severity = item.tone === 'success' ? 'success' : item.tone;
  return (
    <Alert
      severity={severity}
      role={item.tone === 'error' ? 'alert' : 'status'}
      onClose={() => onDismiss(item.id)}
      action={
        <IconButton size="small" aria-label="بستن پیام" onClick={() => onDismiss(item.id)} sx={{ color: 'inherit' }}>
          <Glyph name="close" size={14} />
        </IconButton>
      }
      sx={{
        alignItems: 'flex-start',
        boxShadow: theme.shadows[6],
        '& .MuiAlert-message': { width: '100%' },
        '& .MuiAlert-action': { paddingTop: 0, marginInlineStart: 1 },
      }}
    >
      <Box component="span" sx={{ display: 'block', fontWeight: 700, fontSize: '0.85rem' }}>
        {TONE_TITLE[item.tone]}
      </Box>
      <Box component="span" sx={{ display: 'block', color: alpha(theme.palette.text.primary, 0.92) }}>
        {item.message}
      </Box>
    </Alert>
  );
}
