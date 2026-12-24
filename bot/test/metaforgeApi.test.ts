import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import { createServer, type IncomingMessage, type ServerResponse } from 'node:http';
import type { AddressInfo } from 'node:net';
import { test, type TestContext } from 'node:test';
import { MetaForgeApiError, postSigned } from '../src/metaforgeApi.js';

type Received = { headers: IncomingMessage['headers']; url: string; body: string };

async function site(t: TestContext, answer: (response: ServerResponse) => void) {
  const received: Received[] = [];
  const server = createServer((request, response) => {
    let body = '';
    request.on('data', (chunk) => (body += chunk));
    request.on('end', () => {
      received.push({ headers: request.headers, url: request.url ?? '', body });
      answer(response);
    });
  });
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => {
    server.closeAllConnections();
    server.close();
  });

  return { received, target: { baseUrl: `http://127.0.0.1:${(server.address() as AddressInfo).port}`, secret: 'secret' } };
}

const failsWith = (status: number, isTemporary: boolean) => (error: unknown): boolean => {
  assert.ok(error instanceof MetaForgeApiError);
  assert.equal(error.status, status);
  assert.equal(error.isTemporary, isTemporary);
  return true;
};

test('requests are signed as MetaForger expects, and never twice the same', async (t) => {
  const { received, target } = await site(t, (response) => response.end('{"ok":true}'));

  assert.deepEqual(await postSigned(target, '/x', { a: 'é' }), { ok: true });
  await postSigned(target, '/x', { a: 'é' });

  for (const { headers, body } of received) {
    const expected = crypto
      .createHmac('sha256', 'secret')
      .update(`${headers['x-discord-bot-timestamp']}.${body}`)
      .digest('hex');
    assert.equal(headers['x-discord-bot-signature'], expected);
    assert.equal(JSON.parse(body).a, 'é');
  }
  assert.notEqual(received[0]?.body, received[1]?.body);
});

test('a redirect is not followed', async (t) => {
  const { received, target } = await site(t, (response) => response.writeHead(301, { Location: '/elsewhere' }).end());

  await assert.rejects(postSigned(target, '/x', {}), failsWith(301, false));
  assert.equal(received.length, 1);
});

test('a refusal is final, a fault or a limit is not', async (t) => {
  let status = 403;
  const { target } = await site(t, (response) => response.writeHead(status, { 'Retry-After': '7' }).end('x'.repeat(5000)));

  await assert.rejects(postSigned(target, '/x', {}), failsWith(403, false));
  status = 500;
  await assert.rejects(postSigned(target, '/x', {}), failsWith(500, true));
  status = 429;
  await assert.rejects(postSigned(target, '/x', {}), (error: MetaForgeApiError) => {
    assert.equal(error.retryAfterMs, 7000);
    assert.ok(error.message.length < 300);
    return failsWith(429, true)(error);
  });
});

test('a site that does not answer, or not with JSON, does not hang the bot', async (t) => {
  const silent = await site(t, () => undefined);
  await assert.rejects(postSigned(silent.target, '/x', {}, 50), failsWith(0, true));

  const html = await site(t, (response) => response.end('<html>'));
  await assert.rejects(postSigned(html.target, '/x', {}), failsWith(200, false));
});
