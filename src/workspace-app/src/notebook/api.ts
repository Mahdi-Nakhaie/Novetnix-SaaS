import type { ApiClient } from '../api/client';
import type { NotebookCell } from './cells';

/**
 * The notebook contract.
 *
 * A notebook is a document on the server, keyed by the `.ipynb` file it belongs
 * to, and its interpreter is shared by the whole workspace. Both facts are the
 * backend's and are repeated here rather than re-decided: a save carries the
 * document's own revision, and an execution belongs to the kernel the server
 * names, not to a kernel this client started.
 */

export type CellOutputStatus = 'ok' | 'error' | 'timeout' | 'interrupted';

export interface CellImage {
  readonly name: string;
  /** Base64 PNG, exactly as the runner produced it. */
  readonly data: string;
}

export interface CellOutput {
  readonly status: CellOutputStatus;
  readonly stdout: string;
  readonly stderr: string;
  readonly error: string;
  readonly result: string | null;
  readonly images: readonly CellImage[];
  readonly truncated: boolean;
  readonly at?: string;
}

export type KernelState = 'idle' | 'busy' | 'starting' | 'stopped' | 'unavailable' | 'error' | 'interrupted';

export interface KernelInfo {
  readonly id?: string;
  readonly state?: KernelState | string;
  readonly execution_count?: number;
  readonly error?: string;
}

export interface PendingCell {
  readonly cell: string;
  readonly token: string;
  readonly path?: string;
}

/** `GET /workspace/notebook?id=N&document=path` */
export interface NotebookDoc {
  readonly project: number;
  readonly path: string;
  readonly revision: number;
  readonly kernel: KernelInfo;
  readonly cells: readonly NotebookCell[];
  readonly outputs: Readonly<Record<string, CellOutput>>;
  readonly pending: PendingCell | null;
  readonly outputs_limited: number;
  readonly max_cell_bytes: number;
  readonly runner_ready: boolean;
  readonly can_run: boolean;
  readonly seconds?: number;
}

