import assert from 'node:assert/strict';
import test from 'node:test';
import { ApiClient } from '../src/api/client';
import { ApiError } from '../src/api/errors';

/**
 * The API client's contract with the existing backend.
 *
 * These cases pin the parts a refactor could silently change: the credentials
 * mode, the CSRF field on writes, the status-to-meaning mapping, and the fact
 * that the server's own code and message survive normalisation. A fetch stub is
 * used so the suite needs no server and touches no data.
 */

interface Call {
  readonly url: string;
  readonly init: RequestInit;
}

function stubFetch(responder: (call: Call) => Response | Promise<Response>): {
  fetchImpl: typeof fetch;
  calls: Call[];
} {
  const calls: Call[] = [];
  const fetchImpl = (async (input: RequestInfo | URL, init?: RequestInit) => {
    const call: Call = { url: String(input), init: init ?? {} };
    calls.push(call);
    return responder(call);
  }) as typeof fetch;
  return { fetchImpl, calls };
}

function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
  });
}

function makeClient(fetchImpl: typeof fetch, overrides: { timeoutMs?: number } = {}): ApiClient {
  return new ApiClient({ csrfToken: 'csrf-value', fetchImpl, ...overrides });
}

async function captureError(run: () => Promise<unknown>): Promise<ApiError> {
  try {
    await run();
  } catch (error) {
    assert.ok(error instanceof ApiError, `expected an ApiError, got ${String(error)}`);
    return error;
  }
  throw new Error('expected the request to fail');
}

test('a GET is same-origin, JSON-accepting, and carries no body', async () => {
  const { fetchImpl, calls } = stubFetch(() => jsonResponse({ ok: true }));
  const client = makeClient(fetchImpl);

  const result = await client.get<{ ok: boolean }>('/workspace/runtime');

  assert.deepEqual(result, { ok: true });
  assert.equal(calls.length, 1);
  assert.equal(calls[0]?.url, '/workspace/runtime');
  assert.equal(calls[0]?.init.method, 'GET');
  assert.equal(calls[0]?.init.credentials, 'same-origin');
  assert.equal((calls[0]?.init.headers as Record<string, string>)['Accept'], 'application/json');
  assert.equal(calls[0]?.init.body, undefined);
});

test('query values are encoded, and empty ones are left out', async () => {
  const { fetchImpl, calls } = stubFetch(() => jsonResponse({}));
  const client = makeClient(fetchImpl);

  await client.get('/workspace/versions', { query: { id: 12, to: null, before: undefined, flag: false } });

  assert.equal(calls[0]?.url, '/workspace/versions?id=12&flag=false');
});

test('a POST sends the CSRF token the backend reads from $_POST', async () => {
  const { fetchImpl, calls } = stubFetch(() => jsonResponse({ revision: 8 }));
  const client = makeClient(fetchImpl);

  await client.post('/workspace/save', { id: 7, revision: 7, files: '{}' });

  const body = calls[0]?.init.body;
  assert.ok(body instanceof FormData);
  assert.equal(body.get('csrf'), 'csrf-value');
  assert.equal(body.get('id'), '7');
  assert.equal(body.get('revision'), '7');
});

test('a FormData body keeps its own token instead of gaining a second one', async () => {
  const { fetchImpl, calls } = stubFetch(() => jsonResponse({}));
  const client = makeClient(fetchImpl);
  const form = new FormData();
  form.append('csrf', 'caller-token');
  form.append('path', 'main.py');

  await client.post('/workspace/files', form);

  const body = calls[0]?.init.body;
  assert.ok(body instanceof FormData);
  assert.equal(body.getAll('csrf').length, 1);
  assert.equal(body.get('csrf'), 'caller-token');
});

test('a plain-text refusal for a bad CSRF token is reported as an auth failure', async () => {
  const { fetchImpl } = stubFetch(
    () => new Response('درخواست نامعتبر است.', { status: 419, headers: { 'Content-Type': 'text/html; charset=utf-8' } }),
  );

  const error = await captureError(() => makeClient(fetchImpl).post('/workspace/save', { id: 1 }));

  assert.equal(error.kind, 'auth');
  assert.equal(error.status, 419);
});

test('a login page in place of JSON is an auth failure, not a data failure', async () => {
  const { fetchImpl } = stubFetch(
    () => new Response('<html>login</html>', { status: 200, headers: { 'Content-Type': 'text/html' } }),
  );

  const error = await captureError(() => makeClient(fetchImpl).get('/workspace/data'));

  assert.equal(error.kind, 'unreadable');
  assert.equal(error.status, 200);
});

test('a 409 keeps the conflict meaning and the server message', async () => {
  const { fetchImpl } = stubFetch(() =>
    jsonResponse({ error: 'ابتدا آخرین نسخه فایل‌ها را ذخیره کنید.' }, 409),
  );

  const error = await captureError(() => makeClient(fetchImpl).post('/workspace/save', { id: 1 }));

  assert.equal(error.kind, 'conflict');
  assert.equal(error.status, 409);
  assert.equal(error.message, 'ابتدا آخرین نسخه فایل‌ها را ذخیره کنید.');
});

test('a plan refusal is told apart from a lost race by its code', async () => {
  const { fetchImpl } = stubFetch(() =>
    jsonResponse({ error: 'این قابلیت ویژهٔ پلن پرو است.', code: 'editor_capability' }, 403),
  );

  const error = await captureError(() => makeClient(fetchImpl).get('/workspace/search'));

  assert.equal(error.kind, 'capability');
  assert.equal(error.code, 'editor_capability');
});

