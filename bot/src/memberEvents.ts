import type { Payload } from './metaforgeApi.js';

/** What these functions need of a discord.js member. */
export type MemberLike = {
  id: string;
  /** True when discord.js had not seen the member before: it knows the id, and nothing of the roles. */
  partial: boolean;
  guild: { id: string };
  roles: { cache: { keys(): Iterable<string> } };
};

/** Discord counts @everyone as a role, with the id of the server. */
export function roleIds(member: MemberLike): string[] {
  return [...member.roles.cache.keys()].filter((id) => id !== member.guild.id).sort();
}

/** The payload of a guild.member.update, or null when the roles are as they were. */
export function roleUpdate(previous: MemberLike, member: MemberLike): Payload | null {
  const roles = roleIds(member);
  const payload: Payload = { discord_user_id: member.id, guild_id: member.guild.id, roles };

  if (previous.partial) {
    // An empty list would claim that every role is new.
    return payload;
  }

  const previousRoles = roleIds(previous);

  return previousRoles.join() === roles.join() ? null : { ...payload, previous_roles: previousRoles };
}

export function memberLeft(member: MemberLike): Payload {
  return {
    discord_user_id: member.id,
    guild_id: member.guild.id,
    ...(member.partial ? {} : { previous_roles: roleIds(member) }),
  };
}
