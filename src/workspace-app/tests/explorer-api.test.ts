import assert from 'node:assert/strict';
import test from 'node:test';
import { ApiClient } from '../src/api/client';
import { ApiError } from '../src/api/errors';
import {
  archiveProject,
  downloadUrl,
  fetchProject,
  fileOperation,
  legacyEditorUrl,
  renameProject,
  uploadFiles,
} from '../src/explorer/api';

/**
 * The explorer's requests, pinned to the backend as it is.
 *
 * Every case here answers the same question: does the browser send exactly what
 * `src/workspace.php` reads? A renamed field, a method that became a GET, or a
 * revision that is not the one the server returned would all break a real
 * project — and none of them would show up in a render test.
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

function json(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json; charset=utf-8' } });
}

function client(fetchImpl: typeof fetch): ApiClient {
  return new ApiClient({ csrfToken: 'csrf-value', fetchImpl });
}

/** The form fields of a POST body, in the order the server will see them. */
function formFields(init: RequestInit): Record<string, string> {
  assert.ok(init.body instanceof FormData, 'a workspace write is a form post');
  const fields: Record<string, string> = {};
  for (const [key, value] of (init.body as FormData).entries()) {
    if (typeof value === 'string') fields[key] = value;
  }
  return fields;
}

const SNAPSHOT = {
  id: 12,
  revision: 7,
  title: 'پروژهٔ من',
  files: { 'main.py': { kind: 'file', data: '' }, src: { kind: 'directory', data: '' } },
  dataset_paths: ['datasets/a.csv'],
  plan_status: { read_only: false, must_reduce: [] },
  projects: { open: 2, limit: 10 },
};

test('the project is read with its id in the query, as the legacy page does', async () => {
  const { fetchImpl, calls } = stubFetch(() => json(SNAPSHOT));
  const snapshot = await fetchProject(client(fetchImpl), 12);

  assert.equal(calls.length, 1);
  assert.equal(calls[0]?.url, '/workspace/data?id=12');
  assert.equal(calls[0]?.init.method, 'GET');
  assert.equal(snapshot.revision, 7);
  assert.equal(snapshot.title, 'پروژهٔ من');
  assert.deepEqual(snapshot.dataset_paths, ['datasets/a.csv']);
});

test('a snapshot missing a field the tree needs is refused, not half-rendered', async () => {
  for (const broken of [
    { ...SNAPSHOT, revision: 'seven' },
    { ...SNAPSHOT, files: null },
    { ...SNAPSHOT, files: { 'main.py': { kind: 'symlink', data: '' } } },
    { ...SNAPSHOT, dataset_paths: [1, 2] },
  ]) {
    const { fetchImpl } = stubFetch(() => json(broken));
    await assert.rejects(() => fetchProject(client(fetchImpl), 12), (error: unknown) => {
      assert.ok(error instanceof ApiError);
      assert.equal(error.kind, 'unreadable');
      return true;
    });
  }
});

test('a file operation posts the fields the handler validates, and nothing else', async () => {
  const { fetchImpl, calls } = stubFetch(() => json({ revision: 8, files: SNAPSHOT.files }));
  const result = await fileOperation(client(fetchImpl), 12, {
    revision: 7,
    operation: 'rename',
    path: 'src',
    target: 'lib',
  });

  assert.equal(calls[0]?.url, '/workspace/files');
  assert.equal(calls[0]?.init.method, 'POST');
  const fields = formFields(calls[0]?.init ?? {});
  // `ws_op()` refuses any key outside this set, so an extra one is a 422.
  assert.deepEqual(Object.keys(fields).sort(), ['csrf', 'id', 'operation', 'path', 'revision', 'target']);
  assert.equal(fields['id'], '12');
  assert.equal(fields['revision'], '7');
  assert.equal(fields['operation'], 'rename');
  assert.equal(fields['target'], 'lib');
  assert.equal(fields['csrf'], 'csrf-value');
  assert.equal(result.revision, 8);
});

test('a recursive delete sends the flag the server reads as "1"', async () => {
  const { fetchImpl, calls } = stubFetch(() => json({ revision: 9, files: {} }));
  await fileOperation(client(fetchImpl), 12, { revision: 8, operation: 'delete', path: 'src', recursive: true });
  assert.equal(formFields(calls[0]?.init ?? {})['recursive'], '1');
});

test('a non-recursive delete sends no flag at all', async () => {
  const { fetchImpl, calls } = stubFetch(() => json({ revision: 9, files: {} }));
  await fileOperation(client(fetchImpl), 12, { revision: 8, operation: 'delete', path: 'main.py' });
  const fields = formFields(calls[0]?.init ?? {});
  assert.equal('recursive' in fields, false);
  assert.equal('parent' in fields, false);
});

