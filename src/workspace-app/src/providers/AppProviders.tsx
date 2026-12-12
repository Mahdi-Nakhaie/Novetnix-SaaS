import { useState, type ReactNode } from 'react';
import { CacheProvider } from '@emotion/react';
import ScopedCssBaseline from '@mui/material/ScopedCssBaseline';
import { ThemeProvider } from '@mui/material/styles';
import { QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import { ApiClientProvider } from '../api/context';
import type { ApiClient } from '../api/client';
import { createWorkspaceEmotionCache } from '../design/rtl';
import { createWorkspaceTheme } from '../design/theme';

export interface AppProvidersProps {
  /** The request's CSP nonce. Every style Emotion injects is stamped with it. */
  readonly nonce: string;
  readonly client: ApiClient;
  readonly queryClient: QueryClient;
  readonly children: ReactNode;
}

/**
 * The provider stack, in the only order that works:
 * the cache must wrap the theme (the theme is an Emotion style), and the
 * baseline must sit inside the theme (it reads palette and typography from it).
 */
export function AppProviders({ nonce, client, queryClient, children }: AppProvidersProps) {
  // Both are built once per mount. Rebuilding them on a render would re-inject
  // every rule, and a cache rebuilt with a stale nonce would be refused by the
  // page's policy — a failure that looks like "MUI is broken" rather than CSP.
  const [cache] = useState(() => createWorkspaceEmotionCache(nonce));
  const [theme] = useState(createWorkspaceTheme);

  return (
    <CacheProvider value={cache}>
      <ThemeProvider theme={theme}>
        {/* Scoped, never global: a document-wide reset would reach the panel
            shell, the sidebar and every legacy workspace rule that shares this
            page. ScopedCssBaseline applies the same normalisation to this
            subtree only. */}
        <ScopedCssBaseline
          sx={{ height: '100%', backgroundColor: 'background.default', color: 'text.primary' }}
        >
          <QueryClientProvider client={queryClient}>
            <ApiClientProvider value={client}>{children}</ApiClientProvider>
          </QueryClientProvider>
        </ScopedCssBaseline>
      </ThemeProvider>
    </CacheProvider>
  );
}
