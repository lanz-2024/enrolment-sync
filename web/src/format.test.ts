import { describe, expect, it } from 'vitest';
import { countRejected, describeWrites, formatChanges } from './format';
import { planSummary } from './test/fixtures';

describe('formatChanges', () => {
  it('renders each changed field as old -> new', () => {
    expect(
      formatChanges({
        role: ['student', 'teacher'],
        ends_at: ['2026-11-11T04:00:00+00:00', '2026-12-11T04:00:00+00:00'],
      }),
    ).toEqual([
      'role: student -> teacher',
      'ends_at: 2026-11-11T04:00:00+00:00 -> 2026-12-11T04:00:00+00:00',
    ]);
  });

  it('makes an empty side visible', () => {
    expect(formatChanges({ last_name: [null, 'Doe'], first_name: ['Jane', ''] })).toEqual([
      'last_name: (empty) -> Doe',
      'first_name: Jane -> (empty)',
    ]);
  });

  it('returns nothing when there are no changes', () => {
    expect(formatChanges({})).toEqual([]);
  });
});

describe('describeWrites', () => {
  it('lists creates, updates and deletions with their counts', () => {
    const byAction = { create: 1200, update: 1, unchanged: 5, skip: 2, conflict: 0 };

    expect(describeWrites(planSummary({ byAction, removals: 3 }))).toEqual([
      'Create 1,200 enrolments',
      'Update 1 enrolment',
      'Delete 3 enrolments',
    ]);
  });

  it('is empty when the database already matches the file', () => {
    const byAction = { create: 0, update: 0, unchanged: 5, skip: 2, conflict: 0 };

    expect(describeWrites(planSummary({ byAction }))).toEqual([]);
  });
});

it('counts skipped and conflicting rows as rejected', () => {
  expect(countRejected(planSummary())).toBe(10);
});
