import type { ImportSummary, PlanSummary, PreviewRow } from '../api';

export function planSummary(overrides: Partial<PlanSummary> = {}): PlanSummary {
  return {
    total: 250,
    byAction: { create: 200, update: 10, unchanged: 30, skip: 8, conflict: 2 },
    byReason: {
      ok: 240,
      invalid_email: 5,
      missing_field: 3,
      bad_date: 0,
      ends_before_start: 0,
      role_conflict_in_file: 2,
      stale_source: 0,
      duplicate_in_file: 0,
    },
    removals: 0,
    ...overrides,
  };
}

export function importSummary(overrides: Partial<ImportSummary> = {}): ImportSummary {
  return {
    id: '0123456789abcdef',
    fileName: 'enrolments.csv',
    sha256: 'f'.repeat(64),
    createdAt: '2026-12-15T00:00:00Z',
    keepMissing: false,
    summary: planSummary(),
    token: 'v1.1.signature',
    tokenExpiresAt: '2026-12-15T01:00:00Z',
    warnings: [],
    applied: null,
    ...overrides,
  };
}

export function previewRow(overrides: Partial<PreviewRow> = {}): PreviewRow {
  return {
    line: 1,
    fileLine: 2,
    action: 'create',
    reason: 'ok',
    message: null,
    email: 'user1@example.com',
    courseCode: 'PHY210',
    role: 'student',
    changes: {},
    ...overrides,
  };
}

export function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

export function errorResponse(status: number, code: string, message: string): Response {
  return jsonResponse({ error: { code, message } }, status);
}
