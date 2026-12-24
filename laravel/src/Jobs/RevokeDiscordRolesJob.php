<?php

namespace MetaForge\Discord\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use MetaForge\Discord\Jobs\Concerns\RetriesDiscordWork;
use MetaForge\Discord\Jobs\Middleware\HandleDiscordApiErrors;
use MetaForge\Discord\Services\RoleSyncService;
use MetaForge\Discord\Support\DiscordStructuredLog;

/**
 * Takes the managed roles from a Discord account that was unlinked, or whose user was deleted.
 */
class RevokeDiscordRolesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesDiscordWork;

    public function __construct(
        public string $discordUserId,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RateLimited('discord-api'), new HandleDiscordApiErrors];
    }

    public function handle(RoleSyncService $sync): void
    {
        $sync->revokeManagedRoles($this->discordUserId);
    }

    public function failed(\Throwable $exception): void
    {
        DiscordStructuredLog::warning('discord.role_sync.outbound.revoke_failed', [
            'discord_user_id' => $this->discordUserId,
            'error' => $exception->getMessage(),
        ]);
    }
}
