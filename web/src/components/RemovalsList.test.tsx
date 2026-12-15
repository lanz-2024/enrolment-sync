import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vitest';
import type { Removal } from '../api';
import { errorResponse, jsonResponse } from '../test/fixtures';
import { RemovalsList } from './RemovalsList';

const REMOVALS: Removal[] = Array.from({ length: 5 }, (_, index) => ({
  email: `gone${index + 1}@example.com`,
  courseCode: 'CS101',
  role: 'student',
  status: 'suspended',
  endsAt: '2026-11-11T04:00:00Z',
}));

const fetchMock = vi.fn<typeof fetch>();

beforeEach(() => {
  fetchMock.mockReset();
  fetchMock.mockImplementation(async (input) => {
    const { searchParams } = new URL(String(input), 'http://localhost');
    const offset = Number(searchParams.get('offset'));
    const limit = Number(searchParams.get('limit'));
    return jsonResponse({ total: 5, offset, limit, rows: REMOVALS.slice(offset, offset + limit) });
  });
  vi.stubGlobal('fetch', fetchMock);
});

function renderList() {
  render(<RemovalsList importId="0123456789abcdef" count={5} pageSize={3} />);
  return screen.getByText('Show the 5 enrolments that will be deleted');
}

it('loads the enrolments only once the list is opened', async () => {
  const user = userEvent.setup();
  const summary = renderList();
  expect(fetchMock).not.toHaveBeenCalled();

  await user.click(summary);

  const row = (await screen.findByText('gone1@example.com')).closest('tr') as HTMLElement;
  expect(within(row).getAllByRole('cell').map((cell) => cell.textContent)).toEqual([
    'gone1@example.com',
    'CS101',
    'student',
    'suspended',
  ]);
  expect(fetchMock.mock.calls.map(([input]) => input)).toEqual([
    '/api/imports/0123456789abcdef/removals?offset=0&limit=3',
  ]);
});

it('pages through all of them', async () => {
  const user = userEvent.setup();
  await user.click(renderList());
  expect(await screen.findByText('Rows 1 to 3 of 5 rows')).toBeInTheDocument();

  await user.click(screen.getByRole('button', { name: 'Next' }));

  expect(await screen.findByText('Rows 4 to 5 of 5 rows')).toBeInTheDocument();
  expect(screen.getByText('gone5@example.com')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Next' })).toBeDisabled();

  await user.click(screen.getByRole('button', { name: 'Previous' }));
  expect(await screen.findByText('gone1@example.com')).toBeInTheDocument();
});

it('offers a retry when the list cannot be loaded', async () => {
  const user = userEvent.setup();
  fetchMock.mockResolvedValueOnce(errorResponse(500, 'internal_error', 'Something broke.'));
  await user.click(renderList());
  expect(await screen.findByRole('alert')).toHaveTextContent('Something broke.');

  await user.click(screen.getByRole('button', { name: 'Try again' }));

  expect(await screen.findByText('gone1@example.com')).toBeInTheDocument();
});
