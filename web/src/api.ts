/** Typed client for the import API. Every failure surfaces as an ApiError. */

export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const;
export type Action = (typeof ACTIONS)[number];

export const REASONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
] as const;
export type Reason = (typeof REASONS)[number];

/** Field name to [stored value, value from the file]. */
export type Changes = Record<string, [string | null, string | null]>;

export interface PlanSummary {
  total: number;
  byAction: Record<Action, number>;
  byReason: Record<Reason, number>;
  removals: number;
}

export interface ApplyResult {
  importRunId: number;
  appliedAt: string;
  summary: PlanSummary;
}

export interface ImportSummary {
  id: string;
  fileName: string;
  sha256: string;
  createdAt: string;
  keepMissing: boolean;
  summary: PlanSummary;
  /** What to know about the file before applying it; empty when there is nothing to say. */
  warnings: string[];
  token: string;
  tokenExpiresAt: string;
  applied: ApplyResult | null;
}

export interface PreviewRow {
  line: number;
  fileLine: number;
  action: Action;
  reason: Reason;
  message: string | null;
  email: string | null;
  courseCode: string | null;
  role: string | null;
  changes: Changes;
}

export interface RowsQuery {
  action: Action | '';
  reason: Reason | '';
  q: string;
  offset: number;
  limit: number;
}

/** A stored enrolment that is not in the file and will be deleted when the import is applied. */
export interface Removal {
  email: string;
  courseCode: string;
  role: string;
  status: string;
  endsAt: string;
}

export interface Page<T> {
  total: number;
  offset: number;
  limit: number;
  rows: T[];
}

export interface Health {
  status: string;
  database: boolean;
}

/** `status` is the HTTP status, or 0 when no response arrived at all. */
export class ApiError extends Error {
  readonly status: number;
  readonly code: string;

  constructor(status: number, code: string, message: string) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
  }
}

export function getHealth(): Promise<Health> {
  return request<Health>('/api/health');
}

export async function createImport(file: File, keepMissing: boolean): Promise<ImportSummary> {
  const body = new FormData();
  body.append('file', file);
  if (keepMissing) {
    body.append('keepMissing', '1');
  }
  return toImportSummary(await request<WireImport>('/api/imports', { method: 'POST', body }));
}

export async function getImport(id: string): Promise<ImportSummary> {
  return toImportSummary(await request<WireImport>(importPath(id)));
}

export async function getRows(
  id: string,
  query: RowsQuery,
  signal?: AbortSignal,
): Promise<Page<PreviewRow>> {
  const params = new URLSearchParams();
  if (query.action) params.set('action', query.action);
  if (query.reason) params.set('reason', query.reason);
  if (query.q) params.set('q', query.q);
  params.set('offset', String(query.offset));
  params.set('limit', String(query.limit));

  const page = await request<WireRowsPage>(
    `${importPath(id)}/rows?${params}`,
    signal ? { signal } : {},
  );
  return { ...page, rows: page.rows.map((row) => ({ ...row, changes: toChanges(row.changes) })) };
}

export function getRemovals(
  id: string,
  { offset, limit }: { offset: number; limit: number },
  signal?: AbortSignal,
): Promise<Page<Removal>> {
  return request<Page<Removal>>(
    `${importPath(id)}/removals?offset=${offset}&limit=${limit}`,
    signal ? { signal } : {},
  );
}

export async function applyImport(id: string, token: string): Promise<ApplyResult> {
  const result = await request<WireApplyResult>(`${importPath(id)}/apply`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token }),
  });
  return toApplyResult(result);
}

export function rejectsUrl(id: string): string {
  return `${importPath(id)}/rejects.csv`;
}

function importPath(id: string): string {
  return `/api/imports/${encodeURIComponent(id)}`;
}

async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
  let response: Response;
  let text: string;
  try {
    response = await fetch(path, init);
    text = await response.text();
  } catch (error) {
    // An aborted request is a cancellation by the caller, not a failure to report.
    if (init.signal?.aborted) throw error;
    throw new ApiError(0, 'network_error', 'Could not reach the server. Check that the API is running.');
  }

  const body = parseJson(text);
  if (!response.ok) {
    throw toApiError(response.status, body);
  }
  if (body === undefined) {
    throw new ApiError(response.status, 'invalid_response', 'The server sent a response that is not JSON.');
  }
  return body as T;
}

function parseJson(text: string): unknown {
  try {
    return JSON.parse(text);
  } catch {
    return undefined;
  }
}

/** Proxies and PHP fatals answer with HTML or nothing, so the documented error shape is not guaranteed. */
function toApiError(status: number, body: unknown): ApiError {
  const error = isRecord(body) && isRecord(body.error) ? body.error : {};
  return new ApiError(
    status,
    typeof error.code === 'string' ? error.code : 'http_error',
    typeof error.message === 'string' ? error.message : fallbackMessage(status),
  );
}

function fallbackMessage(status: number): string {
  // A proxy in front of the API answers 502 to 504 when the API itself is down.
  const hint = status >= 502 && status <= 504 ? ' Check that the API is running.' : '';
  return `The server answered with HTTP ${status}.${hint}`;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

// PHP encodes an empty map as [] rather than {}, and counts of zero may be left out.
// The Wire* types describe that; the functions below give the UI one predictable shape.

type WireCounts<K extends string> = Partial<Record<K, number>> | never[];

interface WireSummary {
  total: number;
  byAction: WireCounts<Action>;
  byReason: WireCounts<Reason>;
  removals: number;
}

type WireApplyResult = Omit<ApplyResult, 'summary'> & { summary: WireSummary };

type WireImport = Omit<ImportSummary, 'summary' | 'applied'> & {
  summary: WireSummary;
  applied?: WireApplyResult | null;
};

type WireRowsPage = Page<Omit<PreviewRow, 'changes'> & { changes?: Changes | never[] | null }>;

function toImportSummary(wire: WireImport): ImportSummary {
  return {
    ...wire,
    summary: toPlanSummary(wire.summary),
    applied: wire.applied ? toApplyResult(wire.applied) : null,
  };
}

function toApplyResult(wire: WireApplyResult): ApplyResult {
  return { ...wire, summary: toPlanSummary(wire.summary) };
}

function toPlanSummary(wire: WireSummary): PlanSummary {
  return {
    total: wire.total,
    byAction: toCounts(ACTIONS, wire.byAction),
    byReason: toCounts(REASONS, wire.byReason),
    removals: wire.removals,
  };
}

function toCounts<K extends string>(keys: readonly K[], wire: WireCounts<K>): Record<K, number> {
  const counts: Partial<Record<K, number>> = Array.isArray(wire) ? {} : wire;
  return Object.fromEntries(keys.map((key) => [key, counts[key] ?? 0])) as Record<K, number>;
}

function toChanges(wire: Changes | never[] | null | undefined): Changes {
  return wire && !Array.isArray(wire) ? wire : {};
}
