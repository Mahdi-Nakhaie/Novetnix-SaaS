import { createContext, useContext } from 'react';
import type { ApiClient } from './client';

/**
 * The client is created once, from the page's bootstrap, and shared through
 * context. It is not a global: a second workspace mounted on the same document
 * (a test harness, for instance) gets its own client and its own CSRF token.
 */
const ApiClientContext = createContext<ApiClient | null>(null);

export const ApiClientProvider = ApiClientContext.Provider;

export function useApiClient(): ApiClient {
  const client = useContext(ApiClientContext);
  if (client === null) throw new Error('useApiClient() must be used inside <AppProviders>.');
  return client;
}
