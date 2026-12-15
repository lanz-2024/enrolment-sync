import { describe, expect, it, vi } from 'vitest';
import { ApiError, applyImport, createImport, getImport, getRows } from './api';
import { errorResponse, importSummary, jsonResponse, planSummary, previewRow } from './test/fixtures';

function stubFetch(respond: () => Response | Promise<Response>) {
  const fetchMock = vi.fn<typeof fetch>(async () => respond());
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

async function failureOf(promise: Promise<unknown>): Promise<ApiError> {
  const error = await promise.then(
    () => undefined,
    (reason: unknown) => reason,
  );
  expect(error).toBeInstanceOf(ApiError);
  return error as ApiError;
}

describe('error parsing', () => {
  it('takes the code and message from the error body', async () => {
    stubFetch(() => errorResponse(409, 'plan_changed', 'The database changed since the preview.'));

    const error = await failureOf(applyImport('0123456789abcdef', 'token'));

    expect(error).toMatchObject({
      status: 409,
      code: 'plan_changed',
      message: 'The database changed since the preview.',
    });
  });

  it.each([
    ['an HTML error page', '<h1>Bad Gateway</h1>'],
    ['an empty body', ''],
    ['JSON in another shape', '{"error":"nope"}'],
  ])('falls back to the HTTP status for %s', async (_name, body) => {
    stubFetch(() => new Response(body, { status: 502 }));

    const error = await failureOf(getImport('0123456789abcdef'));

    expect(error).toMatchObject({ status: 502, code: 'http_error' });
    expect(error.message).toContain('502');
  });

  it('reports an unreachable server as network_error', async () => {
    stubFetch(() => Promise.reject(new TypeError('Failed to fetch')));

    expect(await failureOf(getImport('0123456789abcdef'))).toMatchObject({
      status: 0,
      code: 'network_error',
    });
  });

  it('rejects a successful response that is not JSON', async () => {
    stubFetch(() => new Response('Warning: something in PHP', { status: 200 }));

    expect(await failureOf(getImport('0123456789abcdef'))).toMatchObject({ code: 'invalid_response' });
  });

  it('lets a cancelled request reject as an abort, not as an ApiError', async () => {
    const controller = new AbortController();
    controller.abort();
    stubFetch(() => Promise.reject(controller.signal.reason));

    const query = { action: '', reason: '', q: '', offset: 0, limit: 100 } as const;

    await expect(getRows('0123456789abcdef', query, controller.signal)).rejects.toMatchObject({
      name: 'AbortError',
    });
  });
});

describe('requests', () => {
  it('uploads the file and only sends keepMissing when asked to', async () => {
    const fetchMock = stubFetch(() => jsonResponse(importSummary(), 201));
    const file = new File(['email\n'], 'enrolments.csv');

    await createImport(file, false);
    await createImport(file, true);

    const bodies = fetchMock.mock.calls.map(([, init]) => init?.body as FormData);
    expect((bodies[0]?.get('file') as File).name).toBe('enrolments.csv');
    expect(bodies[0]?.has('keepMissing')).toBe(false);
    expect(bodies[1]?.get('keepMissing')).toBe('1');
  });

  it('sends only the filters that are set, with the search text encoded', async () => {
    const fetchMock = stubFetch(() => jsonResponse({ total: 0, offset: 0, limit: 100, rows: [] }));

    await getRows('0123456789abcdef', { action: 'skip', reason: '', q: 'a+b&c', offset: 100, limit: 100 });

    expect(fetchMock.mock.calls[0]?.[0]).toBe(
      '/api/imports/0123456789abcdef/rows?action=skip&q=a%2Bb%26c&offset=100&limit=100',
    );
  });
});

describe('response normalisation', () => {
  it('reads missing counts and empty PHP arrays as zero', async () => {
    const summary = { total: 3, byAction: { create: 3 }, byReason: [], removals: 0 };
    stubFetch(() => jsonResponse({ ...importSummary(), summary }));

    const result = await getImport('0123456789abcdef');

    expect(result.summary.byAction).toEqual({ create: 3, update: 0, unchanged: 0, skip: 0, conflict: 0 });
    expect(result.summary.byReason.bad_date).toBe(0);
  });

  it.each([[[]], [null]])('reads changes given as %j as no changes', async (changes) => {
    stubFetch(() =>
      jsonResponse({ total: 1, offset: 0, limit: 100, rows: [{ ...previewRow(), changes }] }),
    );

    const page = await getRows('0123456789abcdef', { action: '', reason: '', q: '', offset: 0, limit: 100 });

    expect(page.rows[0]?.changes).toEqual({});
  });

  it('returns the applied summary and run id', async () => {
    stubFetch(() =>
      jsonResponse({ importRunId: 7, appliedAt: '2026-12-15T00:10:00Z', summary: planSummary() }),
    );

    expect(await applyImport('0123456789abcdef', 'token')).toMatchObject({
      importRunId: 7,
      summary: { removals: 0 },
    });
  });
});
