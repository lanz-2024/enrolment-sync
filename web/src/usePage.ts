import { useEffect, useState } from 'react';
import type { Page } from './api';

interface PageState<T> {
  page: Page<T> | null;
  error: string | null;
  loading: boolean;
}

/**
 * Loads one page of rows whenever `load` changes, so callers must memoise it with useCallback.
 * A newer load cancels the older one, so answers cannot arrive out of order.
 */
export function usePage<T>(load: (signal: AbortSignal) => Promise<Page<T>>): PageState<T> & { retry: () => void } {
  const [state, setState] = useState<PageState<T>>({ page: null, error: null, loading: true });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    setState((previous) => ({ ...previous, error: null, loading: true }));

    load(controller.signal).then(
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
  }, [load, attempt]);

  return { ...state, retry: () => setAttempt((count) => count + 1) };
}
