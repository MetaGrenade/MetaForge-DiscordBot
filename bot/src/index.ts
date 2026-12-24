import 'dotenv/config';
import { writeFile } from 'node:fs/promises';
import { Client, Events, GatewayIntentBits, Partials, REST, Routes } from 'discord.js';
import { commandDefinitions, Cooldown, handleCommand } from './commands.js';
import { loadConfig } from './config.js';
import { EventQueue } from './eventQueue.js';
import { memberLeft, roleUpdate } from './memberEvents.js';
import { postSigned, type Payload } from './metaforgeApi.js';

/** MetaForger shows the bot as offline after ten minutes without a word from it. */
const HEARTBEAT_MS = 4 * 60_000;
const HEALTH_FILE_MS = 30_000;
/** Docker kills a container ten seconds after asking it to stop. */
const DRAIN_MS = 8_000;

const EVENTS_PATH = '/discord/bot/events';

const messageOf = (error: unknown): string => (error instanceof Error ? error.message : String(error));

async function main(): Promise<void> {
  const config = loadConfig(process.env);
  config.warnings.forEach((warning) => console.warn(warning));

  const { metaforge, guildId, applicationId } = config;
  const queue = metaforge && new EventQueue({ send: (event) => postSigned(metaforge, EVENTS_PATH, event) });
  const forward = (key: string, type: string, payload: Payload): void => void queue?.push(key, type, payload);
  const isOurs = (id: string): boolean => guildId === null || id === guildId;

  const client = new Client({
    intents: [GatewayIntentBits.Guilds, GatewayIntentBits.GuildMembers],
    // Without it discord.js says nothing of members it has not seen since it started, which is most of them in a large server.
    partials: [Partials.GuildMember],
    allowedMentions: { parse: [] },
  });

  client.once(Events.ClientReady, (ready) => {
    console.log(`Logged in as ${ready.user.tag}`);
    if (guildId && !ready.guilds.cache.has(guildId)) {
      console.warn(`This bot is not in the server ${guildId} (DISCORD_GUILD_ID): invite it first.`);
    }
    forward('bot', 'bot.ready', { guild_id: guildId, bot_user: ready.user.id });
  });

  client.on(Events.GuildMemberAdd, (member) => {
    if (isOurs(member.guild.id)) {
      forward(member.id, 'guild.member.add', { discord_user_id: member.id, guild_id: member.guild.id });
    }
  });

  client.on(Events.GuildMemberUpdate, (previous, member) => {
    const payload = isOurs(member.guild.id) ? roleUpdate(previous, member) : null;
    if (payload) {
      forward(member.id, 'guild.member.update', payload);
    }
  });

  client.on(Events.GuildMemberRemove, (member) => {
    if (isOurs(member.guild.id)) {
      forward(member.id, 'guild.member.remove', memberLeft(member));
    }
  });

  const cooldown = new Cooldown(3_000);
  client.on(Events.InteractionCreate, (interaction) => {
    if (interaction.isChatInputCommand()) {
      handleCommand(interaction, { metaforge, cooldown }).catch((error: unknown) => {
        console.error(`/${interaction.commandName} could not be answered:`, messageOf(error));
      });
    }
  });

  // An "error" event that nobody listens to ends the process. discord.js reconnects by itself.
  client.on(Events.Error, (error) => console.error('Discord client error:', error.message));
  client.on(Events.ShardError, (error) => console.error('Discord connection error:', error.message));

  const timers: NodeJS.Timeout[] = [];
  if (metaforge) {
    timers.push(
      setInterval(() => {
        if (client.isReady()) {
          postSigned(metaforge, EVENTS_PATH, { type: 'bot.heartbeat' }).catch((error: unknown) => {
            console.error('Heartbeat failed:', messageOf(error));
          });
        }
      }, HEARTBEAT_MS),
    );
  }
  const { healthFile } = config;
  if (healthFile) {
    const touch = (): void => {
      if (client.isReady()) {
        writeFile(healthFile, '').catch((error: unknown) => console.error('Health file:', messageOf(error)));
      }
    };
    client.once(Events.ClientReady, touch);
    timers.push(setInterval(touch, HEALTH_FILE_MS));
  }

  let stopping = false;
  const stop = async (reason: string, exitCode: number): Promise<void> => {
    if (stopping) {
      return;
    }
    stopping = true;
    console.log(`Stopping: ${reason}`);
    timers.forEach((timer) => clearInterval(timer));
    await client.destroy().catch(() => undefined);
    const lost = (await queue?.close(DRAIN_MS)) ?? 0;
    if (lost > 0) {
      console.error(`${lost} event(s) could not be delivered to MetaForger and are lost.`);
    }
    process.exit(exitCode);
  };
  process.on('SIGTERM', () => void stop('SIGTERM', 0));
  process.on('SIGINT', () => void stop('SIGINT', 0));
  // Discord ended the session for good; only a new process can start another.
  client.on(Events.Invalidated, () => void stop('Discord invalidated the session', 1));

  await client.login(config.token);

  if (applicationId && guildId) {
    try {
      await new REST().setToken(config.token).put(Routes.applicationGuildCommands(applicationId, guildId), {
        body: commandDefinitions,
      });
    } catch (error) {
      // Role sync does not depend on the commands, and those registered earlier keep working.
      console.error('Could not register the slash commands:', messageOf(error));
    }
  } else {
    console.warn('Slash commands are not registered (DISCORD_APPLICATION_ID or DISCORD_GUILD_ID missing).');
  }
}

main().catch((error: unknown) => {
  const message = messageOf(error);
  console.error(`The bot could not start: ${message}`);
  if (/disallowed intents/i.test(message)) {
    console.error('Turn on "Server Members Intent" for the bot in the Discord Developer Portal.');
  }
  process.exit(1);
});