function unreadable(what: string): Error {
  return new Error(`پاسخ سرور برای ${what} قابل خواندن نبود؛ صفحه را دوباره بارگذاری کنید.`);
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function parseCells(value: unknown): readonly NotebookCell[] {
  if (!Array.isArray(value)) throw unreadable('سلول‌های نوتبوک');
  return value.map((raw) => {
    const cell = asRecord(raw);
    const id = cell?.['id'];
    const type = cell?.['type'];
    const source = cell?.['source'];
    if (typeof id !== 'string' || (type !== 'code' && type !== 'markdown') || typeof source !== 'string') {
      throw unreadable('سلول‌های نوتبوک');
    }
    return { id, type, source };
  });
}

function parseOutput(value: unknown): CellOutput | null {
  const raw = asRecord(value);
  if (raw === null) return null;
  const status = raw['status'];
  const images = Array.isArray(raw['images'])
    ? raw['images'].flatMap((image): CellImage[] => {
        const entry = asRecord(image);
        const data = entry?.['data'];
        const name = entry?.['name'];
        return typeof data === 'string' ? [{ name: typeof name === 'string' ? name : 'figure.png', data }] : [];
      })
    : [];
  return {
    status: status === 'ok' || status === 'error' || status === 'timeout' || status === 'interrupted' ? status : 'error',
    stdout: typeof raw['stdout'] === 'string' ? raw['stdout'] : '',
    stderr: typeof raw['stderr'] === 'string' ? raw['stderr'] : '',
    error: typeof raw['error'] === 'string' ? raw['error'] : '',
    result: typeof raw['result'] === 'string' ? raw['result'] : null,
    images,
    truncated: raw['truncated'] === true,
    at: typeof raw['at'] === 'string' ? raw['at'] : undefined,
  };
}

function parseKernel(value: unknown): KernelInfo {
  const raw = asRecord(value);
  return {
    id: typeof raw?.['id'] === 'string' ? raw['id'] : undefined,
    state: typeof raw?.['state'] === 'string' ? raw['state'] : 'stopped',
    execution_count: typeof raw?.['execution_count'] === 'number' ? raw['execution_count'] : 0,
    error: typeof raw?.['error'] === 'string' ? raw['error'] : '',
  };
}

/** Reads the document, refusing a payload the surface cannot draw. */
export function readNotebookDoc(value: unknown): NotebookDoc {
  const raw = asRecord(value);
  if (raw === null) throw unreadable('نوتبوک');
  const revision = raw['revision'];
  if (typeof revision !== 'number' || !Number.isInteger(revision) || revision < 0) throw unreadable('نسخهٔ نوتبوک');
  const outputs: Record<string, CellOutput> = {};
  const rawOutputs = asRecord(raw['outputs']);
  if (rawOutputs !== null) {
    for (const [id, output] of Object.entries(rawOutputs)) {
      const parsed = parseOutput(output);
      if (parsed !== null) outputs[id] = parsed;
    }
  }
  const pending = asRecord(raw['pending']);
  return {
    project: typeof raw['project'] === 'number' ? raw['project'] : 0,
    path: typeof raw['path'] === 'string' ? raw['path'] : '',
    revision,
    kernel: parseKernel(raw['kernel']),
    cells: parseCells(raw['cells']),
    outputs,
    pending:
      pending !== null && typeof pending['cell'] === 'string' && typeof pending['token'] === 'string'
        ? { cell: pending['cell'], token: pending['token'], path: typeof pending['path'] === 'string' ? pending['path'] : undefined }
        : null,
    outputs_limited: typeof raw['outputs_limited'] === 'number' ? raw['outputs_limited'] : 60,
    max_cell_bytes: typeof raw['max_cell_bytes'] === 'number' ? raw['max_cell_bytes'] : 32768,
    runner_ready: raw['runner_ready'] === true,
    can_run: raw['can_run'] === true,
    seconds: typeof raw['seconds'] === 'number' ? raw['seconds'] : undefined,
  };
}

export function fetchNotebook(client: ApiClient, projectId: number, document: string, signal?: AbortSignal): Promise<NotebookDoc> {
  return client
    .get<unknown>('/workspace/notebook', { signal, query: { id: projectId, document } })
    .then(readNotebookDoc);
}

export interface NotebookSaveResult {
  readonly revision: number;
}

export async function saveNotebook(
  client: ApiClient,
  projectId: number,
  document: string,
  revision: number,
  cells: readonly NotebookCell[],
): Promise<NotebookSaveResult> {
  const answer = await client.post<{ revision?: number }>('/workspace/notebook-save', {
    id: projectId,
    document,
    revision,
    cells: JSON.stringify(cells.map((cell) => ({ id: cell.id, type: cell.type, source: cell.source }))),
  });
  const next = answer.revision;
  if (typeof next !== 'number' || !Number.isInteger(next)) throw unreadable('ذخیرهٔ نوتبوک');
  return { revision: next };
}

export interface NotebookFileResult {
  readonly revision: number;
  readonly data: string;
}

/** Writes the `.ipynb` through the project's own save path. */
export async function saveNotebookFile(client: ApiClient, projectId: number, document: string): Promise<NotebookFileResult> {
  const answer = await client.post<{ revision?: number; data?: string }>('/workspace/notebook-file-save', {
    id: projectId,
    document,
  });
  const revision = answer.revision;
  const data = answer.data;
  if (typeof revision !== 'number' || typeof data !== 'string') throw unreadable('نوشتن فایل نوتبوک');
  return { revision, data };
}

export interface ExecutionStart {
  readonly cell: string;
  readonly token: string;
  readonly kernel: KernelInfo;
}

export async function executeCell(
  client: ApiClient,
  projectId: number,
  document: string,
  cellId: string,
  code: string,
): Promise<ExecutionStart> {
  const answer = await client.post<{ cell?: string; token?: string; kernel?: unknown }>('/workspace/notebook-execute', {
    id: projectId,
    document,
    cell: cellId,
    code,
  });
  if (typeof answer.cell !== 'string' || typeof answer.token !== 'string') throw unreadable('اجرای سلول');
  return { cell: answer.cell, token: answer.token, kernel: parseKernel(answer.kernel) };
}

export interface CellPoll {
  readonly state: 'running' | 'done';
  readonly cell: string | null;
  readonly output: CellOutput | null;
  readonly executionCount: number;
  readonly stale: boolean;
}

export async function pollCell(
  client: ApiClient,
  projectId: number,
  document: string,
  token: string,
  signal?: AbortSignal,
): Promise<CellPoll> {
  const answer = await client.get<unknown>('/workspace/notebook-cell', {
    signal,
    query: { id: projectId, document, token },
  });
  const raw = asRecord(answer);
  if (raw === null) throw unreadable('نتیجهٔ سلول');
  return {
    state: raw['state'] === 'done' ? 'done' : 'running',
    cell: typeof raw['cell'] === 'string' ? raw['cell'] : null,
    output: parseOutput(raw['output']),
    executionCount: typeof raw['execution_count'] === 'number' ? raw['execution_count'] : 0,
    stale: raw['stale'] === true,
  };
}

export async function clearOutput(client: ApiClient, projectId: number, document: string, cellId?: string): Promise<void> {
  await client.post('/workspace/notebook-clear', {
    id: projectId,
    document,
    ...(cellId === undefined ? {} : { cell: cellId }),
  });
}

export async function kernelAction(
  client: ApiClient,
  projectId: number,
  action: 'restart' | 'interrupt' | 'shutdown',
): Promise<KernelInfo> {
  const answer = await client.post<{ kernel?: unknown }>(`/workspace/notebook-${action}`, { id: projectId });
  return parseKernel(answer.kernel);
}

export async function warmKernel(client: ApiClient, projectId: number, document: string): Promise<KernelInfo> {
  const answer = await client.post<{ kernel?: unknown }>('/workspace/notebook-warm', { id: projectId, document });
  return parseKernel(answer.kernel);
}
