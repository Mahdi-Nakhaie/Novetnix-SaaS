import { ApiError, classifyResponse } from './errors';

/**
 * The one place a workspace request is made.
 *
 * The contract is the backend's, not this file's: same-origin credentials, a
 * `csrf` form field on every state-changing request, JSON in and JSON out, and
 * the server's own error message kept as written. Nothing here invents a path,
 * renames a parameter, or retries a request that the backend guards with a
 * revision — a blind retry on a compare-and-swap endpoint is a lost update.
 */

/** The legacy script's ceiling. The backend answers long operations with 202 + poll. */
const DEFAULT_TIMEOUT_MS = 30_000;

export type QueryValue = string | number | boolean | null | undefined;
export type RequestBody = FormData | Readonly<Record<string, string | number | boolean>>;

export interface RequestOptions {
  /** Caller's cancellation, e.g. a TanStack Query signal. Composed with the timeout. */
  readonly signal?: AbortSignal;
  readonly timeoutMs?: number;
  readonly query?: Readonly<Record<string, QueryValue>>;
}

export interface ApiClientConfig {
  readonly csrfToken: string;
  /** Injected in tests; the browser's global `fetch` is used otherwise. */
  readonly fetchImpl?: typeof fetch;
  readonly timeoutMs?: number;
}

function buildUrl(path: string, query: RequestOptions['query']): string {
  if (!query) return path;
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value === undefined || value === null) continue;
    params.set(key, String(value));
  }
  const search = params.toString();
  return search === '' ? path : `${path}?${search}`;
}

function buildBody(body: RequestBody | undefined, csrfToken: string): FormData | undefined {
  if (body === undefined) return undefined;
  const form = body instanceof FormData ? body : toFormData(body);
  // The backend reads the token from `$_POST['csrf']`. Sending it here, next to
  // the data it protects, is the contract the existing forms already follow.
  if (!form.has('csrf')) form.append('csrf', csrfToken);
  return form;
}

function toFormData(record: Readonly<Record<string, string | number | boolean>>): FormData {
  const form = new FormData();
  for (const [key, value] of Object.entries(record)) form.append(key, String(value));
  return form;
}

interface SignalHandle {
  readonly signal: AbortSignal;
  readonly timedOut: () => boolean;
  dispose(): void;
}

function composeSignal(external: AbortSignal | undefined, timeoutMs: number): SignalHandle {
  const controller = new AbortController();
  let timedOut = false;
  const timer = setTimeout(() => {
    timedOut = true;
    controller.abort();
  }, timeoutMs);
  const relay = (): void => controller.abort();
  if (external) {
    if (external.aborted) controller.abort();
    else external.addEventListener('abort', relay, { once: true });
  }
  return {
    signal: controller.signal,
    timedOut: () => timedOut,
    dispose() {
      clearTimeout(timer);
      external?.removeEventListener('abort', relay);
    },
  };
}

function transportMessage(timedOut: boolean, aborted: boolean): string {
  if (timedOut) return 'پاسخ سرور در زمان مجاز نرسید؛ عملیات نامشخص است. پیش از تکرار، وضعیت را از سرور بازخوانی کنید.';
  if (aborted) return 'درخواست لغو شد.';
  if (typeof navigator !== 'undefined' && navigator.onLine === false) {
    return 'اتصال به سرور قطع است؛ تغییرات ذخیره‌نشده در همین صفحه محفوظ می‌ماند و پس از وصل‌شدن دوباره تلاش کنید.';
  }
  return 'ارتباط با سرور برقرار نشد؛ تغییرات ذخیره‌نشده در همین صفحه محفوظ می‌ماند. اتصال را بررسی کنید.';
}

export class ApiClient {
  private readonly csrfToken: string;
  private readonly fetchImpl: typeof fetch;
  private readonly timeoutMs: number;

  constructor(config: ApiClientConfig) {
    this.csrfToken = config.csrfToken;
    this.fetchImpl = config.fetchImpl ?? ((input, init) => fetch(input, init));
    this.timeoutMs = config.timeoutMs ?? DEFAULT_TIMEOUT_MS;
  }

  get<T>(path: string, options: RequestOptions = {}): Promise<T> {
    return this.send<T>('GET', path, undefined, options);
  }

  post<T>(path: string, body?: RequestBody, options: RequestOptions = {}): Promise<T> {
    return this.send<T>('POST', path, body, options);
  }

  private async send<T>(
    method: 'GET' | 'POST',
    path: string,
    body: RequestBody | undefined,
    options: RequestOptions,
  ): Promise<T> {
    const url = buildUrl(path, options.query);
    const handle = composeSignal(options.signal, options.timeoutMs ?? this.timeoutMs);
    let response: Response;
    try {
      response = await this.fetchImpl(url, {
        method,
        // A workspace request is always the signed-in reader's own: the session
        // cookie is what authorises it, so it must travel with the request.
        credentials: 'same-origin',
        signal: handle.signal,
        headers: { Accept: 'application/json' },
        ...(method === 'POST' ? { body: buildBody(body, this.csrfToken) } : {}),
      });
    } catch (cause) {
      const aborted = options.signal?.aborted === true;
      throw new ApiError({
        message: transportMessage(handle.timedOut(), aborted),
        kind: 'transport',
        status: 0,
        timedOut: handle.timedOut(),
        aborted,
        cause,
      });
    } finally {
      handle.dispose();
    }

    const contentType = response.headers.get('Content-Type') ?? '';
    if (!contentType.includes('application/json')) {
      // A redirect to the login page, or the plain-text CSRF refusal: the
      // session failed, not the data. Saying so keeps a save from claiming its
      // content was rejected.
      //
      // The redirect is the case a status alone cannot catch: PHP answers an
      // expired session with a 303 to /login, `fetch` follows it, and what
      // arrives is the login page with a 200. Every JSON endpoint of this API
      // answers its own path directly, so a redirect here means the guard ran.
      const redirectedToLogin = response.redirected && response.status === 200;
      const auth = response.status === 401 || response.status === 403 || response.status === 419 || redirectedToLogin;
      throw new ApiError({
        message: auth
          ? 'نشست شما منقضی شده است؛ پس از ورود دوباره همین تغییرات را ذخیره کنید.'
          : 'پاسخ سرور قابل خواندن نبود؛ وضعیت واقعی را با بازخوانی از سرور بررسی کنید.',
        kind: auth ? 'auth' : 'unreadable',
        status: response.status,
      });
    }

    let payload: unknown;
    try {
      payload = await response.json();
    } catch (cause) {
      throw new ApiError({
        message: 'پاسخ سرور قابل خواندن نبود؛ وضعیت واقعی را با بازخوانی از سرور بررسی کنید.',
        kind: 'unreadable',
        status: response.status,
        cause,
      });
    }

    if (!response.ok) throw classifyResponse(response.status, payload);
    return payload as T;
  }
}
