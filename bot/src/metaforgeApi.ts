import crypto from 'node:crypto';
import type { MetaForgeTarget } from './config.js';

export type Payload = Record<string, unknown>;

const TIMEOUT_MS = 10_000;

/** `status` is 0 when no answer came. */
export class MetaForgeApiError extends Error {
  constructor(
    readonly status: number,
    message: string,
    readonly retryAfterMs: number | null = null,
  ) {
    super(message);
    this.name = 'MetaForgeApiError';
  }

  /** Whether the same request can succeed later. Any other answer stays what it is until somebody changes a setting. */
  get isTemporary(): boolean {
    return this.status === 0 || this.status === 408 || this.status === 429 || this.status >= 500;
  }
}

export function sign(secret: string, timestamp: string, body: string): string {
  return crypto.createHmac('sha256', secret).update(`${timestamp}.${body}`).digest('hex');
}

/**
 * Every call signs a new body, also when it repeats an earlier one: MetaForger accepts each signature once.
 */
export async function postSigned<T>(
  target: MetaForgeTarget,
  path: string,
  payload: Payload,
  timeoutMs: number = TIMEOUT_MS,
): Promise<T> {
  const body = JSON.stringify({ ...payload, request_id: crypto.randomUUID() });
  const timestamp = Math.floor(Date.now() / 1000).toString();

  let response: Response;
  let text: string;
  try {
    response = await fetch(`${target.baseUrl}${path}`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Discord-Bot-Timestamp': timestamp,
        'X-Discord-Bot-Signature': sign(target.secret, timestamp, body),
      },
      body,
      // Following one would turn the POST into a GET, or take the signed body to another host.
      redirect: 'manual',
      signal: AbortSignal.timeout(timeoutMs),
    });
    text = await response.text();
  } catch (error) {
    throw new MetaForgeApiError(0, `No answer from MetaForger: ${describe(error)}`);
  }

  if (response.status >= 300 && response.status < 400) {
    throw new MetaForgeApiError(
      response.status,
      'MetaForger redirects this address: set METAFORGE_WEBHOOK_URL to the final one (https, with or without www).',
    );
  }

  if (!response.ok) {
    throw new MetaForgeApiError(
      response.status,
      `MetaForger answered ${response.status}: ${text.replace(/\s+/g, ' ').slice(0, 200)}`,
      retryAfter(response.headers.get('Retry-After')),
    );
  }

  try {
    return JSON.parse(text) as T;
  } catch {
    throw new MetaForgeApiError(response.status, 'MetaForger did not answer with JSON: check METAFORGE_WEBHOOK_URL.');
  }
}

function retryAfter(header: string | null): number | null {
  const seconds = Number(header);

  return header !== null && Number.isFinite(seconds) && seconds >= 0 ? seconds * 1000 : null;
}

function describe(error: unknown): string {
  if (!(error instanceof Error)) {
    return String(error);
  }

  return error.cause instanceof Error ? `${error.message} (${error.cause.message})` : error.message;
}
