import { memo, useCallback, useEffect, useReducer, useState } from 'react';
import { type Action, ACTIONS, getRows, type PlanSummary, type PreviewRow, type Reason, REASONS } from '../api';
import { ACTION_LABELS, formatChanges, REASON_LABELS } from '../format';
import { initialQuery, queryReducer } from '../previewQuery';
import { usePage } from '../usePage';
import { ActionBadge } from './ActionBadge';
import { Pager } from './Pager';

const SEARCH_DELAY_MS = 300;

interface Props {
  importId: string;
  summary: PlanSummary;
  pageSize?: number;
}

export function RowsTable({ importId, summary, pageSize = 100 }: Props) {
  const [query, dispatch] = useReducer(queryReducer, pageSize, initialQuery);
  const [searchText, setSearchText] = useState('');
  const load = useCallback((signal: AbortSignal) => getRows(importId, query, signal), [importId, query]);
  const { page, error, loading, retry } = usePage(load);

  useEffect(() => {
    const q = searchText.trim();
    if (q === query.q) return;
    const timer = setTimeout(() => dispatch({ type: 'filter', filter: { q } }), SEARCH_DELAY_MS);
    return () => clearTimeout(timer);
  }, [searchText, query.q]);

  function clearFilters() {
    setSearchText('');
    dispatch({ type: 'clear' });
  }

  return (
    <div>
      <div className="filters" role="search" aria-label="Filter rows">
        <p>
          <label htmlFor="filter-action">Action</label>
          <select
            id="filter-action"
            value={query.action}
            onChange={(event) =>
              dispatch({ type: 'filter', filter: { action: event.target.value as Action | '' } })
            }
          >
            <option value="">All actions</option>
            {ACTIONS.map((action) => (
              <option key={action} value={action}>
                {ACTION_LABELS[action]} ({summary.byAction[action]})
              </option>
            ))}
          </select>
        </p>
        <p>
          <label htmlFor="filter-reason">Reason</label>
          <select
            id="filter-reason"
            value={query.reason}
            onChange={(event) =>
              dispatch({ type: 'filter', filter: { reason: event.target.value as Reason | '' } })
            }
          >
            <option value="">All reasons</option>
            {REASONS.map((reason) => (
              <option key={reason} value={reason}>
                {REASON_LABELS[reason]} ({summary.byReason[reason]})
              </option>
            ))}
          </select>
        </p>
        <p>
          <label htmlFor="filter-search">Search email, course or message</label>
          <input
            id="filter-search"
            type="search"
            value={searchText}
            onChange={(event) => setSearchText(event.target.value)}
          />
        </p>
        <button type="button" className="secondary" onClick={clearFilters}>
          Clear filters
        </button>
      </div>

      <Pager
        label="Row pages"
        page={page}
        loading={loading}
        error={error}
        offset={query.offset}
        limit={query.limit}
        emptyText="No rows match these filters."
        onPrevious={() => dispatch({ type: 'previous' })}
        onNext={() => dispatch({ type: 'next' })}
        onRetry={retry}
      />

      {page && page.rows.length > 0 && (
        <div className="table-scroll" role="region" aria-label="Rows, scrollable" tabIndex={0}>
          <table aria-busy={loading}>
            <caption>
              Changed dates under Details are in UTC, as stored. “File line” is the line to look for in a text
              editor.
            </caption>
            <thead>
              <tr>
                <th scope="col">Row</th>
                <th scope="col">File line</th>
                <th scope="col">Action</th>
                <th scope="col">Reason</th>
                <th scope="col">Details</th>
                <th scope="col">Email</th>
                <th scope="col">Course</th>
                <th scope="col">Role</th>
              </tr>
            </thead>
            <tbody>
              {page.rows.map((row) => (
                <Row key={row.line} row={row} />
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}

/** Memoised so that typing in the search box does not render the whole page of rows again. */
const Row = memo(function Row({ row }: { row: PreviewRow }) {
  const changes = formatChanges(row.changes);
  return (
    <tr>
      <td className="number">{row.line}</td>
      <td className="number">{row.fileLine}</td>
      <td>
        <ActionBadge action={row.action} />
      </td>
      <td>{REASON_LABELS[row.reason]}</td>
      <td>
        <div className="long-value details">
          {changes.length > 0 && (
            <ul className="changes">
              {changes.map((change) => (
                <li key={change}>{change}</li>
              ))}
            </ul>
          )}
          {row.message && <p>{row.message}</p>}
        </div>
      </td>
      <td>
        <div className="long-value email">{row.email}</div>
      </td>
      <td>
        <div className="long-value">{row.courseCode}</div>
      </td>
      <td>{row.role}</td>
    </tr>
  );
});
