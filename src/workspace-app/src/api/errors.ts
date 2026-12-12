/**
 * One error type for every backend answer.
 *
 * The workspace API already answers with a stable shape — `{error, code?}` and a
 * meaningful HTTP status — and the legacy script branches on both. This module
 * keeps that information intact instead of collapsing it into a string: `code`
 * and `body` are passed through untouched, so a caller can still tell a plan
 * refusal (`project_limit`) from a lost race (`409`) from an outage (`503`).
 */

export type ApiErrorKind =
  /** The request never produced a readable answer: offline, DNS, CORS, abort. */
  | 'transport'
  /** An answer arrived but was not the JSON the API promises (e.g. a login page). */
  | 'unreadable'
  /** Session or CSRF no longer valid: 401, 403, 419. */
  | 'auth'
  /** Compare-and-swap lost: 409. */
  | 'conflict'
  /** The account's plan does not include this capability: 403 `editor_capability`, plain 403. */
  | 'capability'
  /** A plan limit was reached: 403 `project_limit`. */
  | 'limit'
  /** The server or the account is at capacity: 429 `owner_capacity` / `capacity` / `kernel_busy`. */
  | 'capacity'
  /** The execution service is not reachable: 503 `kernel_unavailable`, runner down. */
  | 'unavailable'
  /** The request itself was refused: 422 `invalid_request`. */
  | 'invalid'
  /** Unknown project or file: 404. */
  | 'not_found'
  /** Any other 5xx. */
  | 'server';

export interface ApiErrorInit {
  readonly message: string;
  readonly kind: ApiErrorKind;
  readonly status: number;
  readonly code?: string;
  readonly body?: unknown;
  readonly timedOut?: boolean;
  readonly aborted?: boolean;
  readonly cause?: unknown;
}

export class ApiError extends Error {
  /** What the caller should do about it, independent of the message text. */
  readonly kind: ApiErrorKind;
  /** HTTP status, or 0 when no response was received. */
  readonly status: number;
  /** The backend's own stable code, when it sent one. */
  readonly code: string | undefined;
  /** The parsed body, kept whole so nothing the server said is lost. */
  readonly body: unknown;
  readonly timedOut: boolean;
  readonly aborted: boolean;

  constructor(init: ApiErrorInit) {
    super(init.message);
    this.name = 'ApiError';
    this.kind = init.kind;
    this.status = init.status;
    this.code = init.code;
    this.body = init.body;
    this.timedOut = init.timedOut ?? false;
    this.aborted = init.aborted ?? false;
    if (init.cause !== undefined) this.cause = init.cause;
  }
}

export function isApiError(value: unknown): value is ApiError {
  return value instanceof ApiError;
}

/** Codes the workspace API already sends and the UI branches on. */
const KNOWN_CODES = [
  'editor_capability',
  'project_limit',
  'owner_capacity',
  'capacity',
  'kernel_busy',
  'kernel_unavailable',
  'invalid_request',
] as const;

export type KnownApiCode = (typeof KNOWN_CODES)[number];

export function isKnownCode(code: string | undefined): code is KnownApiCode {
  return code !== undefined && (KNOWN_CODES as readonly string[]).includes(code);
}

/**
 * Turns a status and a parsed body into a classified error, without rewriting
 * the server's message. The status decides first; the code only refines a 403,
 * where the API deliberately uses one status for several different answers.
 */
export function classifyResponse(status: number, payload: unknown): ApiError {
  const record = typeof payload === 'object' && payload !== null ? (payload as Record<string, unknown>) : null;
  const message =
    typeof record?.['error'] === 'string' && record['error'] !== ''
      ? record['error']
      : 'درخواست انجام نشد.';
  const code = typeof record?.['code'] === 'string' ? record['code'] : undefined;
  return new ApiError({ message, kind: kindFor(status, code), status, code, body: payload });
}

function kindFor(status: number, code: string | undefined): ApiErrorKind {
  if (status === 401 || status === 419) return 'auth';
  if (status === 403) {
    if (code === 'project_limit') return 'limit';
    return 'capability';
  }
  if (status === 404) return 'not_found';
  if (status === 409) return 'conflict';
  if (status === 422) return 'invalid';
  if (status === 429) return 'capacity';
  if (status === 503) return 'unavailable';
  if (status >= 500) return 'server';
  return 'invalid';
}
