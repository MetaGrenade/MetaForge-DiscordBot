import assert from 'node:assert/strict';
import { setTimeout as sleep } from 'node:timers/promises';
import { test } from 'node:test';
import { EventQueue, type MetaForgeEvent } from '../src/eventQueue.js';
import { MetaForgeApiError } from '../src/metaforgeApi.js';

const quick = { baseDelayMs: 1, maxDelayMs: 5, log: () => undefined };

async function settled(queue: EventQueue): Promise<void> {
  while (queue.size > 0) {
    await sleep(1);
  }
}

test('events outlast an outage, keep their id and time, and stay in order per member', async () => {
  let down = true;
  const attempts: MetaForgeEvent[] = [];
  const delivered: MetaForgeEvent[] = [];
  const queue = new EventQueue({
    ...quick,
    send: async (event) => {
      attempts.push({ ...event });
      if (down) {
        throw new MetaForgeApiError(0, 'down');
      }
      delivered.push(event);
    },
  });

  queue.push('a', 'first', {});
  queue.push('a', 'second', {});
  queue.push('b', 'other', {});
  await sleep(30);
  assert.ok(!attempts.some((event) => event.type === 'second'), 'The second waits for the first.');
  down = false;
  await settled(queue);

  assert.deepEqual(delivered.map((event) => event.type).filter((type) => type !== 'other'), ['first', 'second']);
  assert.equal(delivered.length, 3);
  const first = attempts.filter((event) => event.type === 'first');
  assert.ok(first.length > 1);
  assert.equal(new Set(first.map((event) => `${event.event_id} ${event.occurred_at}`)).size, 1);
});

test('one member that fails does not hold up more members than there are slots', async () => {
  const delivered: string[] = [];
  const queue = new EventQueue({
    ...quick,
    concurrency: 1,
    baseDelayMs: 10_000,
    maxDelayMs: 10_000,
    send: async (event) => {
      if (event.type === 'bad') {
        throw new MetaForgeApiError(500, 'x');
      }
      delivered.push(event.type);
    },
  });

  queue.push('a', 'bad', {});
  queue.push('b', 'good', {});
  await sleep(10);

  assert.deepEqual(delivered, ['good']);
  assert.equal(await queue.close(10), 1);
});

test('no more than the allowed number are sent at once', async () => {
  let now = 0;
  let most = 0;
  const queue = new EventQueue({
    ...quick,
    concurrency: 3,
    send: async () => {
      most = Math.max(most, ++now);
      await sleep(1);
      now--;
    },
  });

  for (let i = 0; i < 20; i++) {
    queue.push(String(i), 'x', {});
  }
  await settled(queue);

  assert.equal(most, 3);
});

test('a final refusal, an old event and an overflow are given up, and said', async () => {
  const logged: string[] = [];
  const log = (message: string): void => void logged.push(message);
  let sent = 0;

  const refused = new EventQueue({
    ...quick,
    log,
    send: async () => {
      sent++;
      throw new MetaForgeApiError(401, 'bad signature');
    },
  });
  refused.push('a', 'x', {});
  await settled(refused);
  assert.equal(sent, 1);

  const old = new EventQueue({ ...quick, log, maxAgeMs: 10, send: async () => Promise.reject(new Error('down')) });
  old.push('a', 'x', {});
  await settled(old);

  const full = new EventQueue({ ...quick, log, maxQueued: 1, send: () => new Promise(() => undefined) });
  assert.equal(full.push('a', 'x', {}), true);
  assert.equal(full.push('b', 'x', {}), false);

  assert.equal(logged.filter((message) => /Gave up|Dropped/.test(message)).length, 3);
});

test('closing delivers what is waiting for its next attempt', async () => {
  let down = true;
  const queue = new EventQueue({
    ...quick,
    baseDelayMs: 60_000,
    maxDelayMs: 60_000,
    send: async () => {
      if (down) {
        throw new MetaForgeApiError(503, 'x');
      }
    },
  });
  queue.push('a', 'x', {});
  queue.push('a', 'y', {});
  await sleep(5);
  down = false;

  assert.equal(await queue.close(1000), 0);
  assert.equal(queue.push('a', 'z', {}), false);
});
