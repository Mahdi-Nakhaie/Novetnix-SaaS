import type { ApiClient } from '../api/client';
import { readProjectSnapshot, type ArchiveResult, type FileOperationResult, type ProjectSnapshot, type RenameResult, type UploadResult } from './types';

/**
 * The explorer's half of the workspace API.
 *
 * Every call here is a request the legacy page already made, with the same path,
 * the same field names and the same meaning — the migration is of the interface,
 * not of the contract. Nothing in this file validates a path, a size, a file type
 * or a plan: those are the server's rules, and a second copy of them here would
 * be a copy that can drift.
 */

/** The structural operations `workspace/files` accepts. */
export type FileOperation = 'file' | 'folder' | 'rename' | 'move' | 'delete';

export interface FileOperationInput {
  /** The revision this tab last read. The server refuses a stale one with 409. */
  readonly revision: number;
  readonly operation: FileOperation;
  /** The folder an entry is created in, or the folder a move targets. */
  readonly parent?: string;
  /** The entry being renamed, moved or deleted. For a create, the new name. */
  readonly path?: string;
  /** The full destination path of a rename. */
  readonly target?: string;
  /** Set only when deleting a non-empty folder, after the reader confirms. */
  readonly recursive?: boolean;
}

/** `GET /workspace/data` — the project, its files and its revision. */
export async function fetchProject(client: ApiClient, projectId: number, signal?: AbortSignal): Promise<ProjectSnapshot> {
  const payload = await client.get<unknown>('/workspace/data', { signal, query: { id: projectId } });
  return readProjectSnapshot(payload);
}

/**
 * `POST /workspace/files` — create, rename, move or delete.
 *
 * The answer carries the server's own copy of the whole manifest, so the caller
 * replaces what it had instead of patching it: after a folder rename, a patched
 * tree would still hold the old paths of the children.
 */
export function fileOperation(client: ApiClient, projectId: number, input: FileOperationInput): Promise<FileOperationResult> {
  // Built field by field rather than spread conditionally: the client's body type
  // is a plain record, and an optional key that is present-but-undefined would
  // send the string "undefined" to a handler that validates every field it gets.
  const body: Record<string, string | number | boolean> = {
    id: projectId,
    revision: input.revision,
    operation: input.operation,
  };
  if (input.parent !== undefined) body['parent'] = input.parent;
  if (input.path !== undefined) body['path'] = input.path;
  if (input.target !== undefined) body['target'] = input.target;
  if (input.recursive !== undefined) body['recursive'] = input.recursive ? '1' : '0';
  return client.post<FileOperationResult>('/workspace/files', body);
}

/**
 * `POST /workspace/upload` — files, sent as the multipart form the server reads.
 *
 * The field is `files[]`, and each part's filename is the path inside the
 * project, exactly as the legacy upload does it. The answer is the new revision
 * only, which is why the caller re-reads the project afterwards.
 */
export function uploadFiles(
  client: ApiClient,
  projectId: number,
  revision: number,
  files: readonly File[],
): Promise<UploadResult> {
  const form = new FormData();
  form.append('id', String(projectId));
  form.append('revision', String(revision));
  for (const file of files) form.append('files[]', file);
  return client.post<UploadResult>('/workspace/upload', form);
}

/**
 * `POST /workspace/rename` — the project's own title.
 *
 * The endpoint answers a plain form with a redirect and a flash message, which a
 * JSON client cannot read. `async=1` is the convention this codebase already
 * uses for exactly that case (`pp_wants_json()` in src/project_productivity.php):
 * the same validated operation, answering JSON to a client that asked for it.
 * A browser form that does not send the field still gets its redirect.
 */
export function renameProject(client: ApiClient, projectId: number, revision: number, title: string): Promise<RenameResult> {
  return client.post<RenameResult>('/workspace/rename', { id: projectId, revision, title, async: '1' });
}

/** `POST /workspace/delete` — move the project to the recycle bin. Its files are kept. */
export function archiveProject(client: ApiClient, projectId: number, revision: number): Promise<ArchiveResult> {
  return client.post<ArchiveResult>('/workspace/delete', { id: projectId, revision });
}

/**
 * The download link for one file.
 *
 * A plain navigation, not a fetch: the server answers with an attachment and the
 * browser owns the save dialog. The path is encoded once, by URLSearchParams.
 */
export function downloadUrl(projectId: number, path: string): string {
  const query = new URLSearchParams({ id: String(projectId), file: path });
  return `/workspace/download?${query.toString()}`;
}

/** Where the legacy workspace for this project lives, for the "open in editor" link. */
export function legacyEditorUrl(projectId: number): string {
  return `/dashboard/workspace/${projectId}`;
}
