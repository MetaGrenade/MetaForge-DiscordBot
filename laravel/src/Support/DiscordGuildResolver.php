<?php

namespace MetaForge\Discord\Support;

use MetaForge\Discord\Models\DiscordGuild;

class DiscordGuildResolver
{
    public function primaryGuildId(): ?string
    {
        $configured = (string) config('discord.guild_id');
        if ($configured !== '') {
            return $configured;
        }

        $primary = DiscordGuild::query()
            ->where('enabled', true)
            ->where('is_primary', true)
            ->value('guild_id');

        return is_string($primary) && $primary !== '' ? $primary : null;
    }

    public function isManagedGuild(string $guildId): bool
    {
        if ($guildId === '') {
            return false;
        }

        $enabled = DiscordGuild::query()->where('guild_id', $guildId)->value('enabled');

        if ($enabled !== null) {
            return (bool) $enabled;
        }

        // The configured guild needs no row of its own. With no guild configured and none registered, no guild is ours: anybody can
        // add a public bot to a server they own.
        return $guildId === (string) config('discord.guild_id');
    }
}
