import {
  escapeMarkdown,
  InteractionContextType,
  MessageFlags,
  SlashCommandBuilder,
  type ChatInputCommandInteraction,
} from 'discord.js';
import type { MetaForgeTarget } from './config.js';
import { MetaForgeApiError, postSigned, type Payload } from './metaforgeApi.js';

type LinkStatusResponse = { linked: boolean; user?: { id: number; name: string } };
type RolesResponse = { linked: boolean; spatie_roles?: string[]; mapped_discord_roles?: string[] };
type TicketResponse = { ok: boolean; summary?: string; message?: string };

const MAX_REPLY = 2000;
const NOT_LINKED = 'Your Discord account is **not linked** to MetaForger. Sign in at the site with Discord to link it.';

export const commandDefinitions = [
  new SlashCommandBuilder().setName('ping').setDescription('Check whether the MetaForger Discord bot is online.'),
  new SlashCommandBuilder()
    .setName('link')
    .setDescription('Show whether your Discord account is linked to MetaForger.'),
  new SlashCommandBuilder()
    .setName('roles')
    .setDescription('Show your MetaForger roles and mapped Discord roles (read-only).'),
  new SlashCommandBuilder()
    .setName('ticket')
    .setDescription('Staff: fetch a short support ticket summary from MetaForger.')
    .addIntegerOption((option) =>
      option.setName('id').setDescription('MetaForger support ticket ID').setRequired(true).setMinValue(1),
    ),
].map((command) => command.setContexts(InteractionContextType.Guild).toJSON());

/** Lets each user call MetaForger once per interval. */
export class Cooldown {
  private readonly last = new Map<string, number>();

  constructor(private readonly intervalMs: number) {}

  take(userId: string, now: number = Date.now()): boolean {
    for (const [id, at] of this.last) {
      if (now - at < this.intervalMs) {
        break;
      }
      this.last.delete(id);
    }
    if (this.last.has(userId)) {
      return false;
    }
    this.last.set(userId, now);

    return true;
  }
}

export type CommandContext = {
  metaforge: MetaForgeTarget | null;
  cooldown: Cooldown;
  post?: <T>(target: MetaForgeTarget, path: string, payload: Payload) => Promise<T>;
};

export async function handleCommand(interaction: ChatInputCommandInteraction, context: CommandContext): Promise<void> {
  if (interaction.commandName === 'ping') {
    await replyPrivately(interaction, 'MetaForger Discord bot is online.');
    return;
  }

  const answer = answers[interaction.commandName];
  if (answer === undefined) {
    await replyPrivately(interaction, 'This command is no longer available.');
    return;
  }

  const { metaforge, cooldown, post = postSigned } = context;
  if (metaforge === null) {
    await replyPrivately(interaction, 'MetaForger is not configured on this bot.');
    return;
  }
  if (!cooldown.take(interaction.user.id)) {
    await replyPrivately(interaction, 'One moment, please: try again in a few seconds.');
    return;
  }

  // Discord waits three seconds for this, and fifteen minutes for the rest.
  await interaction.deferReply({ flags: MessageFlags.Ephemeral });

  let content: string;
  try {
    content = await answer(interaction, (path, payload) => post(metaforge, path, payload));
  } catch (error) {
    console.error(`/${interaction.commandName} failed:`, error instanceof Error ? error.message : error);
    content = 'Could not reach MetaForger. Try again later or contact staff.';
  }

  await interaction.editReply(content.length > MAX_REPLY ? `${content.slice(0, MAX_REPLY - 1)}…` : content);
}

type Ask = <T>(path: string, payload: Payload) => Promise<T>;

const answers: Record<string, ((interaction: ChatInputCommandInteraction, ask: Ask) => Promise<string>) | undefined> = {
  async link(interaction, ask) {
    const data = await ask<LinkStatusResponse>('/discord/bot/members/link-status', {
      discord_user_id: interaction.user.id,
    });
    if (!data.linked) {
      return NOT_LINKED;
    }

    return `Your Discord account is linked to MetaForger as **${escapeMarkdown(data.user?.name || `user #${data.user?.id ?? '?'}`)}**.`;
  },

  async roles(interaction, ask) {
    const data = await ask<RolesResponse>('/discord/bot/members/roles', { discord_user_id: interaction.user.id });
    if (!data.linked) {
      return NOT_LINKED;
    }

    const own = data.spatie_roles?.map((role) => escapeMarkdown(role)).join(', ') || '(none)';
    const mapped = data.mapped_discord_roles?.map((id) => `<@&${id}>`).join(', ') || '(none)';

    return `**MetaForger roles:** ${own}\n**Discord roles they give:** ${mapped}\n\nRole changes are applied by MetaForger; this command is read-only.`;
  },

  async ticket(interaction, ask) {
    try {
      const data = await ask<TicketResponse>('/discord/bot/support-tickets/summary', {
        discord_user_id: interaction.user.id,
        ticket_id: interaction.options.getInteger('id', true),
        member_role_ids: callerRoleIds(interaction),
      });

      return data.summary ?? data.message ?? 'No summary returned.';
    } catch (error) {
      if (error instanceof MetaForgeApiError && error.status === 403) {
        return 'Only support staff can look up tickets.';
      }
      if (error instanceof MetaForgeApiError && error.status === 404) {
        return 'There is no ticket with that number.';
      }
      throw error;
    }
  },
};

/** Roles come from Discord with the interaction itself, so they are current. */
function callerRoleIds(interaction: ChatInputCommandInteraction): string[] {
  const roles = interaction.member?.roles;
  if (roles === undefined) {
    return [];
  }
  const ids = Array.isArray(roles) ? roles : [...roles.cache.keys()];

  return ids.filter((id) => id !== interaction.guildId);
}

async function replyPrivately(interaction: ChatInputCommandInteraction, content: string): Promise<void> {
  await interaction.reply({ content, flags: MessageFlags.Ephemeral });
}
