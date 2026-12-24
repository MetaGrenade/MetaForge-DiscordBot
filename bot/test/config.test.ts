import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadConfig } from '../src/config.js';

const valid = {
  DISCORD_BOT_TOKEN: ' token ',
  DISCORD_GUILD_ID: '123',
  DISCORD_APPLICATION_ID: '456',
  METAFORGE_WEBHOOK_URL: 'https://site.example/',
  METAFORGE_WEBHOOK_SECRET: 's'.repeat(32),
};

test('a complete configuration has nothing to warn about', () => {
  const config = loadConfig(valid);

  assert.equal(config.token, 'token');
  assert.equal(config.metaforge?.baseUrl, 'https://site.example');
  assert.deepEqual(config.warnings, []);
});

test('a site in a subfolder keeps its path', () => {
  assert.equal(loadConfig({ ...valid, METAFORGE_WEBHOOK_URL: 'https://a.example/app/' }).metaforge?.baseUrl, 'https://a.example/app');
});

test('what cannot work is refused', () => {
  for (const change of [
    { DISCORD_BOT_TOKEN: '' },
    { DISCORD_GUILD_ID: 'my-server' },
    { METAFORGE_WEBHOOK_SECRET: '' },
    { METAFORGE_WEBHOOK_URL: 'site.example' },
    { METAFORGE_WEBHOOK_URL: 'ftp://site.example' },
  ]) {
    assert.throws(() => loadConfig({ ...valid, ...change }), JSON.stringify(change));
  }
});

test('what is probably not meant is said', () => {
  const warnings = (change: object): number => loadConfig({ ...valid, ...change }).warnings.length;

  assert.equal(warnings({ METAFORGE_WEBHOOK_URL: 'http://site.example' }), 1);
  assert.equal(warnings({ METAFORGE_WEBHOOK_URL: 'http://localhost:8000' }), 0);
  assert.equal(warnings({ METAFORGE_WEBHOOK_URL: 'https://site.example/discord/bot' }), 1);
  assert.equal(warnings({ METAFORGE_WEBHOOK_SECRET: 'short' }), 1);
  assert.equal(warnings({ DISCORD_GUILD_ID: '' }), 1);
});
