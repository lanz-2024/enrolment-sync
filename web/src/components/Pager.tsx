import type { Page } from '../api';
import { formatCount } from '../format';

interface Props {
  label: string;
  page: Page<unknown> | null;
  loading: boolean;
  error: string | null;
  offset: number;
  limit: number;
  emptyText: string;
  onPrevious: () => void;
  onNext: () => void;
  onRetry: () => void;
}

/** Previous and Next buttons, the position in the list, and the load error if there is one. */
export function Pager({ label, page, loading, error, offset, limit, emptyText, ...on }: Props) {
  return (
    <>
      {error && (
        <p role="alert" className="notice notice-error">
          <strong>The rows could not be loaded.</strong> {error}{' '}
          <button type="button" className="secondary" onClick={on.onRetry}>
            Try again
          </button>
        </p>
      )}
      <nav className="pager" aria-label={label}>
        <button type="button" className="secondary" disabled={loading || offset === 0} onClick={on.onPrevious}>
          Previous
        </button>
        <span role="status">{loading ? 'Loading rows…' : page && describePage(page, emptyText)}</span>
        <button
          type="button"
          className="secondary"
          disabled={loading || !page || offset + limit >= page.total}
          onClick={on.onNext}
        >
          Next
        </button>
      </nav>
    </>
  );
}

function describePage({ total, offset, rows }: Page<unknown>, emptyText: string): string {
  if (rows.length === 0) return emptyText;
  return `Rows ${offset + 1} to ${offset + rows.length} of ${formatCount(total, 'row')}`;
}
