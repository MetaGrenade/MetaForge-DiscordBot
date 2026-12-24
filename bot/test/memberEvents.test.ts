import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Client, Events, Partials } from 'discord.js';
import { memberLeft, roleUpdate, type MemberLike } from '../src/memberEvents.js';

const member = (roles: string[], partial = false): MemberLike => ({
  id: '9',
  partial,
  guild: { id: '1' },
  roles: { cache: new Map(['1', ...roles].map((id) => [id, null])) },
});

test('a change of roles is reported without @everyone, and nothing else is', () => {
  assert.equal(roleUpdate(member(['2', '3']), member(['3', '2'])), null);
  assert.deepEqual(roleUpdate(member(['2']), member(['3'])), {
    discord_user_id: '9',
    guild_id: '1',
    roles: ['3'],
    previous_roles: ['2'],
  });
});

test('unknown previous roles are left out, not called none', () => {
  assert.deepEqual(roleUpdate(member([], true), member([])), { discord_user_id: '9', guild_id: '1', roles: [] });
  assert.deepEqual(memberLeft(member([], true)), { discord_user_id: '9', guild_id: '1' });
  assert.deepEqual(memberLeft(member(['2'])), { discord_user_id: '9', guild_id: '1', previous_roles: ['2'] });
});

test('discord.js reports a member it had not seen, as partial', () => {
  // Through its own packet handling, as this rests on how discord.js treats uncached members.
  const client = new Client({ intents: [], partials: [Partials.GuildMember] });
  const internals = client as unknown as {
    user: object;
    guilds: { _add(data: object): void };
    actions: Record<string, { handle(data: object, shard: object): void }>;
  };
  internals.user = { id: '0' };
  const role = (id: string) => ({ id, name: id, permissions: '0', position: 0, color: 0, colors: {} });
  internals.guilds._add({ id: '1', name: 'g', roles: [role('1'), role('2')], channels: [], members: [] });
  const user = { id: '9', username: 'u', discriminator: '0' };
  const data = { guild_id: '1', user, joined_at: '2024-01-01T00:00:00Z', flags: 0 };
  const seen: unknown[] = [];
  client.on(Events.GuildMemberUpdate, (previous, next) => seen.push(roleUpdate(previous, next)));
  client.on(Events.GuildMemberRemove, (left) => seen.push(memberLeft(left)));

  const shard = { status: 0 };
  internals.actions.GuildMemberUpdate?.handle({ ...data, roles: ['2'] }, shard);
  internals.actions.GuildMemberUpdate?.handle({ ...data, roles: [] }, shard);
  internals.actions.GuildMemberRemove?.handle(data, shard);
  internals.actions.GuildMemberRemove?.handle(data, shard);

  const base = { discord_user_id: '9', guild_id: '1' };
  assert.deepEqual(seen, [
    { ...base, roles: ['2'] },
    { ...base, roles: [], previous_roles: ['2'] },
    { ...base, previous_roles: [] },
    base,
  ]);
});
