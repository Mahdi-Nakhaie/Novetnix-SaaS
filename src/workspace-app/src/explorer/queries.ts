import { useMutation, useQuery, useQueryClient, type UseMutationResult } from '@tanstack/react-query';
import { useApiClient } from '../api/context';
import {
  archiveProject,
  fetchProject,
  fileOperation,
  renameProject,
  uploadFiles,
  type FileOperationInput,
} from './api';
import type { ArchiveResult, FileOperationResult, ProjectSnapshot, RenameResult, UploadResult } from './types';

/**
 * The explorer's server state.
 *
 * One cache entry per project, keyed by the project id: switching projects
 * cannot show the previous project's files, because there is no shared key to
 * leak through, and the old entry is collected instead of lingering.
 *
 * Two rules govern every mutation here, and they are the whole of the
 * lost-update story:
 *
 *  1. The revision sent with a write is the one the server last returned. This
 *     module never increments it and never guesses it.
 *  2. Nothing retries automatically. A compare-and-swap refusal means the tab is
 *     behind; repeating the request with the same revision would fail again, and
 *     repeating it with a newer one would be a silent overwrite.
 */

export const explorerKeys = {
  project: (projectId: number) => ['workspace', 'explorer', 'project', projectId] as const,
};

/** `GET /workspace/data` — one project, its files and its revision. */
export function useProjectSnapshot(projectId: number | null) {
  const client = useApiClient();
  return useQuery({
    queryKey: explorerKeys.project(projectId ?? 0),
    queryFn: ({ signal }) => fetchProject(client, projectId ?? 0, signal),
    enabled: projectId !== null,
    // The tree is the thing every other panel will act on, so it is never served
    // from a stale cache: an explicit "refresh" is the only extra read, and
    // window focus does not trigger one (that default is off for the whole app).
    staleTime: 0,
    gcTime: 60_000,
    retry: false,
  });
}

function applyFiles(
  queryClient: ReturnType<typeof useQueryClient>,
  projectId: number,
  result: FileOperationResult,
): void {
  queryClient.setQueryData<ProjectSnapshot>(explorerKeys.project(projectId), (previous) => {
    if (previous === undefined) return previous;
    // The server answered with the whole manifest it now holds, so this is a
    // replacement, not a patch: a folder rename changes the paths of every child.
    return { ...previous, revision: result.revision, files: result.files };
  });
}

export interface ExplorerMutations {
  readonly operate: UseMutationResult<FileOperationResult, unknown, FileOperationInput>;
  readonly upload: UseMutationResult<UploadResult, unknown, readonly File[]>;
  readonly rename: UseMutationResult<RenameResult, unknown, string>;
  readonly archive: UseMutationResult<ArchiveResult, unknown, void>;
  /** Re-reads the project from the server; the only way the tree is refreshed. */
  readonly refresh: () => void;
}

/**
 * The writes the explorer can make, all bound to one project.
 *
 * They are created here rather than inside the panel so that no component holds
 * a URL, a field name or a cache-update rule of its own.
 */
export function useExplorerMutations(projectId: number | null, revision: number | null): ExplorerMutations {
  const client = useApiClient();
  const queryClient = useQueryClient();
  const id = projectId ?? 0;

  const operate = useMutation<FileOperationResult, unknown, FileOperationInput>({
    mutationFn: (input) => fileOperation(client, id, { ...input, revision: revision ?? input.revision }),
    onSuccess: (result) => applyFiles(queryClient, id, result),
  });

  const upload = useMutation<UploadResult, unknown, readonly File[]>({
    mutationFn: (files) => uploadFiles(client, id, revision ?? 0, files),
    onSuccess: async () => {
      // An upload answers with the revision and nothing else, so the manifest
      // has to be read again. That is one request the server's own answer makes
      // necessary, not a duplicated one.
      await queryClient.invalidateQueries({ queryKey: explorerKeys.project(id) });
    },
  });

  const rename = useMutation<RenameResult, unknown, string>({
    mutationFn: (title) => renameProject(client, id, revision ?? 0, title),
    onSuccess: (result) => {
      queryClient.setQueryData<ProjectSnapshot>(explorerKeys.project(id), (previous) => {
        if (previous === undefined) return previous;
        return {
          ...previous,
          title: result.title ?? previous.title,
          revision: result.revision ?? previous.revision,
        };
      });
    },
  });

  const archive = useMutation<ArchiveResult, unknown, void>({
    mutationFn: () => archiveProject(client, id, revision ?? 0),
    onSuccess: async () => {
      // The project is out of the active set, so nothing about it may stay
      // cached under this id.
      queryClient.removeQueries({ queryKey: explorerKeys.project(id) });
    },
  });

  const refresh = (): void => {
    void queryClient.invalidateQueries({ queryKey: explorerKeys.project(id) });
  };

  return { operate, upload, rename, archive, refresh };
}
