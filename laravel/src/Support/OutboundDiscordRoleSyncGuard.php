<?php

namespace MetaForge\Discord\Support;

/**
 * Suppresses app → Discord sync jobs while applying Discord → app role changes (avoids feedback loops).
 *
 * The role events it silences are raised synchronously, in the process that applies the change, so the flag lives in that process. A
 * shared flag would also swallow a role change that staff make for the same user at that moment in another request.
 */
class OutboundDiscordRoleSyncGuard
{
    /** @var array<int, true> */
    private static array $suppressed = [];

    public static function suppress(int $userId): void
    {
        self::$suppressed[$userId] = true;
    }

    public static function isSuppressed(int $userId): bool
    {
        return isset(self::$suppressed[$userId]);
    }

    public static function clear(int $userId): void
    {
        unset(self::$suppressed[$userId]);
    }
}
