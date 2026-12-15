import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { App } from './App';
import type { ImportSummary } from './api';
import { errorResponse, importSummary, jsonResponse, planSummary, previewRow } from './test/fixtures';

type Responder = () => Response | Promise<Response>;

/** Answers for "METHOD /path"; a test replaces the ones it cares about. */
let routes: Record<string, Responder>;
const fetchMock = vi.fn<typeof fetch>(async (input, init) => {
  const { pathname } = new URL(String(input), 'http://localhost');
  const key = `${init?.method ?? 'GET'} ${pathname}`;
  const respond = routes[key];
  if (!respond) throw new Error(`Unexpected request: ${key}`);
  return respond();
});

const IMPORT_PATH = '/api/imports/0123456789abcdef';
const APPLY = `POST ${IMPORT_PATH}/apply`;
const applied = { importRunId: 42, appliedAt: '2026-12-15T00:10:00Z', summary: planSummary({ removals: 3 }) };

beforeEach(() => {
  fetchMock.mockClear();
  vi.stubGlobal('fetch', fetchMock);
  routes = {
    'GET /api/health': () => jsonResponse({ status: 'ok', database: true }),
    'POST /api/imports': () => jsonResponse(importSummary(), 201),
    [`GET ${IMPORT_PATH}/rows`]: () =>
      jsonResponse({ total: 1, offset: 0, limit: 100, rows: [previewRow()] }),
    [APPLY]: () => jsonResponse(applied),
  };
});

function servePreview(overrides: Partial<ImportSummary>) {
  routes['POST /api/imports'] = () => jsonResponse(importSummary(overrides), 201);
}

function callsTo(method: string, pathname: string) {
  return fetchMock.mock.calls.filter(
    ([input, init]) => String(input) === pathname && (init?.method ?? 'GET') === method,
  );
}

async function uploadFile() {
  const user = userEvent.setup();
  render(<App />);
  await user.upload(screen.getByLabelText('Enrolments CSV file'), new File(['email\n'], 'enrolments.csv'));
  await user.click(screen.getByRole('button', { name: 'Preview import' }));
  return user;
}

async function uploadAndApply() {
  const user = await uploadFile();
  await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
  await user.click(screen.getByRole('button', { name: /^Apply (now|and delete)/ }));
  return user;
}

