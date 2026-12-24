<?php

namespace MetaForge\Discord\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * When the gateway bot was last heard from. It sends a heartbeat every few minutes.
 */
class DiscordBotPresence
{
    private const KEY = 'discord:bot:last-seen';

    private const ONLINE_WITHIN_SECONDS = 600;

    public static function touch(): void
    {
        Cache::put(self::KEY, now()->getTimestamp(), 7 * 86400);
    }

    /**
     * @return array{online: bool, last_seen_at: string|null}
     */
    public static function status(): array
    {
        $seen = Cache::get(self::KEY);

        if (! is_numeric($seen)) {
            return ['online' => false, 'last_seen_at' => null];
        }

        return [
            'online' => now()->getTimestamp() - (int) $seen <= self::ONLINE_WITHIN_SECONDS,
            'last_seen_at' => Carbon::createFromTimestamp((int) $seen)->toIso8601String(),
        ];
    }
}
