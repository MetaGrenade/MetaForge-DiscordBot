import crypto from 'node:crypto';
import { MetaForgeApiError, type Payload } from './metaforgeApi.js';

export type MetaForgeEvent = {
  type: string;
  /** The same on every attempt, so MetaForger handles an event once although it may arrive twice. */
  event_id: string;
  /** When it happened, in milliseconds. It may arrive much later. */
  occurred_at: number;
  payload: Payload;
};

type Item = { event: MetaForgeEvent; attempts: number };
type Lane = { items: Item[]; sending: boolean; timer: NodeJS.Timeout | null };

export type EventQueueOptions = {
  send: (event: MetaForgeEvent) => Promise<unknown>;
  log?: (message: string) => void;
  concurrency?: number;
  maxQueued?: number;
  maxAgeMs?: number;
  baseDelayMs?: number;
  maxDelayMs?: number;
};

/**
 * Delivers events to MetaForger, and keeps them while it cannot be reached. Events with the same key (one member) arrive in the
 * order in which they happened; different members do not wait for each other.
 *
 * It lives in memory: what is still waiting when the process ends is lost.
 */
export class EventQueue {
  private readonly lanes = new Map<string, Lane>();
  private readonly options: Required<EventQueueOptions>;
  private idleWaiters: Array<() => void> = [];
  private sending = 0;
  private queued = 0;
  private closed = false;

  constructor(options: EventQueueOptions) {
    this.options = {
      log: (message) => console.error(message),
      concurrency: 5,
      maxQueued: 10_000,
      // MetaForger remembers an event_id for an hour.
      maxAgeMs: 45 * 60_000,
      baseDelayMs: 1_000,
      maxDelayMs: 60_000,
      ...options,
    };
  }

  get size(): number {
    return this.queued;
  }

  push(key: string, type: string, payload: Payload): boolean {
    if (this.closed || this.queued >= this.options.maxQueued) {
      this.options.log(`Dropped ${type} (${key}): ${this.closed ? 'the bot is stopping' : 'too many events are waiting'}.`);
      return false;
    }

    const lane = this.lanes.get(key) ?? { items: [], sending: false, timer: null };
    lane.items.push({
      event: { type, event_id: crypto.randomUUID(), occurred_at: Date.now(), payload },
      attempts: 0,
    });
    this.lanes.set(key, lane);
    this.queued++;
    this.pump();

    return true;
  }

  /** Accepts nothing more, tries what is waiting once more, and returns the number of events that stay undelivered. */
  async close(timeoutMs: number): Promise<number> {
    this.closed = true;
    for (const lane of this.lanes.values()) {
      this.clearTimer(lane);
    }
    this.pump();

    if (this.queued > 0) {
      await new Promise<void>((resolve) => {
        const timer = setTimeout(resolve, timeoutMs);
        this.idleWaiters.push(() => {
          clearTimeout(timer);
          resolve();
        });
      });
    }

    for (const lane of this.lanes.values()) {
      this.clearTimer(lane);
    }

    return this.queued;
  }

  private pump(): void {
    for (const [key, lane] of this.lanes) {
      if (this.sending >= this.options.concurrency) {
        return;
      }
      if (!lane.sending && lane.timer === null) {
        void this.deliver(key, lane);
      }
    }
  }

  private async deliver(key: string, lane: Lane): Promise<void> {
    const item = lane.items[0];
    if (item === undefined) {
      return;
    }

    lane.sending = true;
    this.sending++;
    item.attempts++;

    let retryInMs: number | null = null;
    try {
      await this.options.send(item.event);
    } catch (error) {
      retryInMs = this.retryDelay(item, error);
      const message = error instanceof Error ? error.message : String(error);
      if (retryInMs === null) {
        this.options.log(`Gave up on ${item.event.type} (${key}) after ${item.attempts} attempt(s): ${message}`);
      } else if (item.attempts === 1) {
        this.options.log(`Could not deliver ${item.event.type} (${key}), will try again: ${message}`);
      }
    }

    this.sending--;
    lane.sending = false;

    if (retryInMs === null) {
      lane.items.shift();
      this.queued--;
      // Behind the others, so that one busy member does not hold them up.
      this.lanes.delete(key);
      if (lane.items.length > 0) {
        this.lanes.set(key, lane);
      }
    } else {
      lane.timer = setTimeout(() => {
        lane.timer = null;
        this.pump();
      }, retryInMs);
    }

    if (this.queued === 0) {
      this.idleWaiters.splice(0).forEach((resolve) => resolve());
    }
    this.pump();
  }

  private retryDelay(item: Item, error: unknown): number | null {
    if (error instanceof MetaForgeApiError && !error.isTemporary) {
      return null;
    }

    const { baseDelayMs, maxDelayMs, maxAgeMs } = this.options;
    const backoff = Math.min(maxDelayMs, baseDelayMs * 2 ** (item.attempts - 1));
    const asked = error instanceof MetaForgeApiError ? (error.retryAfterMs ?? 0) : 0;
    // Between half and all of it, so that the events of an outage do not all return at the same moment.
    const delay = Math.max(asked, backoff * (0.5 + Math.random() / 2));

    return Date.now() + delay - item.event.occurred_at > maxAgeMs ? null : delay;
  }

  private clearTimer(lane: Lane): void {
    if (lane.timer !== null) {
      clearTimeout(lane.timer);
      lane.timer = null;
    }
  }
}
