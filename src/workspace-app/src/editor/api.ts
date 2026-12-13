import type { ApiClient } from '../api/client';
import type { FileMap } from '../explorer/types';

/**
 * Saving a file.
 *
 * The backend saves a whole manifest, not one file: `POST /workspace/save`
 * reads `files` as the complete project and replaces what it stored, guarded by
 * the revision. That is the contract the legacy editor has always used, and it
 * is the reason a save cannot half-apply — the server writes every file or
 * none. So the caller merges the edited text into the manifest it already holds
 * and sends that, exactly as the legacy page does.
 */

export interface SaveResult {
  readonly revision: number;
}

/** The base64 form the manifest stores, for text the editor holds as a string. */
export function encodeText(text: string): string {
  const bytes = new TextEncoder().encode(text);
  let binary = '';
  // `btoa` needs a binary string; encoding in chunks keeps a large file from
  // overflowing the argument list of `String.fromCharCode`.
  const chunk = 0x8000;
  for (let index = 0; index < bytes.length; index += chunk) {
    binary += String.fromCharCode(...bytes.subarray(index, index + chunk));
  }
  return btoa(binary);
}

/** The text a manifest entry holds. Throws only if the server stored bad base64. */
export function decodeText(data: string): string {
  const binary = atob(data);
  const bytes = new Uint8Array(binary.length);
  for (let index = 0; index < binary.length; index += 1) bytes[index] = binary.charCodeAt(index);
  return new TextDecoder('utf-8', { fatal: false }).decode(bytes);
}

/**
 * The manifest with one file's content replaced.
 *
 * A copy is returned; the snapshot in the query cache is never mutated in place,
 * so a failed save leaves the cache exactly as the server last described it.
 */
export function withFileText(files: FileMap, path: string, text: string): FileMap {
  const entry = files[path];
  if (entry === undefined || entry.kind !== 'file') return files;
  return { ...files, [path]: { kind: 'file', data: encodeText(text) } };
}

/** `POST /workspace/save` — the whole manifest, guarded by the revision. */
export async function saveManifest(
  client: ApiClient,
  projectId: number,
  revision: number,
  files: FileMap,
): Promise<SaveResult> {
  const answer = await client.post<{ revision?: number }>('/workspace/save', {
    id: projectId,
    revision,
    files: JSON.stringify(files),
  });
  const next = answer.revision;
  if (typeof next !== 'number' || !Number.isInteger(next) || next < 0) {
    throw new Error('پاسخ سرور برای ذخیرهٔ فایل معتبر نبود.');
  }
  return { revision: next };
}
