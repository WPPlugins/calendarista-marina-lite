/**
 * REST client. Every request carries the nonce; every non-2xx response is
 * raised as an ApiError with the WP_Error message and the quote engine's
 * machine `reason` (when present) so screens can branch on it.
 */

export interface BootConfig {
  restUrl: string;
  nonce: string;
  version: string;
  wpVersion: string;
  phpVersion: string;
  rootId: string;
  siteName: string;
  berthLabel: string;
  isMainAdmin: boolean;
  dateFormat: string;
  /** Guest preview base URL (nonce included); empty when not allowed. */
  previewUrl: string;
}

declare global {
  interface Window {
    calendaristaMarina?: BootConfig;
    wp?: { i18n?: unknown };
  }
}

export function bootConfig(): BootConfig {
  const config = window.calendaristaMarina;
  if (!config) {
    throw new Error('calendaristaMarina boot config missing');
  }
  return config;
}

export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly reason: string;

  constructor(status: number, code: string, message: string, reason: string) {
    super(message);
    this.status = status;
    this.code = code;
    this.reason = reason;
  }
}

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  const config = bootConfig();
  const response = await fetch(config.restUrl + path.replace(/^\//, ''), {
    method,
    headers: {
      'X-WP-Nonce': config.nonce,
      ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
    },
    credentials: 'same-origin',
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });

  const text = await response.text();
  const data: unknown = text === '' ? null : JSON.parse(text);

  if (!response.ok) {
    const err = (data ?? {}) as { code?: string; message?: string; data?: { reason?: string } };
    throw new ApiError(
      response.status,
      err.code ?? 'unknown',
      err.message ?? `Request failed (${response.status})`,
      err.data?.reason ?? '',
    );
  }
  return data as T;
}

export const api = {
  get: <T>(path: string) => request<T>('GET', path),
  post: <T>(path: string, body: unknown) => request<T>('POST', path, body),
  put: <T>(path: string, body: unknown) => request<T>('PUT', path, body),
  del: <T>(path: string) => request<T>('DELETE', path),
};

export function qs(params: Record<string, string | number | undefined | null>): string {
  const parts = Object.entries(params)
    .filter(([, value]) => value !== undefined && value !== null && value !== '')
    .map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(String(value))}`);
  return parts.length > 0 ? `?${parts.join('&')}` : '';
}
