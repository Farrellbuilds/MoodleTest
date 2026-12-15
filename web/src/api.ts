import type { Action, Reason, RemovalsPage, RowsPage, Summary } from './types';

// Vite sends /api/... on to the PHP API (see vite.config.ts), so the browser talks to one address.
const BASE = '/api';

/** An error the API explained, with its HTTP status and its own message. */
export class ApiError extends Error {
  constructor(
    readonly status: number,
    message: string,
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

async function send<T>(path: string, init?: RequestInit): Promise<T> {
  const response = await fetch(BASE + path, init);
  const body: unknown = await response.json().catch(() => null);

  if (!response.ok) {
    const message =
      typeof body === 'object' && body !== null && 'error' in body && typeof body.error === 'string'
        ? body.error
        : `The server answered ${response.status} ${response.statusText}.`;
    throw new ApiError(response.status, message);
  }

  // The API is ours and its shapes are in types.ts, so the body is trusted here.
  return body as T;
}

export function uploadFile(file: File): Promise<Summary> {
  const form = new FormData();
  form.append('file', file);

  return send<Summary>('/imports', { method: 'POST', body: form });
}

export interface RowFilter {
  action: Action | '';
  reason: Reason | '';
  page: number;
}

export function rowsQuery(filter: RowFilter, perPage: number): string {
  const query = new URLSearchParams({ page: String(filter.page), per_page: String(perPage) });

  if (filter.action !== '') {
    query.set('action', filter.action);
  }

  if (filter.reason !== '') {
    query.set('reason', filter.reason);
  }

  return query.toString();
}

export function getRows(id: string, filter: RowFilter, perPage: number): Promise<RowsPage> {
  return send<RowsPage>(`/imports/${encodeURIComponent(id)}/rows?${rowsQuery(filter, perPage)}`);
}

export function getRemovals(id: string, page: number, perPage: number): Promise<RemovalsPage> {
  const query = new URLSearchParams({ page: String(page), per_page: String(perPage) });

  return send<RemovalsPage>(`/imports/${encodeURIComponent(id)}/removals?${query.toString()}`);
}

export function applyImport(id: string): Promise<Summary> {
  return send<Summary>(`/imports/${encodeURIComponent(id)}/apply`, { method: 'POST' });
}

export function rejectsUrl(id: string): string {
  return `${BASE}/imports/${encodeURIComponent(id)}/rejects.csv`;
}
