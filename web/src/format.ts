import type { Action, Changes, PlanSummary, Reason } from './api';

export const ACTION_LABELS: Record<Action, string> = {
  create: 'Create',
  update: 'Update',
  unchanged: 'Unchanged',
  skip: 'Skip',
  conflict: 'Conflict',
};

export const ACTION_MEANINGS: Record<Action, string> = {
  create: 'new enrolment will be added',
  update: 'stored enrolment will be changed',
  unchanged: 'already matches the file',
  skip: 'row will not be imported',
  conflict: 'rows contradict each other; none will be imported',
};

export const REASON_LABELS: Record<Reason, string> = {
  ok: 'OK',
  invalid_email: 'Invalid email',
  missing_field: 'Missing or invalid field',
  bad_date: 'Invalid date',
  ends_before_start: 'Ends before it starts',
  role_conflict_in_file: 'Conflicting roles in file',
  stale_source: 'Older than existing data',
  duplicate_in_file: 'Duplicate in file',
};

/** One `field: old -> new` string per changed field. */
export function formatChanges(changes: Changes): string[] {
  return Object.entries(changes).map(
    ([field, [before, after]]) => `${field}: ${formatValue(before)} -> ${formatValue(after)}`,
  );
}

function formatValue(value: string | null): string {
  return value === null || value === '' ? '(empty)' : value;
}

export function formatCount(count: number, singular: string, plural = `${singular}s`): string {
  return `${count.toLocaleString('en-NZ')} ${count === 1 ? singular : plural}`;
}

/** The writes an apply performs, in words; an empty list means there is nothing to write. */
export function describeWrites({ byAction, removals }: PlanSummary): string[] {
  const writes: [string, number][] = [
    ['Create', byAction.create],
    ['Update', byAction.update],
    ['Delete', removals],
  ];
  return writes
    .filter(([, count]) => count > 0)
    .map(([verb, count]) => `${verb} ${formatCount(count, 'enrolment')}`);
}

export function countRejected({ byAction }: PlanSummary): number {
  return byAction.skip + byAction.conflict;
}

export function formatDateTime(iso: string): string {
  const date = new Date(iso);
  return Number.isNaN(date.getTime())
    ? iso
    : date.toLocaleString('en-NZ', { dateStyle: 'medium', timeStyle: 'short' });
}
