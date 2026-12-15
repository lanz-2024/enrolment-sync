import { useCallback, useState } from 'react';
import { getRemovals } from '../api';
import { formatCount } from '../format';
import { usePage } from '../usePage';
import { Pager } from './Pager';

interface Props {
  importId: string;
  count: number;
  pageSize?: number;
}

/** The enrolments an apply would delete. They are only requested once the list is opened. */
export function RemovalsList({ importId, count, pageSize = 100 }: Props) {
  const [opened, setOpened] = useState(false);

  return (
    <details onToggle={(event) => event.currentTarget.open && setOpened(true)}>
      <summary>Show the {formatCount(count, 'enrolment')} that will be deleted</summary>
      {opened && <RemovalsTable importId={importId} pageSize={pageSize} />}
    </details>
  );
}

function RemovalsTable({ importId, pageSize }: { importId: string; pageSize: number }) {
  const [offset, setOffset] = useState(0);
  const load = useCallback(
    (signal: AbortSignal) => getRemovals(importId, { offset, limit: pageSize }, signal),
    [importId, offset, pageSize],
  );
  const { page, error, loading, retry } = usePage(load);

  return (
    <>
      <Pager
        label="Deletion pages"
        page={page}
        loading={loading}
        error={error}
        offset={offset}
        limit={pageSize}
        emptyText="No enrolments are listed."
        onPrevious={() => setOffset(Math.max(0, offset - pageSize))}
        onNext={() => setOffset(offset + pageSize)}
        onRetry={retry}
      />
      {page && page.rows.length > 0 && (
        <div className="table-scroll" role="region" aria-label="Enrolments to delete, scrollable" tabIndex={0}>
          <table aria-busy={loading}>
            <caption>Stored enrolments that are not in this file</caption>
            <thead>
              <tr>
                <th scope="col">Email</th>
                <th scope="col">Course</th>
                <th scope="col">Role</th>
                <th scope="col">Status</th>
              </tr>
            </thead>
            <tbody>
              {page.rows.map((row) => (
                <tr key={`${row.email} ${row.courseCode}`}>
                  <td>{row.email}</td>
                  <td>{row.courseCode}</td>
                  <td>{row.role}</td>
                  <td>{row.status}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
