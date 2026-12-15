import { useEffect, useState } from 'react';
import { getRows, type RowsPage, type RowsQuery } from './api';

interface RowsState {
  page: RowsPage | null;
  error: string | null;
  loading: boolean;
}

/** Loads one page of preview rows. A newer query cancels the older one, so answers cannot arrive out of order. */
export function useRows(importId: string, query: RowsQuery): RowsState & { retry: () => void } {
  const [state, setState] = useState<RowsState>({ page: null, error: null, loading: true });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    setState((previous) => ({ ...previous, error: null, loading: true }));

    getRows(importId, query, controller.signal).then(
      (page) => {
        if (!controller.signal.aborted) setState({ page, error: null, loading: false });
      },
      (error: unknown) => {
        if (controller.signal.aborted) return;
        const message = error instanceof Error ? error.message : 'The rows could not be loaded.';
        setState({ page: null, error: message, loading: false });
      },
    );

    return () => controller.abort();
  }, [importId, query, attempt]);

  return { ...state, retry: () => setAttempt((count) => count + 1) };
}
