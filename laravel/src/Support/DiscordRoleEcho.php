<?php

namespace MetaForge\Discord\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Remembers the role set we have just written to Discord.
 *
 * Discord reports our own write back through the gateway. By the time that report is handled the role may have been taken away in the
 * app again, and applying the report would give it back.
 */
class DiscordRoleEcho
{
    private const TTL_SECONDS = 300;

    /**
     * @param  list<string>  $roleIds
     */
    public static function expect(string $guildId, string $discordUserId, array $roleIds): void
    {
        Cache::put(self::key($guildId, $discordUserId), self::fingerprint($guildId, $roleIds), self::TTL_SECONDS);
    }

    public static function forget(string $guildId, string $discordUserId): void
    {
        Cache::forget(self::key($guildId, $discordUserId));
    }

    /**
     * Whether this role set is the one we wrote. True once per write.
     *
     * @param  list<string>  $roleIds
     */
    public static function consume(string $guildId, string $discordUserId, array $roleIds): bool
    {
        if (Cache::get(self::key($guildId, $discordUserId)) !== self::fingerprint($guildId, $roleIds)) {
            return false;
        }

        self::forget($guildId, $discordUserId);

        return true;
    }

    private static function key(string $guildId, string $discordUserId): string
    {
        return "discord:role-echo:{$guildId}:{$discordUserId}";
    }

    /**
     * @param  list<string>  $roleIds
     */
    private static function fingerprint(string $guildId, array $roleIds): string
    {
        // The guild's own id is @everyone, which the gateway lists and the REST API does not.
        $roleIds = array_values(array_unique(array_diff($roleIds, [$guildId])));
        sort($roleIds, SORT_STRING);

        return hash('sha256', implode(',', $roleIds));
    }
}
