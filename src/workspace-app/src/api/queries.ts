import { QueryClient, useQuery } from '@tanstack/react-query';
import { useApiClient } from './context';
import type { RuntimeHealth, VersionPanel } from './types';

/**
 * Server state.
 *
 * The backend owns every fact this app displays, and the revision it returns is
 * the only revision the app may send back. TanStack Query is here to make that
 * safe: one cache per fact, one in-flight request per key, and a cancellation
 * signal handed to every fetch so an unmounted panel cannot land a late answer
 * on a newer one.
 *
 * Retries are off by default. A GET is safe to repeat, but several workspace
 * POSTs are compare-and-swap guarded, and a silent retry of one of those is how
 * a lost update happens. Polling is deliberately absent from this task: the run
 * and kernel loops need backoff and duplicate suppression, and they arrive with
 * the surfaces that use them.
 */
export function createWorkspaceQueryClient(): QueryClient {
  return new QueryClient({
    defaultOptions: {
      queries: {
        retry: false,
        refetchOnWindowFocus: false,
        staleTime: 10_000,
        gcTime: 300_000,
      },
      mutations: { retry: false },
    },
  });
}

export const workspaceKeys = {
  runtime: () => ['workspace', 'runtime'] as const,
  versions: (projectId: number) => ['workspace', 'versions', projectId] as const,
};

/** `GET /workspace/runtime` — read-only; the runner's health, passed through. */
export function useRuntimeHealth(enabled = true) {
  const client = useApiClient();
  return useQuery({
    queryKey: workspaceKeys.runtime(),
    queryFn: ({ signal }) => client.get<RuntimeHealth>('/workspace/runtime', { signal }),
    enabled,
    staleTime: 0,
  });
}

/** `GET /workspace/versions` — read-only and ownership-checked by the server. */
export function useVersionPanel(projectId: number | null) {
  const client = useApiClient();
  return useQuery({
    queryKey: workspaceKeys.versions(projectId ?? 0),
    queryFn: ({ signal }) =>
      client.get<VersionPanel>('/workspace/versions', { signal, query: { id: projectId } }),
    enabled: projectId !== null,
  });
}
