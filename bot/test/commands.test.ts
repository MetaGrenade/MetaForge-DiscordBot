import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { ChatInputCommandInteraction } from 'discord.js';
import { commandDefinitions, Cooldown, handleCommand } from '../src/commands.js';
import { MetaForgeApiError, type Payload } from '../src/metaforgeApi.js';

const metaforge = { baseUrl: 'https://site.example', secret: 's' };

async function run(name: string, answer: unknown, options: { metaforge?: typeof metaforge | null; cooldown?: Cooldown } = {}) {
  const replies: string[] = [];
  const asked: Array<{ path: string; payload: Payload }> = [];
  const interaction = {
    commandName: name,
    user: { id: '9' },
    guildId: '1',
    member: { roles: ['1', '2'] },
    options: { getInteger: () => 42 },
    reply: async (message: { content: string }) => void replies.push(message.content),
    deferReply: async () => undefined,
    editReply: async (content: string) => void replies.push(content),
  } as unknown as ChatInputCommandInteraction;

  await handleCommand(interaction, {
    metaforge: options.metaforge === undefined ? metaforge : options.metaforge,
    cooldown: options.cooldown ?? new Cooldown(1000),
    post: async <T>(_: unknown, path: string, payload: Payload): Promise<T> => {
      asked.push({ path, payload });
      if (answer instanceof Error) {
        throw answer;
      }
      return answer as T;
    },
  });
  assert.equal(replies.length, 1);

  return { reply: replies[0] ?? '', asked };
}

test('every command has an answer and works in a server only', async () => {
  for (const command of commandDefinitions) {
    const { reply } = await run(command.name, { linked: false, ok: true, summary: 'S' });
    assert.doesNotMatch(reply, /no longer available/);
    assert.deepEqual(command.contexts, [0]);
  }
  assert.match((await run('gone', {})).reply, /no longer available/);
});

test('a name cannot format the reply, and a long reply is cut', async () => {
  assert.match((await run('link', { linked: true, user: { id: 1, name: '*x*' } })).reply, /\\\*x\\\*/);
  assert.equal((await run('ticket', { ok: true, summary: 'x'.repeat(3000) })).reply.length, 2000);
});

test('roles are shown by name', async () => {
  const { reply } = await run('roles', { linked: true, spatie_roles: ['vip'], mapped_discord_roles: ['2'] });
  assert.match(reply, /vip[^]*<@&2>/);
});

test('/ticket sends the roles of the caller and explains a refusal', async () => {
  const { asked } = await run('ticket', { ok: true, summary: 'S' });
  assert.deepEqual(asked[0]?.payload, { discord_user_id: '9', ticket_id: 42, member_role_ids: ['2'] });

  assert.match((await run('ticket', new MetaForgeApiError(403, 'x'))).reply, /Only support staff/);
  assert.match((await run('ticket', new MetaForgeApiError(404, 'x'))).reply, /no ticket/);
});

test('an error is not shown to the member', async (t) => {
  t.mock.method(console, 'error', () => undefined);
  assert.doesNotMatch((await run('link', new Error('10.0.0.5 refused'))).reply, /10\.0/);
});

test('without MetaForger, or too soon, nothing is asked', async () => {
  assert.equal((await run('link', {}, { metaforge: null })).asked.length, 0);

  const cooldown = new Cooldown(1000);
  assert.equal(cooldown.take('9'), true);
  assert.equal((await run('link', {}, { cooldown })).asked.length, 0);
  assert.equal(cooldown.take('8'), true);
  assert.equal(cooldown.take('9', Date.now() + 1000), true);
});