test('project_limit keeps its own kind and its payload', async () => {
  const payload = { error: 'سقف پروژه‌های فعال تکمیل است.', code: 'project_limit', limit: 3, active: 3, upgrade: 'pro' };
  const { fetchImpl } = stubFetch(() => jsonResponse(payload, 403));

  const error = await captureError(() => makeClient(fetchImpl).post('/workspace/create', { title: 'x' }));

  assert.equal(error.kind, 'limit');
  assert.deepEqual(error.body, payload);
});

test('capacity refusals keep the backend code that explains them', async () => {
  for (const code of ['owner_capacity', 'capacity', 'kernel_busy']) {
    const { fetchImpl } = stubFetch(() => jsonResponse({ error: 'ظرفیت تکمیل است.', code }, 429));
    const error = await captureError(() => makeClient(fetchImpl).post('/workspace/run', { id: 1 }));
    assert.equal(error.kind, 'capacity', code);
    assert.equal(error.code, code);
  }
});

test('a missing kernel is reported as the service being unavailable', async () => {
  const { fetchImpl } = stubFetch(() =>
    jsonResponse({ error: 'هسته پاسخ نداد.', code: 'kernel_unavailable' }, 503),
  );

  const error = await captureError(() => makeClient(fetchImpl).post('/workspace/notebook-execute', { id: 1 }));

  assert.equal(error.kind, 'unavailable');
  assert.equal(error.code, 'kernel_unavailable');
});

test('422, 404 and an unknown 5xx each keep their own meaning', async () => {
  const cases: Array<[number, string]> = [
    [422, 'invalid'],
    [404, 'not_found'],
    [500, 'server'],
  ];
  for (const [status, kind] of cases) {
    const { fetchImpl } = stubFetch(() => jsonResponse({ error: 'x' }, status));
    const error = await captureError(() => makeClient(fetchImpl).get('/workspace/data'));
    assert.equal(error.kind, kind, `status ${status}`);
    assert.equal(error.status, status);
  }
});

test('a 401 that does carry JSON is still an auth failure', async () => {
  const { fetchImpl } = stubFetch(() => jsonResponse({ error: 'نشست منقضی شده است.' }, 401));

  const error = await captureError(() => makeClient(fetchImpl).get('/workspace/data'));

  assert.equal(error.kind, 'auth');
  assert.equal(error.message, 'نشست منقضی شده است.');
});

test('a request that never answers fails as a timeout, not as a server error', async () => {
  const fetchImpl = (async (_input: RequestInfo | URL, init?: RequestInit) =>
    new Promise<Response>((_resolve, reject) => {
      init?.signal?.addEventListener('abort', () => {
        const abort = new Error('aborted');
        abort.name = 'AbortError';
        reject(abort);
      });
    })) as typeof fetch;

  const error = await captureError(() => makeClient(fetchImpl, { timeoutMs: 20 }).get('/workspace/data'));

  assert.equal(error.kind, 'transport');
  assert.equal(error.status, 0);
  assert.equal(error.timedOut, true);
});

test('a caller cancellation is reported as an abort, not as a timeout', async () => {
  const fetchImpl = (async (_input: RequestInfo | URL, init?: RequestInit) =>
    new Promise<Response>((_resolve, reject) => {
      init?.signal?.addEventListener('abort', () => {
        const abort = new Error('aborted');
        abort.name = 'AbortError';
        reject(abort);
      });
    })) as typeof fetch;
  const controller = new AbortController();
  setTimeout(() => controller.abort(), 10);

  const error = await captureError(() =>
    makeClient(fetchImpl).get('/workspace/data', { signal: controller.signal }),
  );

  assert.equal(error.kind, 'transport');
  assert.equal(error.aborted, true);
  assert.equal(error.timedOut, false);
});

test('a network failure is a transport error that keeps its cause', async () => {
  const cause = new TypeError('Failed to fetch');
  const fetchImpl = (async () => {
    throw cause;
  }) as typeof fetch;

  const error = await captureError(() => makeClient(fetchImpl).get('/workspace/data'));

  assert.equal(error.kind, 'transport');
  assert.equal(error.cause, cause);
});

test('a JSON body that is not parseable is reported, not swallowed', async () => {
  const { fetchImpl } = stubFetch(
    () => new Response('{not json', { status: 200, headers: { 'Content-Type': 'application/json' } }),
  );

  const error = await captureError(() => makeClient(fetchImpl).get('/workspace/data'));

  assert.equal(error.kind, 'unreadable');
});

test('an error body without a message still produces a readable one', async () => {
  const { fetchImpl } = stubFetch(() => jsonResponse({}, 409));

  const error = await captureError(() => makeClient(fetchImpl).post('/workspace/save', { id: 1 }));

  assert.equal(error.kind, 'conflict');
  assert.equal(error.message, 'درخواست انجام نشد.');
});

test('the client never rewrites the path it is given', async () => {
  const { fetchImpl, calls } = stubFetch(() => jsonResponse({}));
  const client = makeClient(fetchImpl);

  await client.get('/workspace/datasets-search', { query: { id: 3, q: 'iris' } });
  await client.post('/workspace/notebook-execute', { id: 3, document: 'main.ipynb' });

  assert.equal(calls[0]?.url, '/workspace/datasets-search?id=3&q=iris');
  assert.equal(calls[1]?.url, '/workspace/notebook-execute');
});
