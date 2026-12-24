<?php

namespace MetaForge\Discord\Support;

use Illuminate\Support\Facades\Cache;

/**
 * The newest role set the gateway has reported for a member. Several workers can handle two reports in the wrong order; each one looks
 * here for what is true now, so that the older report cannot undo the newer.
 */
class DiscordMemberRoleSnapshot
{
    private const TTL_SECONDS = 86400;

    /**
     * @param  list<string>  $roleIds
     */
    public static function remember(string $guildId, string $discordUserId, array $roleIds, int $occurredAt): void
    {
        $key = self::key($guildId, $discordUserId);

        Cache::lock($key.':lock', 5)->block(3, function () use ($key, $roleIds, $occurredAt) {
            $known = Cache::get($key);

            if (! is_array($known) || $known['at'] <= $occurredAt) {
                Cache::put($key, ['at' => $occurredAt, 'roles' => $roleIds], self::TTL_SECONDS);
            }
        });
    }

    /**
     * @return list<string>|null the newer role set, or null when the given report is the newest known
     */
    public static function newerThan(string $guildId, string $discordUserId, int $occurredAt): ?array
    {
        $known = Cache::get(self::key($guildId, $discordUserId));

        return is_array($known) && $known['at'] > $occurredAt ? $known['roles'] : null;
    }

    private static function key(string $guildId, string $discordUserId): string
    {
        return "discord:member-roles:{$guildId}:{$discordUserId}";
    }
}