describe('preview', () => {
  it('warns about deletions and links to the rejects', async () => {
    servePreview({ summary: planSummary({ removals: 3 }) });
    await uploadFile();

    expect(await screen.findByText('Warning: 3 stored enrolments will be deleted')).toBeInTheDocument();
    expect(screen.getByText('Show the 3 enrolments that will be deleted')).toBeInTheDocument();

    expect(screen.getByRole('link', { name: 'Download rejects.csv' })).toHaveAttribute(
      'href',
      `${IMPORT_PATH}/rejects.csv`,
    );
  });

  it('shows every warning about the file above the summary', async () => {
    const warnings = ['the file has no valid rows', '2 rows have no usable email address'];
    servePreview({ warnings });
    await uploadFile();

    const alert = await screen.findByRole('alert');
    expect(Array.from(alert.children, (line) => line.textContent)).toEqual([
      'Warning: the file has no valid rows',
      'Warning: 2 rows have no usable email address',
    ]);
    const [summary] = screen.getAllByRole('table');
    expect(alert.compareDocumentPosition(summary!)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
  });

  it('shows no alert when there is nothing to warn about', async () => {
    await uploadFile();

    expect(await screen.findByRole('button', { name: 'Apply import…' })).toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('shows why a file was refused, and lets the user try again', async () => {
    routes['POST /api/imports'] = () =>
      errorResponse(422, 'csv_format', 'The file has no course_code column.');
    await uploadFile();

    expect(await screen.findByRole('alert')).toHaveTextContent('The file has no course_code column.');
    expect(screen.getByRole('button', { name: 'Preview import' })).toBeEnabled();
  });

  it('offers no apply button when nothing would change', async () => {
    const byAction = { create: 0, update: 0, unchanged: 36, skip: 0, conflict: 0 };
    servePreview({ summary: planSummary({ byAction }) });
    await uploadFile();

    expect(await screen.findByText('Nothing to apply.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Apply import…' })).not.toBeInTheDocument();
  });
});

describe('apply', () => {
  it('writes only after a confirmation that restates the writes', async () => {
    servePreview({ summary: planSummary({ removals: 3 }) });
    const user = await uploadFile();

    await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
    const confirmation = screen.getByRole('group', { name: 'Apply this import?' });
    expect(within(confirmation).getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      'Create 200 enrolments',
      'Update 10 enrolments',
      'Delete 3 enrolments',
    ]);
    expect(callsTo('POST', `${IMPORT_PATH}/apply`)).toHaveLength(0);

    await user.click(screen.getByRole('button', { name: 'Apply and delete 3 enrolments' }));

    expect(await screen.findByText('#42')).toBeInTheDocument();
    const [call] = callsTo('POST', `${IMPORT_PATH}/apply`);
    expect(call?.[1]?.body).toBe(JSON.stringify({ token: importSummary().token }));
  });

  it('does not write when the confirmation is cancelled', async () => {
    const user = await uploadFile();

    await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
    await user.click(screen.getByRole('button', { name: 'Cancel' }));

    expect(screen.getByRole('button', { name: 'Apply import…' })).toBeInTheDocument();
    expect(callsTo('POST', `${IMPORT_PATH}/apply`)).toHaveLength(0);
  });

  it.each([
    ['the data changed since the preview', 409, 'plan_changed', /stored data changed/],
    ['the token expired', 403, 'token_expired', /preview has expired/],
  ])('asks for a new preview when %s', async (_name, status, code, title) => {
    routes[APPLY] = () => errorResponse(status, code, 'Details from the server.');
    const user = await uploadAndApply();

    expect(await screen.findByRole('alert')).toHaveTextContent(title);
    expect(screen.queryByRole('button', { name: 'Apply import…' })).not.toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /new preview/ }));

    expect(await screen.findByRole('button', { name: 'Apply import…' })).toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(callsTo('POST', '/api/imports')).toHaveLength(2);
  });

  it('can be tried again when another import holds the lock', async () => {
    routes[APPLY] = () => errorResponse(423, 'import_locked', 'Another import is running.');
    const user = await uploadAndApply();
    expect(await screen.findByRole('alert')).toHaveTextContent(/Another import is running/);

    routes[APPLY] = () => jsonResponse(applied);
    await user.click(screen.getByRole('button', { name: 'Apply import…' }));
    await user.click(screen.getByRole('button', { name: 'Apply now' }));

    expect(await screen.findByText('#42')).toBeInTheDocument();
  });

  it('shows the recorded result when the import was already applied', async () => {
    routes[APPLY] = () => errorResponse(409, 'already_applied', 'This import was already applied.');
    routes[`GET ${IMPORT_PATH}`] = () => jsonResponse(importSummary({ applied }));
    await uploadAndApply();

    expect(await screen.findByText('#42')).toBeInTheDocument();
  });

  it('lets the user check the outcome when the connection drops during apply', async () => {
    routes[APPLY] = () => Promise.reject(new TypeError('Failed to fetch'));
    routes[`GET ${IMPORT_PATH}`] = () => jsonResponse(importSummary({ applied }));
    const user = await uploadAndApply();

    expect(await screen.findByRole('alert')).toHaveTextContent(/could not confirm/);
    await user.click(screen.getByRole('button', { name: 'Check whether it was applied' }));

    expect(await screen.findByText('#42')).toBeInTheDocument();
  });
});

it('says up front when the database is unreachable', async () => {
  routes['GET /api/health'] = () => jsonResponse({ status: 'ok', database: false });
  render(<App />);

  expect(await screen.findByRole('alert')).toHaveTextContent('cannot reach the database');
});

it('says that the API is not running when the dev proxy cannot reach it', async () => {
  routes['GET /api/health'] = () => new Response('', { status: 502 });
  render(<App />);

  expect(await screen.findByRole('alert')).toHaveTextContent('Check that the API is running.');
});
