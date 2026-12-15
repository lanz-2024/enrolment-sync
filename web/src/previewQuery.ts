import type { RowsQuery } from './api';

export function initialQuery(pageSize: number): RowsQuery {
  return { action: '', reason: '', q: '', offset: 0, limit: pageSize };
}

export type QueryAction =
  | { type: 'filter'; filter: Partial<Pick<RowsQuery, 'action' | 'reason' | 'q'>> }
  | { type: 'clear' }
  | { type: 'next' }
  | { type: 'previous' };

/** Filter and paging state. Changing a filter returns to the first page, because the old offset may be past the end. */
export function queryReducer(query: RowsQuery, action: QueryAction): RowsQuery {
  switch (action.type) {
    case 'filter':
      return { ...query, ...action.filter, offset: 0 };
    case 'clear':
      return initialQuery(query.limit);
    case 'next':
      return { ...query, offset: query.offset + query.limit };
    case 'previous':
      return { ...query, offset: Math.max(0, query.offset - query.limit) };
  }
}
