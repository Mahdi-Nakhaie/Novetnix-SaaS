import { createContext, useContext, useMemo, useState, type ReactNode } from 'react';
import { CacheProvider } from '@emotion/react';
import ScopedCssBaseline from '@mui/material/ScopedCssBaseline';
import { ThemeProvider } from '@mui/material/styles';
import { QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import { ApiClientProvider } from '../api/context';
import type { ApiClient } from '../api/client';
import { createWorkspaceEmotionCache } from '../design/rtl';
import { createWorkspaceTheme } from '../design/theme';
import type { ThemeMode } from '../design/theme-mode';

interface ThemeModeControl {
  readonly mode: ThemeMode;
  readonly setMode: (mode: ThemeMode) => void;
}

const ThemeModeContext = createContext<ThemeModeControl | null>(null);

/**
 * Reads and changes the workspace's colour mode.
 *
 * The mode lives here, above the theme, because the theme is derived from it.
 * It is deliberately not persisted to storage: the product decides which mode a
 * surface opens in, and a remembered override would let one page keep a stale
 * preference across a redesign.
 */
export function useThemeMode(): ThemeModeControl {
  const control = useContext(ThemeModeContext);
  if (control === null) throw new Error('useThemeMode() must be used inside <AppProviders>.');
  return control;
}

export interface AppProvidersProps {
  /** The request's CSP nonce. Every style Emotion injects is stamped with it. */
  readonly nonce: string;
  readonly client: ApiClient;
  readonly queryClient: QueryClient;
  /** Starting colour mode. The showcase exposes a switch; the app defaults to light. */
  readonly initialMode?: ThemeMode;
  readonly children: ReactNode;
}

/**
 * The provider stack, in the only order that works:
 * the cache must wrap the theme (the theme is an Emotion style), and the
 * baseline must sit inside the theme (it reads palette and typography from it).
 */
export function AppProviders({
  nonce,
  client,
  queryClient,
  initialMode = 'light',
  children,
}: AppProvidersProps) {
  // Built once per mount. Rebuilding the cache on a render would re-inject every
  // rule, and a cache rebuilt with a stale nonce would be refused by the page's
  // policy — a failure that looks like "MUI is broken" rather than CSP.
  const [cache] = useState(() => createWorkspaceEmotionCache(nonce));
  const [mode, setMode] = useState<ThemeMode>(initialMode);
  // Recreated only when the mode changes: every token is read again, so a theme
  // can never mix a light surface with a dark border.
  const theme = useMemo(() => createWorkspaceTheme(mode), [mode]);
  const modeControl = useMemo<ThemeModeControl>(() => ({ mode, setMode }), [mode]);

  return (
    <CacheProvider value={cache}>
      <ThemeModeContext.Provider value={modeControl}>
        <ThemeProvider theme={theme}>
          {/* Scoped, never global: a document-wide reset would reach the panel
              shell, the sidebar and every legacy workspace rule that shares this
              page. ScopedCssBaseline applies the same normalisation to this
              subtree only. */}
          <ScopedCssBaseline
            sx={{
              minBlockSize: '100%',
              backgroundColor: 'background.default',
              color: 'text.primary',
            }}
          >
            <QueryClientProvider client={queryClient}>
              <ApiClientProvider value={client}>{children}</ApiClientProvider>
            </QueryClientProvider>
          </ScopedCssBaseline>
        </ThemeProvider>
      </ThemeModeContext.Provider>
    </CacheProvider>
  );
}
