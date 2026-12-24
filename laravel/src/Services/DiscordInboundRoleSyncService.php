<?php

namespace MetaForge\Discord\Services;

use MetaForge\Discord\Models\DiscordRoleMapping;
use MetaForge\Discord\Models\DiscordSyncRun;
use MetaForge\Discord\Support\DiscordGuildResolver;
use MetaForge\Discord\Support\DiscordRoleEcho;
use MetaForge\Discord\Support\DiscordStructuredLog;
use MetaForge\Discord\Support\OutboundDiscordRoleSyncGuard;
use Spatie\Permission\Exceptions\RoleDoesNotExist;

class DiscordInboundRoleSyncResult
{
    public function __construct(
        public readonly string $status,
        public readonly ?string $message = null,
        public readonly int $rolesAttached = 0,
        public readonly int $rolesDetached = 0,
    ) {}
}

class DiscordInboundRoleSyncService
{
    public function __construct(
        private readonly DiscordMemberLookupService $members,
        private readonly DiscordGuildResolver $guilds,
    ) {}

    /**
     * @param  list<string>  $discordRoleIds  the roles the member has now
     * @param  list<string>|null  $previousRoleIds  the roles they had before, when the gateway knew; only what changed is then applied
     */
    public function applyMemberRoles(
        string $discordUserId,
        array $discordRoleIds,
        string $guildId,
        ?array $previousRoleIds = null,
    ): DiscordInboundRoleSyncResult {
        if (! config('discord.sync_from_discord_enabled', true)) {
            return new DiscordInboundRoleSyncResult('skipped', 'Discord → app role sync is disabled.');
        }

        if (! $this->guilds->isManagedGuild($guildId)) {
            return new DiscordInboundRoleSyncResult('skipped', 'Event guild is not in the managed guild registry.');
        }

        if ((string) config('discord.inbound_conflict_policy', 'discord_wins') === 'app_wins') {
            return new DiscordInboundRoleSyncResult('skipped', 'Conflict policy is app_wins — ignoring Discord role changes.');
        }

        // Mappings name roles of any registered guild. Lacking them in one guild says nothing about another, so outside the primary
        // guild only a change that was seen counts.
        if ($previousRoleIds === null && $guildId !== $this->guilds->primaryGuildId()) {
            return new DiscordInboundRoleSyncResult('skipped', 'No previous roles known for a member of a secondary guild.');
        }

        if (DiscordRoleEcho::consume($guildId, $discordUserId, $discordRoleIds)) {
            return new DiscordInboundRoleSyncResult('skipped', 'Discord reported our own role update.');
        }

        $user = $this->members->findUserByDiscordId($discordUserId);
        if ($user === null) {
            return new DiscordInboundRoleSyncResult('skipped', 'Discord member is not linked to a MetaForger user.');
        }

        if (! method_exists($user, 'assignRole') || ! method_exists($user, 'removeRole')) {
            return new DiscordInboundRoleSyncResult('skipped', 'User model does not support Spatie roles.');
        }

        $mappings = DiscordRoleMapping::query()
            ->where('sync_from_discord', true)
            ->when($previousRoleIds !== null, fn ($query) => $query->whereIn('discord_role_id', [
                ...array_diff($discordRoleIds, $previousRoleIds),
                ...array_diff($previousRoleIds, $discordRoleIds),
            ]))
            ->get();

        if ($mappings->isEmpty()) {
            return new DiscordInboundRoleSyncResult('skipped', 'No role mappings with sync_from_discord enabled are affected.');
        }

        $discordRoleSet = array_fill_keys($discordRoleIds, true);
        $attached = 0;
        $detached = 0;

        OutboundDiscordRoleSyncGuard::suppress((int) $user->getKey());

        try {
            foreach ($mappings as $mapping) {
                $hasDiscordRole = isset($discordRoleSet[$mapping->discord_role_id]);

                try {
                    $hasSpatieRole = $user->hasRole($mapping->spatie_role_name);

                    if ($hasDiscordRole && ! $hasSpatieRole) {
                        $user->assignRole($mapping->spatie_role_name);
                        $attached++;
                    } elseif (! $hasDiscordRole && $hasSpatieRole) {
                        $user->removeRole($mapping->spatie_role_name);
                        $detached++;
                    }
                } catch (RoleDoesNotExist) {
                    // A mapping left behind by a deleted role must not stop the others, least of all one that takes a role away.
                    DiscordStructuredLog::warning('discord.role_sync.inbound.unknown_role', [
                        'spatie_role_name' => $mapping->spatie_role_name,
                    ]);
                }
            }
        } finally {
            OutboundDiscordRoleSyncGuard::clear((int) $user->getKey());
        }

        if ($attached + $detached === 0) {
            return new DiscordInboundRoleSyncResult('synced');
        }

        DiscordSyncRun::query()->create([
            'trigger' => DiscordSyncRun::TRIGGER_BOT,
            'status' => DiscordSyncRun::STATUS_OK,
            'users_processed' => 1,
            'users_synced' => 1,
            'meta' => [
                'event' => 'guild.member.update',
                'user_id' => $user->getKey(),
                'roles_attached' => $attached,
                'roles_detached' => $detached,
            ],
            'finished_at' => now(),
        ]);

        return new DiscordInboundRoleSyncResult('synced', null, $attached, $detached);
    }
}
