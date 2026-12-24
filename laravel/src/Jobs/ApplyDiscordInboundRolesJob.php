<?php

namespace MetaForge\Discord\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use MetaForge\Discord\Jobs\Concerns\RetriesDiscordWork;
use MetaForge\Discord\Jobs\Middleware\HandleDiscordApiErrors;
use MetaForge\Discord\Models\DiscordSyncFailure;
use MetaForge\Discord\Services\DiscordApiClient;
use MetaForge\Discord\Services\DiscordInboundRoleSyncService;
use MetaForge\Discord\Support\DiscordMemberRoleSnapshot;
use MetaForge\Discord\Support\DiscordObservability;
use MetaForge\Discord\Support\DiscordSnowflake;
use MetaForge\Discord\Support\DiscordStructuredLog;

class ApplyDiscordInboundRolesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesDiscordWork, SerializesModels;

    /*
     | Declared with defaults, not promoted: a job that was queued before these existed is unserialized without them.
     */

    /** @var list<string>|null */
    public ?array $previousRoleIds = null;

    /** When Discord reported it, in milliseconds. */
    public ?int $occurredAt = null;

    /** Ask Discord what is true now instead of trusting the roles recorded here. For a retry, which can be days later. */
    public bool $refetch = false;

    /**
     * @param  list<string>  $discordRoleIds
     * @param  list<string>|null  $previousRoleIds
     */
    public function __construct(
        public string $discordUserId,
        public array $discordRoleIds,
        public string $guildId,
        ?array $previousRoleIds = null,
        ?int $occurredAt = null,
        bool $refetch = false,
    ) {
        $this->previousRoleIds = $previousRoleIds;
        $this->occurredAt = $occurredAt;
        $this->refetch = $refetch;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("discord-inbound:{$this->guildId}:{$this->discordUserId}"))->releaseAfter(5)->expireAfter(120),
            new HandleDiscordApiErrors,
        ];
    }

    public function handle(DiscordInboundRoleSyncService $sync, DiscordApiClient $client): void
    {
        $result = $sync->applyMemberRoles(
            $this->discordUserId,
            $this->currentRoleIds($client),
            $this->guildId,
            $this->previousRoleIds,
        );

        if ($result->status === 'failed') {
            DiscordStructuredLog::warning('discord.role_sync.inbound.failed', [
                'discord_user_id' => $this->discordUserId,
                'guild_id' => $this->guildId,
                'message' => $result->message,
            ]);
            DiscordObservability::recordCounter('discord.role_sync.inbound.failed', [
                'discord_user_id' => $this->discordUserId,
            ]);

            DiscordSyncFailure::record(
                DiscordSyncFailure::OPERATION_INBOUND_ROLE_SYNC,
                (string) ($result->message ?? 'Inbound role sync failed.'),
                null,
                $this->discordUserId,
                $this->guildId,
                $this->failurePayload(),
            );
        } elseif ($result->status === 'synced') {
            DiscordStructuredLog::info('discord.role_sync.inbound.synced', [
                'discord_user_id' => $this->discordUserId,
                'guild_id' => $this->guildId,
                'roles_attached' => $result->rolesAttached,
                'roles_detached' => $result->rolesDetached,
            ]);
        }
    }

    public function failed(\Throwable $exception): void
    {
        DiscordSyncFailure::record(
            DiscordSyncFailure::OPERATION_INBOUND_ROLE_SYNC,
            $exception->getMessage(),
            null,
            $this->discordUserId,
            $this->guildId,
            $this->failurePayload(),
        );

        DiscordStructuredLog::warning('discord.role_sync.inbound.job_failed', [
            'discord_user_id' => $this->discordUserId,
            'guild_id' => $this->guildId,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * @return list<string>
     */
    private function currentRoleIds(DiscordApiClient $client): array
    {
        if ($this->refetch) {
            $member = $client->getGuildMember($this->guildId, $this->discordUserId);

            return DiscordSnowflake::filter((array) ($member['roles'] ?? []));
        }

        if ($this->occurredAt === null) {
            return $this->discordRoleIds;
        }

        return DiscordMemberRoleSnapshot::newerThan($this->guildId, $this->discordUserId, $this->occurredAt) ?? $this->discordRoleIds;
    }

    /**
     * @return array<string, mixed>
     */
    private function failurePayload(): array
    {
        return [
            'discord_user_id' => $this->discordUserId,
            'guild_id' => $this->guildId,
            'discord_role_ids' => $this->discordRoleIds,
            'previous_role_ids' => $this->previousRoleIds,
        ];
    }
}
