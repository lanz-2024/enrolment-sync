import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { PreviewRow } from '../api';
import { errorResponse, jsonResponse, planSummary, previewRow } from '../test/fixtures';
import { RowsTable } from './RowsTable';

const IMPORT_ID = '0123456789abcdef';

/** 25 rows, three pages of ten, served the way the API documents it: filtered first, then cut to offset and limit. */
const ALL_ROWS: PreviewRow[] = Array.from({ length: 25 }, (_, index) => {
  const line = index + 1;
  return line > 22
    ? previewRow({
        line,
        fileLine: line + 1,
        action: 'skip',
        reason: 'invalid_email',
        email: `bad${line}`,
        message: `email "bad${line}" is not a valid address`,
      })
    : previewRow({ line, fileLine: line + 1, email: `user${line}@example.com` });
});

function serveRows(url: URL): Response {
  const params = url.searchParams;
  const offset = Number(params.get('offset'));
  const limit = Number(params.get('limit'));
  const matches = ALL_ROWS.filter(
    (row) =>
      (!params.get('action') || row.action === params.get('action')) &&
      (!params.get('reason') || row.reason === params.get('reason')) &&
      (row.email ?? '').includes(params.get('q') ?? ''),
  );
  return jsonResponse({ total: matches.length, offset, limit, rows: matches.slice(offset, offset + limit) });
}

const fetchMock = vi.fn<typeof fetch>();

function requestedParams(): URLSearchParams[] {
  return fetchMock.mock.calls.map(([input]) => new URL(String(input), 'http://localhost').searchParams);
}

beforeEach(() => {
  fetchMock.mockReset();
  fetchMock.mockImplementation(async (input) => serveRows(new URL(String(input), 'http://localhost')));
  vi.stubGlobal('fetch', fetchMock);
});

describe('paging', () => {
  it('moves between pages and stops at both ends', async () => {
    const user = userEvent.setup();
    render(<RowsTable importId={IMPORT_ID} summary={planSummary()} pageSize={10} />);

    expect(await screen.findByText('Rows 1 to 10 of 25 rows')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Previous' })).toBeDisabled();

    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByText('Rows 11 to 20 of 25 rows')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByText('Rows 21 to 25 of 25 rows')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Next' })).toBeDisabled();

    await user.click(screen.getByRole('button', { name: 'Previous' }));
    expect(await screen.findByText('Rows 11 to 20 of 25 rows')).toBeInTheDocument();
  });
});

describe('filters', () => {
  it('returns to the first page when a filter changes', async () => {
    const user = userEvent.setup();
    render(<RowsTable importId={IMPORT_ID} summary={planSummary()} pageSize={10} />);
    await screen.findByText('Rows 1 to 10 of 25 rows');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    await screen.findByText('Rows 11 to 20 of 25 rows');

    await user.selectOptions(screen.getByLabelText('Action'), 'skip');

    expect(await screen.findByText('Rows 1 to 3 of 3 rows')).toBeInTheDocument();
    expect(screen.getByText('email "bad23" is not a valid address')).toBeInTheDocument();
  });

  it('combines filters, and clears them all at once', async () => {
    const user = userEvent.setup();
    render(<RowsTable importId={IMPORT_ID} summary={planSummary()} pageSize={10} />);
    await screen.findByText('Rows 1 to 10 of 25 rows');

    await user.selectOptions(screen.getByLabelText('Reason'), 'invalid_email');
    await user.type(screen.getByLabelText(/^Search/), 'bad25');
    expect(await screen.findByText('Rows 1 to 1 of 1 row')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Clear filters' }));
    expect(await screen.findByText('Rows 1 to 10 of 25 rows')).toBeInTheDocument();
    expect(screen.getByLabelText(/^Search/)).toHaveValue('');
    expect(screen.getByLabelText('Reason')).toHaveValue('');
  });

  it('sends one request for a typed search, not one per key', async () => {
    render(<RowsTable importId={IMPORT_ID} summary={planSummary()} pageSize={10} />);
    await screen.findByText('Rows 1 to 10 of 25 rows');

    const search = screen.getByLabelText(/^Search/);
    for (const value of ['u', 'us', 'use', 'user', 'user2']) {
      fireEvent.change(search, { target: { value } });
    }
    await screen.findByText('Rows 1 to 4 of 4 rows');

    expect(requestedParams().map((params) => params.get('q'))).toEqual([null, 'user2']);
  });

  it('says so when nothing matches', async () => {
    const user = userEvent.setup();
    render(<RowsTable importId={IMPORT_ID} summary={planSummary()} pageSize={10} />);
    await screen.findByText('Rows 1 to 10 of 25 rows');

    await user.selectOptions(screen.getByLabelText('Action'), 'conflict');

    expect(await screen.findByText('No rows match these filters.')).toBeInTheDocument();
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
  });

  it('ignores a slow answer to a filter that has since changed', async () => {
    const user = userEvent.setup();
    let answerSkip: (response: Response) => void = () => {};
    fetchMock.mockImplementation((input) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.searchParams.get('action') === 'skip') {
        return new Promise((resolve) => {
          answerSkip = resolve;
        });
      }
      return Promise.resolve(serveRows(url));
    });
    render(<RowsTable importId={IMPORT_ID} summary={planSummary()} pageSize={10} />);
    await screen.findByText('Rows 1 to 10 of 25 rows');

    await user.selectOptions(screen.getByLabelText('Action'), 'skip');
    await user.selectOptions(screen.getByLabelText('Action'), 'create');
    await screen.findByText('Rows 1 to 10 of 22 rows');
    answerSkip(serveRows(new URL('http://localhost/?action=skip&offset=0&limit=10')));

    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(screen.getByText('Rows 1 to 10 of 22 rows')).toBeInTheDocument();
  });
});

it('shows what changes on an updated row, then the message, right after the reason', async () => {
  fetchMock.mockResolvedValue(
    jsonResponse({
      total: 1,
      offset: 0,
      limit: 10,
      rows: [
        previewRow({
          action: 'update',
          changes: { role: ['student', 'teacher'] },
          message: 'name kept from a newer row',
        }),
      ],
    }),
  );
  render(<RowsTable importId={IMPORT_ID} summary={planSummary()} pageSize={10} />);

  const change = await screen.findByText('role: student -> teacher');
  const message = screen.getByText('name kept from a newer row');
  expect(change.compareDocumentPosition(message)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);

  const headers = screen.getAllByRole('columnheader').map((header) => header.textContent);
  expect(headers).toEqual([
    'Row',
    'File line',
    'Action',
    'Reason',
    'Details',
    'Email',
    'Course',
    'Role',
  ]);
  const details = screen.getAllByRole('cell')[headers.indexOf('Details')];
  expect(details).toContainElement(change);
  expect(details).toContainElement(message);
});

it('offers a retry when the rows cannot be loaded', async () => {
  const user = userEvent.setup();
  fetchMock.mockResolvedValueOnce(errorResponse(500, 'internal_error', 'Something broke.'));
  render(<RowsTable importId={IMPORT_ID} summary={planSummary()} pageSize={10} />);

  expect(await screen.findByRole('alert')).toHaveTextContent('Something broke.');
  await user.click(screen.getByRole('button', { name: 'Try again' }));

  await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument());
  expect(await screen.findByText('Rows 1 to 10 of 25 rows')).toBeInTheDocument();
});