test('an upload is a multipart form with files[], id and revision', async () => {
  const { fetchImpl, calls } = stubFetch(() => json({ revision: 10 }));
  const files = [new File(['print(1)'], 'main.py'), new File(['x'], 'b.txt')];
  await uploadFiles(client(fetchImpl), 12, 9, files);

  assert.equal(calls[0]?.url, '/workspace/upload');
  const body = calls[0]?.init.body;
  assert.ok(body instanceof FormData);
  assert.equal(body.get('id'), '12');
  assert.equal(body.get('revision'), '9');
  assert.equal(body.get('csrf'), 'csrf-value');
  // The server iterates `$_FILES['files']['name']`, so the field is repeated.
  assert.deepEqual(
    body.getAll('files[]').map((entry) => (entry instanceof File ? entry.name : '')),
    ['main.py', 'b.txt'],
  );
});

test('a project rename asks for the JSON answer the form flow cannot give', async () => {
  const { fetchImpl, calls } = stubFetch(() => json({ saved: true, title: 'تازه', revision: 8 }));
  const result = await renameProject(client(fetchImpl), 12, 7, 'تازه');

  assert.equal(calls[0]?.url, '/workspace/rename');
  const fields = formFields(calls[0]?.init ?? {});
  assert.deepEqual(Object.keys(fields).sort(), ['async', 'csrf', 'id', 'revision', 'title']);
  assert.equal(fields['async'], '1');
  assert.equal(fields['title'], 'تازه');
  assert.equal(result.revision, 8);
});

test('archiving the project is the documented delete endpoint', async () => {
  const { fetchImpl, calls } = stubFetch(() => json({ saved: true, archived: true, revision: 8 }));
  await archiveProject(client(fetchImpl), 12, 7);
  assert.equal(calls[0]?.url, '/workspace/delete');
  const fields = formFields(calls[0]?.init ?? {});
  assert.deepEqual(Object.keys(fields).sort(), ['csrf', 'id', 'revision']);
});

test('a download is a link the browser follows, with the path encoded once', () => {
  assert.equal(downloadUrl(12, 'src/main.py'), '/workspace/download?id=12&file=src%2Fmain.py');
  assert.equal(legacyEditorUrl(12), '/dashboard/workspace/12');
});

async function failure(status: number, payload: unknown, contentType = 'application/json; charset=utf-8'): Promise<ApiError> {
  const { fetchImpl } = stubFetch(
    () => new Response(typeof payload === 'string' ? payload : JSON.stringify(payload), { status, headers: { 'Content-Type': contentType } }),
  );
  try {
    await fetchProject(client(fetchImpl), 12);
  } catch (error) {
    assert.ok(error instanceof ApiError, `expected ApiError for ${status}`);
    return error;
  }
  throw new Error(`expected ${status} to fail`);
}

test('the server’s own refusal keeps its sentence and its meaning', async () => {
  const conflict = await failure(409, { error: 'پروژه در تب دیگری تغییر کرده؛ پیش از تغییر دوباره باز کنید.', conflict: true, revision: 9 });
  assert.equal(conflict.kind, 'conflict');
  assert.equal(conflict.status, 409);
  assert.match(conflict.message, /تب دیگری/);
  // The revision the server holds travels with the refusal; the client may show
  // it but must never adopt it for a write.
  assert.equal((conflict.body as { revision: number }).revision, 9);

  assert.equal((await failure(403, { error: 'این پروژه پیدا نشد.' })).kind, 'capability');
  assert.equal((await failure(404, { error: 'فایل پیدا نشد.' })).kind, 'not_found');
  assert.equal((await failure(422, { error: 'نوع فایل پشتیبانی نمی‌شود.' })).kind, 'invalid');
  assert.equal((await failure(503, { error: 'سرویس در دسترس نیست.' })).kind, 'unavailable');
});

test('a CSRF refusal is a session problem, not a rejected file', async () => {
  // validate_csrf() answers 419 with text/plain, not JSON.
  const error = await failure(419, 'درخواست نامعتبر است. صفحه را دوباره بارگذاری کنید.', 'text/plain; charset=utf-8');
  assert.equal(error.kind, 'auth');
  assert.equal(error.status, 419);
});

test('an answer that is not JSON is reported as unreadable, not as success', async () => {
  const error = await failure(200, '<!doctype html><html></html>', 'text/html; charset=utf-8');
  assert.equal(error.kind, 'unreadable');
});

test('a dead connection is a transport failure with a retryable sentence', async () => {
  const fetchImpl = (async () => {
    throw new TypeError('network down');
  }) as unknown as typeof fetch;
  await assert.rejects(() => fetchProject(client(fetchImpl), 12), (error: unknown) => {
    assert.ok(error instanceof ApiError);
    assert.equal(error.kind, 'transport');
    assert.equal(error.status, 0);
    return true;
  });
});

test('no write is retried by the client', async () => {
  const { fetchImpl, calls } = stubFetch(() => json({ error: 'پروژه هم‌زمان تغییر کرده.' }, 409));
  await assert.rejects(() => fileOperation(client(fetchImpl), 12, { revision: 7, operation: 'delete', path: 'a.py' }));
  // A compare-and-swap refusal must surface once. A silent second attempt would
  // be the lost update this whole revision contract exists to prevent.
  assert.equal(calls.length, 1);
});
