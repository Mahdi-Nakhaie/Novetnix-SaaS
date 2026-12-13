import type { ApiClient } from '../api/client';

/**
 * The run contract, shared by the editor and the terminal.
 *
 * Both surfaces submit a program to the same endpoint and follow it with the
 * same poll. The terminal differs only in that its program is a shell command
 * the runner wraps, and in that its answer is printed into a log instead of a
 * pane — the request and the states are identical, so they are described once.
 */

/** Every state the runner can report for a job, as the backend validates them. */
export type RunState =
  | 'queued'
  | 'running'
  | 'cancelling'
  | 'cancelled'
  | 'succeeded'
  | 'program_error'
  | 'dependency_error'
  | 'memory_limit'
  | 'cpu_limit'
  | 'artifact_limit'
  | 'timeout'
  | 'output_limit'
  | 'infrastructure_error';

export const RUN_LABELS: Readonly<Record<RunState, string>> = {
  queued: 'در صف',
  running: 'در حال اجرا',
  cancelling: 'در حال توقف',
  cancelled: 'متوقف‌شده',
  succeeded: 'موفق',
  program_error: 'خطای برنامه',
  dependency_error: 'وابستگی غیرمجاز یا نسخه ناسازگار',
  memory_limit: 'پایان سهمیه حافظه',
  cpu_limit: 'پایان سهمیه پردازنده',
  artifact_limit: 'محدودیت فایل خروجی',
  timeout: 'پایان مهلت اجرا',
  output_limit: 'خروجی بیش از حد مجاز',
  infrastructure_error: 'خطای زیرساخت اجرا',
};

const ACTIVE_STATES: readonly RunState[] = ['queued', 'running', 'cancelling'];

export function isRunActive(state: string | undefined): boolean {
  return state !== undefined && (ACTIVE_STATES as readonly string[]).includes(state);
}

export function runLabel(state: string | undefined): string {
  if (state === undefined) return '';
  return RUN_LABELS[state as RunState] ?? state;
}

/** `GET /workspace/run-state?id=N` — the job as the runner last reported it. */
export interface RunSnapshot {
  readonly local_id?: number;
  readonly state?: RunState | string;
  readonly stdout?: string;
  readonly stderr?: string;
  readonly exit_code?: number;
  readonly result?: string | null;
  readonly truncated?: boolean;
  readonly revision?: number;
  readonly usage?: { readonly elapsed_seconds?: number; readonly [key: string]: unknown };
  readonly files?: Readonly<Record<string, { readonly kind: 'file' | 'directory'; readonly data: string }>>;
  readonly cwd?: string;
  readonly assessment?: {
    readonly passed?: boolean;
    readonly checks?: readonly { readonly name?: string; readonly passed?: boolean }[];
    readonly [key: string]: unknown;
  } | null;
  readonly [key: string]: unknown;
}

export interface RunRequest {
  /** A UUID; the server refuses anything else and uses it to make a retry idempotent. */
  readonly requestKey: string;
  readonly entrypoint: string;
  /** Set only for a terminal command; the server then wraps it as a program. */
  readonly command?: string;
  readonly session?: string;
}

/**
 * `POST /workspace/run` — submits a program and answers with the local run id.
 *
 * A 202 is the normal answer: the job has been accepted, not finished. A 503
 * means the isolated runner is not configured, and the server says so with a
 * message that must reach the reader — an execution surface that shows a fake
 * result instead is the one thing this app refuses to do.
 */
export async function submitRun(client: ApiClient, projectId: number, request: RunRequest): Promise<number> {
  const body: Record<string, string> = {
    id: String(projectId),
    request_key: request.requestKey,
    entrypoint: request.entrypoint,
    assess: '0',
  };
  if (request.command !== undefined) body['terminal_command'] = request.command;
  if (request.session !== undefined) body['terminal_session'] = request.session;
  const answer = await client.post<{ local_id?: number }>('/workspace/run', body);
  const id = answer.local_id;
  if (typeof id !== 'number' || !Number.isInteger(id) || id < 1) {
    throw new Error('پاسخ سرور برای شروع اجرا معتبر نبود.');
  }
  return id;
}

/** `GET /workspace/run-state` — one poll of a job this account owns. */
export function pollRun(client: ApiClient, runId: number, signal?: AbortSignal): Promise<RunSnapshot> {
  return client.get<RunSnapshot>('/workspace/run-state', { signal, query: { id: runId } });
}

/**
 * `POST /workspace/cancel` — asks the runner to stop a job.
 *
 * A job that has already reached the runner answers "cancelling" and is settled
 * by the next poll; a job the runner no longer holds is closed on the spot. The
 * answer is returned rather than interpreted here, because the caller is the
 * one that knows whether it is following a terminal command or a file run.
 */
export function cancelRun(client: ApiClient, projectId: number, runId: number): Promise<RunSnapshot> {
  return client.post<RunSnapshot>('/workspace/cancel', { id: projectId, run_id: runId });
}

/** `POST /workspace/apply-output` — writes a run's file changes back to the project. */
export function applyRunOutput(client: ApiClient, projectId: number, runId: number): Promise<{ revision?: number }> {
  return client.post<{ revision?: number }>('/workspace/apply-output', { id: projectId, run_id: runId });
}

/** A fresh request key. Two submits that must be told apart get different ones. */
export function requestKey(): string {
  const cryptoApi = globalThis.crypto;
  if (typeof cryptoApi?.randomUUID === 'function') return cryptoApi.randomUUID();
  const bytes = new Uint8Array(16);
  if (typeof cryptoApi?.getRandomValues === 'function') cryptoApi.getRandomValues(bytes);
  else for (let index = 0; index < 16; index += 1) bytes[index] = Math.floor(Math.random() * 256);
  bytes[6] = ((bytes[6] ?? 0) & 0x0f) | 0x40;
  bytes[8] = ((bytes[8] ?? 0) & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}
